<?php

namespace Fleetbase\Pallet\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseRevision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** The order on its way to the supplier: the PDF, the email, reminders, and what they answer. */
class PurchaseMail
{
    /**
     * The orders as one PDF, each on its own page.
     *
     * @param iterable<PurchaseOrder> $orders
     */
    public static function pdf(iterable $orders): string
    {
        if (!class_exists(Pdf::class)) {
            throw new \RuntimeException('PDFs cannot be made on this server.');
        }
        $papers = collect($orders)->map(fn ($order) => PurchaseDocument::paper($order))->values()->all();
        $html   = view()->file(__DIR__ . '/../../resources/views/purchase-order-pdf.blade.php', ['papers' => $papers])->render();
        $pdf    = Pdf::loadHTML($html)->setPaper('a4');
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $dompdf->getCanvas()->page_text(506, 808, 'Page {PAGE_NUM} of {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.32, 0.38, 0.47]);

        return $dompdf->output();
    }

    public static function fileName(PurchaseOrder $order): string
    {
        return $order->order_number . ((int) $order->revision > 1 ? " rev {$order->revision}" : '') . '.pdf';
    }

    /** The email as it starts out, from the settings. */
    public static function draft(PurchaseOrder $order): array
    {
        $order->loadMissing(['supplier', 'warehouse']);
        $set     = (array) PalletSettings::get('purchasing.email', []);
        $contact = $order->contact ?: ($order->supplier ? PurchaseDocument::contacts($order->supplier)[0] ?? null : null);
        $company = PalletSettings::get('purchasing.pdf.company_name') ?: DB::table('companies')->where('uuid', $order->company_uuid)->value('name');
        $buyer   = StockControl::person($order->assigned_to_uuid ?: session('user'))['name'] ?? '';
        $words   = ['{number}' => $order->order_number, '{company}' => $company, '{contact}' => Str::before((string) data_get($contact, 'name'), ' ') ?: 'there', '{supplier}' => $order->supplier?->name, '{expected}' => $order->expected_delivery_at?->format('M j'), '{buyer}' => $buyer, '{revision}' => (string) max(1, (int) $order->revision)];
        $last    = $order->revision > 1 ? PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $order->revision)->first() : null;
        $message = $last ? "Hi {contact}, please find revision {revision} of our order attached. It replaces the one you have." . ($last->note ? "\n\n{$last->note}" : '') . "\n\nRegards, {buyer}" : (($set['message'] ?? '') ?: "Hi {contact}, please find our order attached. Kindly confirm quantities and the {expected} delivery. Regards, {buyer}");

        return [
            'to'      => data_get($contact, 'email') ?: $order->supplier?->email, 'contact' => $contact, 'cc' => ($set['cc_buyer'] ?? true) && $order->assigned_to_uuid ? array_values(array_filter([DB::table('users')->where('uuid', $order->assigned_to_uuid)->value('email')])) : [], 'reply_to' => ($set['reply_to'] ?? null) ?: DB::table('users')->where('uuid', session('user'))->value('email'),
            'subject' => strtr($last ? 'Revision {revision} of purchase order {number} from {company}' : (($set['subject'] ?? '') ?: 'Purchase order {number} from {company}'), $words), 'message' => strtr($message, $words), 'file_name' => self::fileName($order), 'ask_confirm' => (bool) data_get($last, 'send.ask_confirm', $set['ask_confirm'] ?? true), 'is_incoming' => (bool) ($order->is_incoming ?? true),
            'files'   => self::files($order),
        ];
    }

