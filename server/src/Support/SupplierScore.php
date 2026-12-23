<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How well a supplier delivers. A delivery is a posted receipt, or what an order took in before
 * receipts were kept. It is on time when it came on or before the day the supplier confirmed,
 * else the day the order expected.
 */
class SupplierScore
{
    /** Deliveries of some suppliers, or of all, newest first. */
    public static function deliveries(?array $suppliers = null, ?Carbon $since = null): Collection
    {
        $orders = DB::table('pallet_purchase_orders')->where('company_uuid', session('company'))->whereNull('deleted_at')->whereNotNull('supplier_uuid')->when($suppliers !== null, fn ($query) => $query->whereIn('supplier_uuid', $suppliers))
            ->get(['uuid', 'public_id', 'order_number', 'supplier_uuid', 'status', 'expected_delivery_at', 'sent_at', 'order_created_at', 'created_at'])->keyBy('uuid');
        if ($orders->isEmpty()) {
            return collect();
        }
        $lines    = DB::table('pallet_purchase_order_items')->whereIn('purchase_order_uuid', $orders->keys())->whereNull('deleted_at')->groupBy('purchase_order_uuid')->selectRaw('purchase_order_uuid, sum(quantity) as ordered, sum(coalesce(quantity_received, 0)) as received, max(received_at) as at, max(confirmed_for_at) as confirmed')->get()->keyBy('purchase_order_uuid');
        $receipts = DB::table('pallet_receipts')->whereIn('purchase_order_uuid', $orders->keys())->whereNull('deleted_at')->where('status', 'posted')->orderBy('posted_at')->orderBy('id')->get(['uuid', 'public_id', 'number', 'purchase_order_uuid', 'arrived_at', 'posted_at', 'accepted', 'quarantined', 'damaged'])->groupBy('purchase_order_uuid');
        $issues   = DB::table('pallet_discrepancies')->whereIn('purchase_order_uuid', $orders->keys())->whereNull('deleted_at')->get(['receipt_uuid', 'purchase_order_uuid', 'type', 'quantity'])->groupBy('receipt_uuid');

        return $orders->flatMap(function ($order) use ($lines, $receipts, $issues) {
            $line = $lines->get($order->uuid);
            $due  = ($line?->confirmed ?? null) ?: $order->expected_delivery_at;
            $due  = $due ? Carbon::parse($due)->startOfDay() : null;
            $from = Carbon::parse($order->sent_at ?: ($order->order_created_at ?: $order->created_at))->startOfDay();
            $row  = fn ($at, array $more) => $more + ['supplier_uuid' => $order->supplier_uuid, 'order' => ['uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $order->status], 'due' => $due?->format('Y-m-d'), 'at' => $at?->format('Y-m-d'), 'days_late' => $due && $at ? (int) $due->diffInDays($at, false) : null, 'days' => $at ? max(0, (int) $from->diffInDays($at, false)) : null];
            $sum  = 0;
            $rows = $receipts->get($order->uuid, collect())->values()->map(function ($receipt, $index) use ($row, $line, $issues, &$sum) {
                $sum += (int) $receipt->accepted + (int) $receipt->quarantined;

                return $row(Carbon::parse($receipt->arrived_at ?: $receipt->posted_at)->startOfDay(), ['receipt' => $receipt->number, 'receipt_id' => $receipt->public_id, 'is_first' => $index === 0, 'fill' => $line?->ordered > 0 ? min(100, round($sum / $line->ordered * 100)) : null, 'damaged' => (int) $receipt->damaged, 'issues' => $issues->get($receipt->uuid, collect())->groupBy('type')->map(fn ($group) => (int) $group->sum('quantity'))->all()]);
            });
            if ($rows->isEmpty() && $line?->at && $line->received > 0) {
                $rows = collect([$row(Carbon::parse($line->at)->startOfDay(), ['receipt' => null, 'receipt_id' => null, 'is_first' => true, 'fill' => $line->ordered > 0 ? min(100, round($line->received / $line->ordered * 100)) : null, 'damaged' => 0, 'issues' => []])]);
            }

            return $rows;
        })->when($since, fn ($rows) => $rows->filter(fn ($row) => $row['at'] >= $since->format('Y-m-d')))->sortByDesc('at')->values();
    }

    /** On time, per supplier, in percent. */
    public static function summary(): Collection
    {
        return self::deliveries()->groupBy('supplier_uuid')->map(fn ($rows) => ['deliveries' => $rows->whereNotNull('days_late')->count(), 'on_time' => self::onTime($rows)]);
    }

    private static function onTime(Collection $rows): ?int
    {
        $dated = $rows->whereNotNull('days_late');

        return $dated->isEmpty() ? null : (int) round($dated->where('days_late', '<=', 0)->count() / $dated->count() * 100);
    }

    /** @return array<string, mixed> */
    public static function of(Supplier $supplier, ?Collection $rows = null): array
    {
        $rows ??= self::deliveries([$supplier->uuid]);
        $days  = $rows->where('is_first', true)->pluck('days')->filter(fn ($days) => $days !== null);
        $ended = DB::table('pallet_purchase_orders as o')->join('pallet_purchase_order_items as i', 'i.purchase_order_uuid', '=', 'o.uuid')->where('o.company_uuid', $supplier->company_uuid)->where('o.supplier_uuid', $supplier->uuid)->whereNull('o.deleted_at')->whereNull('i.deleted_at')->whereIn('o.status', ['received', 'closed', 'closed_short'])->selectRaw('sum(i.quantity) as ordered, sum(case when i.quantity_received > i.quantity then i.quantity else coalesce(i.quantity_received, 0) end) as received')->first();

        return [
            'on_time' => self::onTime($rows), 'on_time_count' => $rows->whereNotNull('days_late')->where('days_late', '<=', 0)->count(), 'deliveries' => $rows->whereNotNull('days_late')->count(), 'receipts' => $rows->count(),
            'lead'    => $days->isEmpty() ? null : ['average' => round($days->avg(), 1), 'fastest' => (int) $days->min(), 'slowest' => (int) $days->max()],
            'fill'    => $ended?->ordered > 0 ? (int) round($ended->received / $ended->ordered * 100) : null, 'damaged' => $rows->where('damaged', '>', 0)->count(),
        ];
    }

    /** What was received in the last year, per currency. */
    public static function spend(Supplier $supplier): array
    {
        return DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->where('o.company_uuid', $supplier->company_uuid)->where('o.supplier_uuid', $supplier->uuid)->whereNull('o.deleted_at')->whereNull('i.deleted_at')
            ->where('i.quantity_received', '>', 0)->whereRaw('coalesce(i.received_at, o.created_at) >= ?', [now()->subYear()->toDateTimeString()])->groupBy('o.currency')
            ->selectRaw('o.currency, sum(i.quantity_received * coalesce(i.unit_cost, i.unit_price, 0) * (1 - coalesce(i.discount, 0) / 100)) as value')->get()->filter(fn ($row) => $row->value > 0)->map(fn ($row) => ['currency' => $row->currency ?: Suppliers::currency($supplier), 'value' => round((float) $row->value)])->values()->all();
    }

    /** The whole performance tab. */
    public static function performance(Supplier $supplier, int $months = 12): array
    {
        $from    = now()->startOfMonth()->subMonths($months - 1);
        $rows    = self::deliveries([$supplier->uuid], $from);
        $byMonth = $rows->whereNotNull('days_late')->groupBy(fn ($row) => substr($row['at'], 0, 7));
        $returns = DB::table('pallet_supplier_returns')->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->whereIn('status', ['shipped', 'credited'])->where('created_at', '>=', $from)->groupBy('currency')->selectRaw('currency, count(*) as n, sum(value) as value')->get();
        $prices  = ProductSupplier::where('supplier_uuid', $supplier->uuid)->where('previous_cost', '>', 0)->whereNotNull('unit_cost')->get(['unit_cost', 'previous_cost'])->map(fn ($row) => ((float) $row->unit_cost / (float) $row->previous_cost - 1) * 100);
        // orders nothing has come of yet, and the ones that never will
        $waiting = PurchaseDocument::rows()->where('pallet_purchase_orders.supplier_uuid', $supplier->uuid)->whereNotIn('pallet_purchase_orders.uuid', $rows->pluck('order.uuid')->unique())->where('pallet_purchase_orders.expected_delivery_at', '>=', $from)->where(fn ($where) => $where->where('pallet_purchase_orders.expected_delivery_at', '<', now()->startOfDay())->orWhere('pallet_purchase_orders.status', 'cancelled'))->get()
            ->filter(fn ($order) => (int) $order->received === 0 && in_array(Purchasing::stage($order, (int) $order->line_count), ['sent', 'confirmed', 'partial', 'cancelled'], true))
            ->map(fn ($order) => ['order' => ['uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $order->status], 'receipt' => null, 'due' => $order->expected_delivery_at->format('Y-m-d'), 'at' => null, 'days_late' => $order->status === 'cancelled' ? null : PurchaseDocument::daysLate($order, Purchasing::stage($order, (int) $order->line_count)), 'fill' => 0, 'damaged' => 0, 'issues' => [], 'is_cancelled' => $order->status === 'cancelled']);

        return [
            'months'  => collect(range(0, $months - 1))->map(function ($step) use ($from, $byMonth) {
                $month = $from->copy()->addMonths($step)->format('Y-m');
                $rows  = $byMonth->get($month, collect());

                return ['month' => $month, 'deliveries' => $rows->count(), 'in_time' => $rows->where('days_late', '<=', 0)->count(), 'on_time' => self::onTime($rows)];
            })->all(),
            'score'   => self::of($supplier, $rows), 'quoted' => data_get(Suppliers::terms($supplier), 'lead_time_days'),
            'quality' => ['damaged' => $rows->where('damaged', '>', 0)->count(), 'receipts' => $rows->count(), 'failed' => DB::table('pallet_discrepancies')->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->where('type', 'quality')->where('created_at', '>=', $from)->count(), 'returns' => (int) $returns->sum('n'), 'returned' => $returns->map(fn ($row) => ['currency' => $row->currency, 'value' => (float) $row->value])->values(), 'prices' => $prices->isEmpty() ? null : round($prices->avg(), 1)],
            'rows'    => $waiting->concat($rows)->take(200)->values()->all(), 'count' => $rows->count() + $waiting->count(),
        ];
    }
}
