<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\Discrepancy;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Receipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Ending an order. One where nothing arrived is cancelled; one partly received is closed
 * short; one received in full is closed. Closing locks its costs until it is reopened.
 */
class PurchaseClosing
{
    public const CANCEL_REASONS = ['Ordered by mistake', 'No longer needed', 'Supplier cannot supply', 'Found a better price', 'Other'];
    public const SHORT_REASONS  = ['Supplier cannot supply', 'No longer needed', 'Bought elsewhere', 'Arrived too late', 'Other'];

    private static function received(PurchaseOrder $order): int
    {
        return (int) PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->sum('quantity_received');
    }

    /** Why this cannot be done to the order as it stands, or not by this person, or null. */
    public static function refusal(PurchaseOrder $order, string $what): ?string
    {
        $stage  = Purchasing::stage($order);
        $number = $order->order_number;

        return match ($what) {
            'cancel' => match (true) {
                ($units = self::received($order)) > 0  => "{$units} units of {$number} have been received, so it cannot be cancelled. Close it short to stop waiting for the rest, or return the units to the supplier.",
                $stage === 'awaiting_approval'         => "{$number} is waiting for approval. Withdraw it first.",
                in_array($stage, Purchasing::DONE)     => "{$number} is already " . str_replace('_', ' ', $stage) . '.',
                default                                => null,
            },
            'close_short' => match (true) {
                in_array($stage, Purchasing::DONE) => "{$number} is already " . str_replace('_', ' ', $stage) . '.',
                self::received($order) === 0       => "Nothing of {$number} has been received. Cancel it instead.",
                default                            => null,
            },
            'close'  => $stage === 'received' ? null : (in_array($stage, ['closed', 'closed_short', 'cancelled']) ? "{$number} is already " . str_replace('_', ' ', $stage) . '.' : "{$number} is not received in full. Close it short instead."),
            'reopen' => in_array($stage, ['closed', 'closed_short']) ? null : "{$number} is not closed.",
            default  => null,
        } ?? Access::refusal($what === 'cancel' ? 'cancel purchase-order' : 'close purchase-order');
    }