    /** Files on the order, and whether each goes out with it. */
    public static function files(PurchaseOrder $order): array
    {
        $by = fn ($file) => data_get($file->meta, 'receipt') ?: (data_get($file->meta, 'from_supplier') ? 'supplier' : (StockControl::person($file->uploader_uuid)['name'] ?? null));

        return File::where('company_uuid', $order->company_uuid)->where('subject_uuid', $order->uuid)->orderBy('id')->get()
            ->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'kind' => data_get($file->meta, 'kind') ?: (str_starts_with((string) $file->content_type, 'image/') ? 'photo' : 'file'), 'from' => $by($file), 'is_receipt' => (bool) data_get($file->meta, 'receipt'), 'added_at' => $file->created_at?->toIso8601String(), 'size' => (int) $file->file_size, 'goes_out' => (bool) data_get($file->meta, 'with_order'), 'url' => $file->url, 'type' => $file->content_type])->all();
    }

    private static function addresses(mixed $list): array
    {
        $all = array_values(array_unique(array_filter(array_map('trim', is_array($list) ? $list : preg_split('/[,;\s]+/', (string) $list)))));
        foreach ($all as $one) {
            if (!filter_var($one, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException("{$one} is not an email address.");
            }
        }

        return $all;
    }

    /** Whether it may go out now, or why not. */
    public static function refusal(PurchaseOrder $order): ?string
    {
        $stage = Purchasing::stage($order);

        return match (true) {
            $order->revision_state === 'awaiting'                           => "Revision {$order->revision} is waiting for approval, so it cannot be sent yet.",
            in_array($stage, ['draft', 'awaiting_approval'], true)          => "{$order->order_number} is not approved yet, so it cannot be sent.",
            in_array($stage, Purchasing::DONE, true)                        => "{$order->order_number} is finished, so there is nothing to send.",
            default                                                         => null,
        };
    }

    /**
     * Email the order. When it does not go out the order stays as it is and says why.
     *
     * @param array{to: mixed, cc?: mixed, reply_to?: ?string, subject: string, message: string, files?: string[], ask_confirm?: bool, is_incoming?: bool} $data
     */
    public static function send(PurchaseOrder $order, array $data): PurchaseOrder
    {
        if ($why = self::refusal($order)) {
            throw new \RuntimeException($why);
        }
        $to = self::addresses($data['to'] ?? null);
        $cc = array_values(array_diff(self::addresses($data['cc'] ?? []), $to));
        if (!$to) {
            throw new \RuntimeException('Say who to send it to.');
        }
        $reply   = self::addresses($data['reply_to'] ?? null)[0] ?? null;
        $subject = trim((string) ($data['subject'] ?? '')) ?: "Purchase order {$order->order_number}";
        $chosen  = File::where('company_uuid', $order->company_uuid)->where('subject_uuid', $order->uuid)->whereIn('uuid', (array) ($data['files'] ?? []))->get();
        $link    = null;
        if ($data['ask_confirm'] ?? false) {
            $order->confirm_token ??= Str::random(48);
            $link = ['url' => url(config('pallet.api.routing.prefix', 'pallet') . "/purchase-confirmations/{$order->confirm_token}"), 'label' => 'Confirm this order'];
        }
        $files = [['name' => self::fileName($order), 'mime' => 'application/pdf', 'content' => self::pdf([$order])]];
        $names = [self::fileName($order)];
        foreach ($chosen as $file) {
            $files[] = ['name' => $file->original_filename, 'mime' => $file->content_type ?: 'application/octet-stream', 'content' => (string) $file->getFilesystem()->get($file->path)];
            $names[] = $file->original_filename;
        }
        $said = ['to' => implode(', ', $to), 'cc' => $cc, 'name' => data_get($order->contact, 'name'), 'subject' => $subject, 'files' => $names, 'revision' => max(1, (int) $order->revision)];
        try {
            Mail::to($to)->cc($cc)->send(new PurchaseOrderMail($subject, (string) ($data['message'] ?? ''), $files, $link, $reply));
        } catch (\Throwable $failed) {
            report($failed);
            $why = Str::limit(trim(preg_replace('/\s+/', ' ', $failed->getMessage())), 240);
            $order->fill(['send_error' => $why, 'sent_to' => implode(', ', $to)])->save();
            Purchasing::log($order, 'Send failed', 'emails', $said + ['error' => $why]);

            return $order->fresh();
        }

        return self::out($order, $said, (bool) ($data['is_incoming'] ?? true));
    }

    /** It went to the supplier some other way. */
    public static function markSent(PurchaseOrder $order, bool $isIncoming = true): PurchaseOrder
    {
        if ($why = self::refusal($order)) {
            throw new \RuntimeException($why);
        }

        return self::out($order, ['to' => null, 'revision' => max(1, (int) $order->revision)], $isIncoming);
    }

    private static function out(PurchaseOrder $order, array $said, bool $isIncoming): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $said, $isIncoming) {
            $isFirst = !$order->sent_at;
            $order->fill(['sent_at' => now(), 'sent_to' => $said['to'], 'send_error' => null, 'is_incoming' => $isIncoming]);
            if (in_array($order->status, ['approved', 'pending'], true)) {
                $order->status = 'sent';
            }
            $order->revision_state = null;
            $order->save();
            $isFirst && Purchasing::keepFirst($order);
            PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', max(1, (int) $order->revision))->first()?->fill(['status' => 'sent', 'sent_at' => now()])->save();
            Purchasing::log($order, $said['to'] ? 'Sent' : 'Marked sent', 'emails', $said);

            return $order->fresh();
        });
    }

    /** Ask the supplier where it is. */
    public static function remind(PurchaseOrder $order, array $data = []): PurchaseOrder
    {
        if (!Purchasing::isWithSupplier($order)) {
            throw new \RuntimeException("{$order->order_number} has not been sent, so there is nothing to remind them of.");
        }
        $start = self::draft($order);
        $to    = self::addresses($data['to'] ?? $start['to']);
        if (!$to) {
            throw new \RuntimeException("{$order->order_number}: the supplier has no email address.");
        }
        $words   = self::reminder($order);
        $subject = trim((string) ($data['subject'] ?? '')) ?: $words['subject'];
        $link    = $order->confirm_token && !$order->confirmed_at ? ['url' => url(config('pallet.api.routing.prefix', 'pallet') . "/purchase-confirmations/{$order->confirm_token}"), 'label' => 'Confirm this order'] : null;
        try {
            Mail::to($to)->send(new PurchaseOrderMail($subject, trim((string) ($data['message'] ?? '')) ?: $words['message'], [], $link, $start['reply_to']));
        } catch (\Throwable $failed) {
            report($failed);
            throw new \RuntimeException("{$order->order_number}: the reminder did not go out. " . Str::limit($failed->getMessage(), 160));
        }
        Purchasing::log($order, 'Reminded the supplier', 'emails', ['to' => implode(', ', $to), 'subject' => $subject]);

        return $order;
    }

    public static function reminder(PurchaseOrder $order): array
    {
        $late  = PurchaseDocument::daysLate($order, Purchasing::stage($order));
        $start = self::draft($order);
        $due   = $order->expected_delivery_at?->format('M j');
        $hi    = 'Hi ' . (Str::before((string) data_get($start['contact'], 'name'), ' ') ?: 'there') . ', ';
        $ask   = match (true) {
            $late > 0               => "our order {$order->order_number} was due on {$due} and has not arrived in full. When can we expect the rest?",
            !$order->confirmed_at   => "could you confirm our order {$order->order_number}" . ($due ? " and the {$due} delivery" : '') . '?',
            default                 => "is our order {$order->order_number}" . ($due ? " still on time for {$due}" : ' on its way') . '?',
        };

        return ['to' => $start['to'], 'subject' => "Purchase order {$order->order_number}" . ($late > 0 ? ' is late' : ''), 'message' => $hi . $ask . ' Regards, ' . (StockControl::person(session('user') ?: $order->assigned_to_uuid)['name'] ?? '')];
    }

    /**
     * What the supplier said they will bring. Nothing that was ordered changes, so it is no revision.
     *
     * @param array{reference: string, expected_at?: ?string, lines?: array<int, array{uuid: string, quantity: int, date?: ?string}>, file_uuid?: ?string} $data
     */
    public static function confirm(PurchaseOrder $order, array $data, bool $fromSupplier = false): PurchaseOrder
    {
        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            throw new \RuntimeException('Their reference is needed.');
        }

        return DB::transaction(function () use ($order, $data, $reference, $fromSupplier) {
            $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (!Purchasing::isWithSupplier($order)) {
                throw new \RuntimeException("{$order->order_number} is not with the supplier, so it cannot be confirmed.");
            }
            $short = [];
            foreach ((array) ($data['lines'] ?? []) as $line) {
                $item = $order->items->firstWhere('uuid', data_get($line, 'uuid'));
                if (!$item) {
                    continue;
                }
                $units = min((int) $item->quantity, max(0, (int) data_get($line, 'quantity', $item->quantity)));
                $item->fill(['confirmed_quantity' => $units, 'confirmed_for_at' => data_get($line, 'date') ? Carbon::parse($line['date']) : null])->save();
                if ($units < (int) $item->quantity) {
                    $short[] = ['name' => $item->product?->name ?? $item->sku, 'now' => $units, 'later' => (int) $item->quantity - $units, 'date' => $item->confirmed_for_at?->format('Y-m-d')];
                }
            }
            if (!empty($data['expected_at'])) {
                $order->expected_delivery_at = Carbon::parse($data['expected_at']);
            }
            $order->fill(['supplier_reference' => $reference, 'confirmed_at' => now(), 'status' => in_array(Purchasing::stage($order), ['sent'], true) ? 'confirmed' : $order->status])->save();
            PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', max(1, (int) $order->revision))->first()?->fill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
            if ($file = data_get($data, 'file_uuid')) {
                $file = File::where('company_uuid', $order->company_uuid)->where('uuid', $file)->where('subject_uuid', $order->uuid)->first();
                $file?->fill(['meta' => array_merge((array) $file->meta, ['kind' => 'confirmation', 'from_supplier' => true])])->save();
            }
            Purchasing::log($order, 'Confirmed', 'status', ['reference' => $reference, 'short' => $short, 'from_supplier' => $fromSupplier]);

            return $order->fresh();
        });
    }
}
