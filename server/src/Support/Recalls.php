<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Batch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Telling customers about a recall: who received units of the lot and has an email address,
 * the message they get, and the record on the lot of who was told, when, and what failed.
 * Nobody is written to twice about the same recall unless somebody asks for it.
 */
class Recalls
{
    public const RIGHT  = 'recall batch';
    public const TOKENS = ['name', 'units', 'product', 'lot', 'orders', 'company'];

    public static function refusal(): ?string
    {
        return Access::isInstalled() ? Access::refusal(self::RIGHT) : null;
    }

    /** When the recall that is on began; notices before it belong to an earlier one. */
    private static function since(Batch $batch): ?string
    {
        return Audit::where('auditable_uuid', $batch->uuid)->where('type', 'recalled')->orderByDesc('id')->value('created_at');
    }

    /** Every notice written for the recall that is on, oldest first. */
    public static function notices(Batch $batch): Collection
    {
        $since = self::since($batch);

        return collect((array) data_get($batch->meta, 'recall_notices', []))->filter(fn ($notice) => !$since || (string) ($notice['at'] ?? '') >= \Illuminate\Support\Carbon::parse($since)->toIso8601String())->values();
    }

    /**
     * The customers the trace found, one line for each address: the units they received, on
     * which orders, and whether they were told. Those without an address are listed apart.
     *
     * @return array{recipients: Collection, without_email: Collection}
     */
    public static function customers(Batch $batch, ?array $trace = null): array
    {
        $orders = collect(($trace ?? Lots::trace($batch))['orders']);
        // an order's own contact answers for it when the customer has no address
        $own    = DB::table('pallet_sales_orders')->where('company_uuid', session('company'))->whereIn('public_id', $orders->pluck('link.id')->filter()->unique())->pluck('contact', 'public_id')->map(fn ($contact) => json_decode($contact ?? 'null', true));
        $told   = self::notices($batch)->groupBy('email');
        $rows   = $orders->map(function ($order) use ($own) {
            $contact = (array) ($own[$order['link']['id'] ?? ''] ?? []);
            $email   = mb_strtolower(trim((string) (($order['email'] ?? null) ?: ($contact['email'] ?? ''))));

            return ['email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null, 'name' => ($order['customer'] ?? null) ?: ($contact['name'] ?? null), 'phone' => ($order['phone'] ?? null) ?: ($contact['phone'] ?? null), 'units' => (int) $order['units'], 'order' => $order['reference']];
        });
        $line = fn (Collection $set) => ['name' => $set->pluck('name')->filter()->first(), 'phone' => $set->pluck('phone')->filter()->first(), 'units' => (int) $set->sum('units'), 'orders' => $set->pluck('order')->filter()->unique()->values()->all()];

        return [
            'recipients' => $rows->whereNotNull('email')->groupBy('email')->map(function ($set, $email) use ($line, $told) {
                $sent   = collect($told[$email] ?? [])->where('status', 'sent')->last();
                $failed = collect($told[$email] ?? [])->last();

                return ['email' => $email] + $line($set) + ['told_at' => $sent['at'] ?? null, 'failed' => $failed && $failed['status'] === 'failed' && (!$sent || $failed['at'] > $sent['at']) ? ($failed['error'] ?? 'It did not go out.') : null];
            })->sortBy(fn ($to) => mb_strtolower($to['name'] ?? $to['email']))->values(),
            'without_email' => $rows->whereNull('email')->groupBy(fn ($row) => $row['name'] ?? $row['order'])->map(fn ($set) => $line($set))->values(),
        ];
    }

    private static function company(Batch $batch): string
    {
        return PalletSettings::get('purchasing.pdf.company_name') ?: (string) DB::table('companies')->where('uuid', $batch->company_uuid)->value('name');
    }

    /** What the message starts as. Words in braces are filled in for each customer. */
    public static function draft(Batch $batch): array
    {
        $batch->loadMissing('product');

        return [
            'subject' => 'Recall of ' . ($batch->product?->name ?? 'a product') . ", lot {$batch->batch_number}",
            'message' => "Hello {name},\n\nwe are recalling {product}, lot {lot}. Our records show that {units} of it went to you, on {orders}.\n\nPlease stop using or selling what you still have and set it aside. Reply to this email and we will arrange its return or replacement.\n\nRegards, {company}",
            'tokens'  => self::TOKENS,
        ];
    }

    /** The subject or the message as one customer gets it. */
    public static function write(Batch $batch, string $text, array $recipient): string
    {
        $batch->loadMissing('product');

        return strtr($text, [
            '{name}'   => ($recipient['name'] ?? null) ?: 'there', '{units}' => number_format((int) ($recipient['units'] ?? 0)), '{product}' => $batch->product?->name ?? 'the product', '{lot}' => $batch->batch_number,
            '{orders}' => implode(', ', (array) ($recipient['orders'] ?? [])) ?: 'your order', '{company}' => self::company($batch),
        ]);
    }

    /** Everything the trace and the sheet show about telling customers. */
    public static function state(Batch $batch, ?array $trace = null): array
    {
        $people = self::customers($batch, $trace);
        $names  = fn ($notice) => $notice + ['by_name' => StockControl::person($notice['by'] ?? null)['name'] ?? null];

        return $people + ['notices' => self::notices($batch)->map($names)->reverse()->values(), 'draft' => self::draft($batch), 'is_on' => Lots::statusOf($batch) === 'recalled', 'refusal' => self::refusal(), 'reply_to' => DB::table('users')->where('uuid', session('user'))->value('email')];
    }

    /**
     * Writes to the chosen customers, one email each. Only addresses the trace found can be
     * written to. Somebody already told is left out unless `$again`.
     *
     * @param array<int, string> $emails
     *
     * @return array{sent: array, failed: array, skipped: array, previews?: array}
     */
    public static function send(Batch $batch, array $emails, string $subject, string $message, bool $again = false, bool $dryRun = false): array
    {
        if ($why = self::refusal()) {
            throw new \RuntimeException($why);
        }
        $batch   = $batch->fresh() ?? $batch;
        $emails  = array_values(array_unique(array_map(fn ($email) => mb_strtolower(trim((string) $email)), $emails)));
        $chosen  = self::customers($batch)['recipients']->whereIn('email', $emails)->values();
        $subject = trim($subject);
        $message = trim($message);
        if ($dryRun) {
            return ['previews' => $chosen->map(fn ($to) => ['email' => $to['email'], 'subject' => self::write($batch, $subject, $to), 'text' => self::write($batch, $message, $to), 'is_told' => (bool) $to['told_at']])->all(), 'sent' => [], 'failed' => [], 'skipped' => []];
        }
        if (Lots::statusOf($batch) !== 'recalled') {
            throw new \RuntimeException('Start the recall first. Customers are written to about a recall that is on.');
        }
        if ($chosen->isEmpty()) {
            throw new \RuntimeException('Tick at least one customer with an email address.');
        }
        if ($subject === '' || $message === '') {
            throw new \RuntimeException('Write a subject and a message first.');
        }
        $answer = DB::table('users')->where('uuid', session('user'))->value('email');
        $told   = ['sent' => [], 'failed' => [], 'skipped' => []];
        foreach ($chosen as $to) {
            if ($to['told_at'] && !$again) {
                $told['skipped'][] = $to['email'];
                continue;
            }
            $notice = ['email' => $to['email'], 'name' => $to['name'], 'units' => $to['units'], 'orders' => $to['orders'], 'subject' => self::write($batch, $subject, $to), 'at' => now()->toIso8601String(), 'by' => session('user'), 'again' => (bool) $to['told_at']];
            try {
                Mail::to($to['email'])->send(new PurchaseOrderMail($notice['subject'], self::write($batch, $message, $to), [], null, $answer));
                $notice['status'] = 'sent';
            } catch (\Throwable $failed) {
                report($failed);
                $notice += ['status' => 'failed', 'error' => Str::limit($failed->getMessage(), 200)];
            }
            // kept at once, so a later failure cannot lose who was already written to
            DB::transaction(function () use ($batch, $notice) {
                $locked = Batch::where('uuid', $batch->uuid)->lockForUpdate()->firstOrFail();
                $meta   = (array) $locked->meta;
                $locked->forceFill(['meta' => array_merge($meta, ['recall_notices' => [...(array) ($meta['recall_notices'] ?? []), $notice]])])->saveQuietly();
            });
            $told[$notice['status']][] = $to['email'];
        }
        $batch->refresh();
        if ($told['sent'] || $told['failed']) {
            Lots::log($batch, 'Recall Notice Sent', 'recall_notice', null, ['sent' => count($told['sent']), 'failed' => count($told['failed']), 'to' => $told['sent'], 'failed_to' => $told['failed'], 'again' => $again, 'subject' => $subject]);
        }

        return $told;
    }
}