    /** What the closing sheets show before anything is done. */
    public static function show(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'supplier', 'warehouse']);
        $stage    = Purchasing::stage($order);
        $start    = $order->sent_at ? PurchaseMail::draft($order) : null;
        $receipts = Receipt::where('purchase_order_uuid', $order->uuid)->where('status', 'posted')->orderBy('id')->pluck('number')->all();
        $short    = $order->items->filter(fn ($item) => $item->outstanding_quantity > 0);

        return [
            'number'      => $order->order_number, 'status' => $stage, 'currency' => $order->currency, 'supplier' => $order->supplier?->name, 'email' => $start['to'] ?? null, 'sent_at' => $order->sent_at?->toIso8601String(), 'sent_to' => $order->sent_to, 'ordered_at' => ($order->order_created_at ?? $order->created_at)?->format('Y-m-d'), 'warehouse' => $order->warehouse?->name,
            'units'       => ['ordered' => (int) $order->items->sum('quantity'), 'received' => (int) $order->items->sum('quantity_received'), 'outstanding' => (int) $short->sum('outstanding_quantity')], 'receipts' => $receipts,
            'lines'       => $short->map(fn ($item) => ['item' => $item->uuid, 'name' => $item->product?->name ?? $item->sku, 'ordered' => (int) $item->quantity, 'received' => (int) $item->quantity_received, 'left' => (int) $item->outstanding_quantity, 'value' => Purchasing::net(['quantity' => $item->outstanding_quantity, 'unit_cost' => $item->line_cost, 'discount' => $item->discount]), 'reorder_point' => $item->product?->reorder_point])->values()->all(),
            'open'        => Discrepancy::where('purchase_order_uuid', $order->uuid)->whereIn('status', SupplierReturns::OPEN)->count(),
            'refusals'    => collect(['cancel', 'close_short', 'close', 'reopen'])->mapWithKeys(fn ($what) => [$what => self::refusal($order, $what)])->all(),
            'reasons'     => ['cancel' => self::CANCEL_REASONS, 'short' => self::SHORT_REASONS],
            'message'     => $order->sent_at ? ['cancel' => "Please cancel our {$order->order_number} of " . ($order->order_created_at ?? $order->created_at)?->format('M j') . '. Apologies for the trouble.'] : null,
            'may_reverse' => Access::can(Receiving::REVERSE),
        ];
    }

    public static function cancel(PurchaseOrder $order, array $data = []): PurchaseOrder
    {
        $order = self::end($order, 'cancel', 'cancelled', $data);
        if ($order->sent_at && ($data['tell'] ?? false)) {
            self::tell($order, "Purchase order {$order->order_number} is cancelled", trim((string) ($data['message'] ?? '')) ?: "Please cancel our {$order->order_number}.", 'CANCELLED', $data['reason'] ?? null);
        }

        return $order;
    }

    public static function closeShort(PurchaseOrder $order, array $data = []): PurchaseOrder
    {
        $lines = [];
        $order = self::end($order, 'close_short', 'closed_short', $data + ['reason' => 'Closed short'], function (PurchaseOrder $order) use (&$lines) {
            foreach (PurchaseOrderItem::with('product')->where('purchase_order_uuid', $order->uuid)->lockForUpdate()->get() as $item) {
                if (($units = Receiving::closeLine($item)) > 0) {
                    $lines[] = ['name' => $item->product?->name ?? $item->sku, 'units' => $units];
                }
            }

            return ['lines' => $lines];
        });
        if ($data['tell'] ?? false) {
            $list = collect($lines)->map(fn ($line) => "{$line['units']} × {$line['name']}")->implode(', ');
            self::tell($order, "Purchase order {$order->order_number} is closed", "We are closing our {$order->order_number} as it stands. Please do not send what is still open: {$list}.", 'CLOSED SHORT', $data['reason'] ?? null);
        }

        return $order;
    }

    public static function close(PurchaseOrder $order, array $data = []): PurchaseOrder
    {
        return self::end($order, 'close', 'closed', $data);
    }

    private static function end(PurchaseOrder $order, string $what, string $status, array $data, ?callable $also = null): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $what, $status, $data, $also) {
            $order = PurchaseOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order, $what)) {
                throw new \RuntimeException($why);
            }
            $more          = $also ? $also($order) : [];
            $order->status = $status;
            $order->meta   = array_merge((array) $order->meta, ['closed_reason' => $data['reason'] ?? null, 'closed_at' => now()->toIso8601String(), 'closed_by' => session('user')]);
            $order->save();
            Receipt::where('purchase_order_uuid', $order->uuid)->where('status', 'draft')->get()->each->delete();
            PurchaseApproval::where('purchase_order_uuid', $order->uuid)->whereIn('status', ['waiting', 'queued'])->update(['status' => 'withdrawn']);
            Purchasing::log($order, ['cancel' => 'Cancelled', 'close_short' => 'Closed short', 'close' => 'Closed'][$what], $status, $more, $data['reason'] ?? null);

            return $order->fresh();
        });
    }

    public static function reopen(PurchaseOrder $order, ?string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = PurchaseOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order, 'reopen')) {
                throw new \RuntimeException($why);
            }
            if (!trim((string) $reason)) {
                throw new \RuntimeException('Say why it is reopened.');
            }
            $items = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get();
            foreach ($items as $item) {
                // what was given up on is expected again
                if ((int) $item->closed_short > 0) {
                    $item->closed_short = 0;
                    $item->meta         = array_diff_key((array) $item->meta, ['closed_short' => 1]);
                    $item->status       = $item->outstanding_quantity <= 0 ? 'received' : ((int) $item->quantity_received > 0 ? 'partial' : 'pending');
                    $item->save();
                }
            }
            $order->status = $items->every(fn ($item) => $item->outstanding_quantity <= 0) ? 'received' : 'partial';
            $order->meta   = array_diff_key((array) $order->meta, ['closed_reason' => 1, 'closed_at' => 1, 'closed_by' => 1]);
            $order->save();
            Purchasing::log($order, 'Reopened', 'reopened', [], $reason);

            return $order->fresh();
        });
    }

    /** Write to the supplier with the order attached as it stands now. The order has ended either way. */
    private static function tell(PurchaseOrder $order, string $subject, string $message, string $mark, ?string $reason): void
    {
        $order->loadMissing(['supplier', 'warehouse']);
        $start = PurchaseMail::draft($order);
        if (!$start['to']) {
            Purchasing::log($order, 'Supplier not told', 'emails', ['error' => 'The supplier has no email address.']);

            return;
        }
        $who = Str::before((string) data_get($start['contact'], 'name'), ' ');
        try {
            $pdf = ReceivingSheet::pdf('purchase-order-ended', ['order' => $order->loadMissing(['items.product']), 'mark' => $mark, 'reason' => $reason]);
            Mail::to($start['to'])->send(new PurchaseOrderMail($subject, ($who ? "Hi {$who}, " : '') . $message, [['name' => "{$order->order_number} " . strtolower($mark) . '.pdf', 'mime' => 'application/pdf', 'content' => $pdf]], null, $start['reply_to']));
            Purchasing::log($order, 'Told the supplier', 'emails', ['to' => $start['to'], 'subject' => $subject]);
        } catch (\Throwable $failed) {
            report($failed);
            Purchasing::log($order, 'Supplier not told', 'emails', ['to' => $start['to'], 'error' => Str::limit($failed->getMessage(), 200)]);
        }
    }

    /** Orders received in full long enough ago, with nothing left to settle. Only when the company asked for it. */
    public static function closeOld(string $company): int
    {
        $days = PalletSettings::get('receiving.auto_close_days', null, $company);
        if (!is_numeric($days) || (int) $days < 1) {
            return 0;
        }
        $had = session('company');
        session(['company' => $company]);
        $done = 0;
        foreach (PurchaseOrder::where('company_uuid', $company)->where('status', 'received')->get() as $order) {
            $last = Receipt::where('purchase_order_uuid', $order->uuid)->where('status', 'posted')->max('posted_at');
            $open = Discrepancy::where('purchase_order_uuid', $order->uuid)->whereIn('status', SupplierReturns::OPEN)->exists();
            if ($last && !$open && now()->subDays((int) $days)->gte($last)) {
                self::close($order, ['reason' => "Received {$days} days ago with nothing open"]);
                $done++;
            }
        }
        session(['company' => $had]);

        return $done;
    }
}
