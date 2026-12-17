<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\Wave;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MetricsController.
 *
 * Provides aggregated data endpoints for the Pallet dashboard widgets.
 * All endpoints are scoped to the authenticated company.
 */
class MetricsController extends Controller
{
    protected function lowStockQuery(string $companyUuid)
    {
        return Inventory::where('company_uuid', $companyUuid)
            ->where('min_quantity', '>', 0)
            ->whereColumn('available_quantity', '<=', 'min_quantity');
    }

    protected function openStatuses(): array
    {
        return ['pending', 'partial', 'partially_received', 'partially_fulfilled', 'active', 'assigned', 'released', 'approved', 'in_progress', 'in_transit'];
    }

    protected function metric(string $label, $value, string $format = 'number', ?string $footnote = null): array
    {
        return [
            'label'    => $label,
            'value'    => $value,
            'format'   => $format,
            'footnote' => $footnote,
        ] + ($format === 'currency' ? ['currency' => PalletSettings::currency()] : []);
    }

    /**
     * Stock value, and an honest answer when there is nothing to value it with.
     *
     * The tile read "$0" against 94 units on hand. Arithmetically that was correct —
     * every inventory row had a null unit_cost and COALESCE turned each into zero — but
     * a warehouse holding stock and reporting no value reads as a broken tile, not as
     * missing cost data. It is the same zero-versus-unknown confusion as a 0% accuracy
     * rendering as a dash, in the opposite direction.
     *
     * Falling back to the product's sale price was the tempting fix and is the wrong
     * one: valuation is a cost figure, and quietly substituting price would misstate it
     * on a number people reconcile against their books.
     *
     * So when nothing on hand carries a cost the value is null — the tile shows a dash —
     * and the footnote says why. When only part of the stock is costed the value is
     * real but partial, and the footnote says how much it excludes rather than letting
     * an understated total pass as complete.
     */
    protected function stockValueMetric($totals): array
    {
        $value         = round((float) ($totals->stock_value ?? 0), 2);
        $uncostedUnits = (int) ($totals->uncosted_units ?? 0);
        $totalUnits    = (int) ($totals->total_units ?? 0);

        if ($totalUnits > 0 && $uncostedUnits >= $totalUnits) {
            return $this->metric('Stock Value', null, 'currency', 'No unit cost recorded on any stock');
        }

        if ($uncostedUnits > 0) {
            return $this->metric('Stock Value', $value, 'currency', "Excludes {$uncostedUnits} units with no unit cost");
        }

        return $this->metric('Stock Value', $value, 'currency', 'On-hand inventory value');
    }

    /**
     * GET pallet/metrics/kpis.
     *
     * Returns the individual KPI metrics consumed by Pallet dashboard tiles.
     */
    public function kpis(Request $request)
    {
        $companyUuid = session('company');

        $totals = Inventory::where('company_uuid', $companyUuid)
            ->selectRaw('
                SUM(quantity) as total_units,
                SUM(available_quantity) as available_units,
                SUM(reserved_quantity) as reserved_units,
                SUM(quantity * COALESCE(unit_cost, 0)) as stock_value,
                SUM(CASE WHEN unit_cost IS NULL THEN quantity ELSE 0 END) as uncosted_units
            ')
            ->first();

        $productCount       = Product::where('company_uuid', $companyUuid)->count();
        $variantCount       = ProductVariant::where('company_uuid', $companyUuid)->count();
        $lowStockCount      = $this->lowStockQuery($companyUuid)->count();
        $expiringSoonCount  = Inventory::where('company_uuid', $companyUuid)->expiringSoon(30)->count();
        $openPurchaseOrders = PurchaseOrder::where('company_uuid', $companyUuid)->whereIn('status', Warehouses::INCOMING_PURCHASE)->count();
        $openFulfillment    = InventoryReservation::where('company_uuid', $companyUuid)->active()->count()
            + PickList::where('company_uuid', $companyUuid)->whereIn('status', ['pending', 'assigned', 'in_progress'])->count()
            + Wave::where('company_uuid', $companyUuid)->whereIn('status', ['pending', 'released', 'in_progress'])->count();

        return response()->json([
            'total_skus'       => $this->metric('Total SKUs', $productCount + $variantCount, 'number', "{$productCount} products, {$variantCount} variants"),
            'available_units'  => $this->metric('Available Units', (int) ($totals->available_units ?? 0), 'number', 'Ready to promise'),
            'reserved_units'   => $this->metric('Reserved Units', (int) ($totals->reserved_units ?? 0), 'number', 'Committed to orders'),
            'stock_value'      => $this->stockValueMetric($totals),
            'low_stock'        => $this->metric('Low Stock', $lowStockCount, 'number', 'At or below minimum'),
            'expiring_soon'    => $this->metric('Expiring Soon', $expiringSoonCount, 'number', 'Next 30 days'),
            'open_pos'         => $this->metric('Open POs', $openPurchaseOrders, 'number', 'Awaiting receipt'),
            'open_fulfillment' => $this->metric('Open Fulfillment', $openFulfillment, 'number', 'Reservations, waves, and picks'),
        ]);
    }

    /**
     * Ledger transaction types that change what is physically on hand. Reservations and
     * releases move availability only, so a series built from them would double count.
     */
    protected const ON_HAND_TYPES = ['received', 'adjusted', 'fulfilled', 'fulfilled_reserved', 'transferred', 'counted', 'written_off', 'returned', 'returned_to_supplier'];

    protected function scopeWarehouse($query, Request $request, string $column)
    {
        $warehouse = $request->input('warehouse');

        return $warehouse ? $query->where($column, $warehouse) : $query;
    }

    /**
     * Daily on-hand for the last $days days, ending at today's actual total.
     *
     * Walked backwards from the current total by subtracting each day's ledger net, so
     * the series always ends on the figure the stock list shows even where older history
     * is incomplete. Index 0 is the oldest day.
     */
    protected function onHandSeries(Request $request, int $days, int $current): array
    {
        $since = now()->startOfDay()->subDays($days - 1);
        $net   = $this->scopeWarehouse(DB::table('pallet_stock_transactions'), $request, 'destination_uuid')
            ->where('company_uuid', session('company'))
            ->whereNull('deleted_at')
            ->whereIn('transaction_type', self::ON_HAND_TYPES)
            ->where(DB::raw('COALESCE(transaction_created_at, created_at)'), '>=', $since)
            ->selectRaw('DATE(COALESCE(transaction_created_at, created_at)) as date, SUM(quantity) as net')
            ->groupBy('date')
            ->pluck('net', 'date');

        $series  = [];
        $balance = $current;
        for ($offset = 0; $offset < $days; $offset++) {
            $date = now()->subDays($offset)->toDateString();
            array_unshift($series, ['date' => $date, 'value' => $balance]);
            $balance -= (int) ($net[$date] ?? 0);
        }

        return $series;
    }

    /**
     * The dashboard period: `from` and `to` as dates, the current month to date when
     * neither is given. The comparison period is the same length immediately before it,
     * named as the previous month when the period is a calendar month.
     */
    protected function period(Request $request): array
    {
        $to   = $request->filled('to') ? Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        if ($to->isFuture()) {
            $to = now()->endOfDay();
        }
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $days       = min(366, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $prevTo     = $from->copy()->subDay()->endOfDay();
        $prevFrom   = $prevTo->copy()->subDays($days - 1)->startOfDay();
        $isMonth    = $from->day === 1 && ($to->isSameDay($from->copy()->endOfMonth()) || ($to->isSameMonth($from) && $to->isToday()));
        $compare    = $isMonth ? 'vs ' . $from->copy()->subMonthNoOverflow()->format('M Y') : "vs previous {$days} days";

        return compact('from', 'to', 'prevFrom', 'prevTo', 'days', 'compare');
    }

    /**
     * Daily on hand from `from` to `to`, walked back from today's actual total through the
     * ledger, plus the figure at the end of the day before `from`, which the delta
     * compares against.
     */
    protected function onHandBetween(Request $request, Carbon $from, Carbon $to, int $current): array
    {
        $net = $this->scopeWarehouse(DB::table('pallet_stock_transactions'), $request, 'destination_uuid')
            ->where('company_uuid', session('company'))
            ->whereNull('deleted_at')
            ->whereIn('transaction_type', self::ON_HAND_TYPES)
            ->where(DB::raw('COALESCE(transaction_created_at, created_at)'), '>=', $from)
            ->selectRaw('DATE(COALESCE(transaction_created_at, created_at)) as date, SUM(quantity) as net')
            ->groupBy('date')
            ->pluck('net', 'date');

        $values  = [];
        $balance = $current;
        for ($day = now()->startOfDay(); $day->greaterThanOrEqualTo($from->copy()->startOfDay()); $day->subDay()) {
            $date          = $day->toDateString();
            $values[$date] = $balance;
            $balance -= (int) ($net[$date] ?? 0);
        }

        // Stock cannot be negative. Where the ledger does not reconcile back that far (rows
        // written before every movement was recorded), walking back goes below zero; those
        // days read as zero rather than as a negative count.
        $series = [];
        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $series[] = max(0, $values[$day->toDateString()] ?? $current);
        }

        return ['series' => $series, 'before' => max(0, $balance)];
    }

    /**
     * GET pallet/int/v1/metrics/overview?warehouse=&from=&to=.
     *
     * The six dashboard KPIs for the period. On hand and available carry a daily series
     * and a delta against the previous period; the others carry a short chip and a
     * sentence saying what they are made of. Low stock counts products, not stock rows:
     * those out of stock everywhere in scope and those at or below their reorder point.
     */
    public function overview(Request $request)
    {
        $company = session('company');
        $period  = $this->period($request);

        $totals = $this->scopeWarehouse(Inventory::where('company_uuid', $company), $request, 'warehouse_uuid')
            ->selectRaw('
                COALESCE(SUM(quantity), 0) as on_hand,
                COALESCE(SUM(available_quantity), 0) as available,
                COALESCE(SUM(reserved_quantity), 0) as reserved,
                SUM(quantity * COALESCE(unit_cost, 0)) as stock_value,
                SUM(CASE WHEN unit_cost IS NULL THEN quantity ELSE 0 END) as uncosted_units,
                SUM(quantity) as total_units
            ')
            ->first();

        $onHand   = (int) $totals->on_hand;
        $reserved = (int) $totals->reserved;
        $trend    = $this->onHandBetween($request, $period['from'], $period['to'], $onHand);
        $end      = end($trend['series']) ?: $onHand;
        // Reservations are not kept as history, so availability over the period is on
        // hand less what is reserved now; the delta says the same thing as on hand's.
        $availableSeries = array_map(fn ($value) => max(0, $value - $reserved), $trend['series']);

        // Reserved: the active holds, named by their order when there is one.
        $holds     = $this->scopeWarehouse(InventoryReservation::where('company_uuid', $company)->active(), $request, 'warehouse_uuid');
        $holdCount = (clone $holds)->count();
        $holdOrder = $holdCount === 1 ? (clone $holds)->first() : null;
        $holdRef   = $holdOrder && $holdOrder->sales_order_uuid ? SalesOrder::where('uuid', $holdOrder->sales_order_uuid)->value('order_number') : null;

        // Incoming: outstanding units on open purchase orders, and how many orders.
        $openStatuses = Warehouses::INCOMING_PURCHASE;
        $openOrders   = $this->scopeWarehouse(PurchaseOrder::where('company_uuid', $company)->whereIn('status', $openStatuses)->where('is_incoming', true), $request, 'warehouse_uuid');
        $orderCount   = (clone $openOrders)->count();
        $lines        = DB::table('pallet_purchase_order_items')->whereNull('deleted_at')->whereIn('purchase_order_uuid', (clone $openOrders)->select('uuid'))
            ->selectRaw('COUNT(*) as line_count, COALESCE(SUM(CASE WHEN quantity > quantity_received + closed_short THEN quantity - quantity_received - closed_short ELSE 0 END), 0) as outstanding')->first();
        $earliest     = (clone $openOrders)->whereNotNull('expected_delivery_at')->min('expected_delivery_at');
        $incomingNote = !$orderCount ? 'nothing on order' : (!(int) $lines->line_count ? 'no lines yet' : ($earliest ? 'next due ' . Carbon::parse($earliest)->format('M j') : ((int) $lines->line_count) . ' open lines'));

        // Low stock, by product.
        $available = $this->productAvailableSql($request);
        $products  = DB::table('pallet_products')->where('company_uuid', $company)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'archived'))
            ->selectRaw("SUM(CASE WHEN {$available} <= 0 THEN 1 ELSE 0 END) as out_count, SUM(CASE WHEN {$available} > 0 AND reorder_point IS NOT NULL AND {$available} <= reorder_point THEN 1 ELSE 0 END) as below_count")
            ->first();
        $out   = (int) $products->out_count;
        $below = (int) $products->below_count;

        $stock = $this->stockValueMetric($totals);

        return response()->json([
            'period'      => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString(), 'days' => $period['days'], 'compare' => $period['compare']],
            'on_hand'     => ['value' => $end, 'unit' => 'units', 'delta' => $end - $trend['before'], 'compare' => $period['compare'], 'series' => $trend['series'], 'hint' => 'Sum of quantity across all stock rows in scope'],
            'available'   => ['value' => (int) $totals->available, 'unit' => 'units', 'delta' => end($availableSeries) - max(0, $trend['before'] - $reserved), 'compare' => $period['compare'], 'series' => $availableSeries, 'hint' => 'On hand minus reserved'],
            'reserved'    => ['value' => $reserved, 'unit' => 'units', 'chip' => $holdCount . ' active', 'footnote' => $holdRef ?? ($holdCount ? "{$holdCount} holds" : 'nothing held'), 'hint' => 'Held by active reservations'],
            'incoming'    => ['value' => (int) $lines->outstanding, 'unit' => 'units', 'chip' => $orderCount . ' open PO' . ($orderCount === 1 ? '' : 's'), 'footnote' => $incomingNote, 'hint' => 'Outstanding quantity on open purchase orders'],
            'low_stock'   => ['value' => $out + $below, 'unit' => 'products', 'chip' => "{$out} out", 'chip_tone' => $out ? 'down' : 'flat', 'footnote' => "{$below} below reorder point", 'tone' => ($out + $below) > 0 ? 'warn' : null, 'hint' => 'Products at or below their reorder point, or out of stock'],
            'stock_value' => ['value' => $stock['value'], 'format' => 'currency', 'currency' => PalletSettings::currency(), 'chip' => $stock['value'] === null ? 'no unit costs' : null, 'footnote' => $stock['value'] === null ? null : $stock['footnote'], 'action' => $stock['value'] === null ? 'Add costs' : null, 'hint' => 'Sum of on hand × unit cost'],
        ]);
    }

    /** Available per product within the warehouse scope, as a correlated subquery on pallet_products. */
    protected function productAvailableSql(Request $request): string
    {
        $warehouse = $request->input('warehouse');
        $scope     = $warehouse ? ' and i.warehouse_uuid = ' . DB::getPdo()->quote($warehouse) : '';

        return "(select coalesce(sum(i.available_quantity), 0) from pallet_inventories i where i.product_uuid = pallet_products.uuid and i.deleted_at is null{$scope})";
    }

    /**
     * GET pallet/int/v1/metrics/movements?warehouse=&days=14.
     *
     * Units in and out of stock per day, from on-hand ledger types only. A transfer counts
     * as out of the source and into the destination, so across all warehouses it shows on
     * both sides of the same day.
     */
    public function movements(Request $request)
    {
        $days  = max(7, min(90, (int) $request->input('days', 14)));
        $since = now()->startOfDay()->subDays($days - 1);
        $rows  = $this->scopeWarehouse(DB::table('pallet_stock_transactions'), $request, 'destination_uuid')
            ->where('company_uuid', session('company'))
            ->whereNull('deleted_at')
            ->whereIn('transaction_type', self::ON_HAND_TYPES)
            ->where(DB::raw('COALESCE(transaction_created_at, created_at)'), '>=', $since)
            ->selectRaw('DATE(COALESCE(transaction_created_at, created_at)) as date, SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) as units_in, SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) as units_out')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $daily = [];
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $date    = now()->subDays($offset)->toDateString();
            $daily[] = ['date' => $date, 'in' => (int) ($rows[$date]->units_in ?? 0), 'out' => (int) ($rows[$date]->units_out ?? 0)];
        }

        return response()->json(['days' => $days, 'daily' => $daily, 'total_in' => array_sum(array_column($daily, 'in')), 'total_out' => array_sum(array_column($daily, 'out'))]);
    }

    /**
     * GET pallet/int/v1/metrics/on-hand-trend?warehouse=&days=30.
     */
    public function onHandTrend(Request $request)
    {
        $days    = max(7, min(90, (int) $request->input('days', 30)));
        $current = (int) $this->scopeWarehouse(Inventory::where('company_uuid', session('company')), $request, 'warehouse_uuid')->sum('quantity');

        return response()->json(['days' => $days, 'series' => $this->onHandSeries($request, $days, $current)]);
    }

    /**
     * GET pallet/int/v1/metrics/work-queues?warehouse=.
     *
     * Open work by queue: how many items, whether any is late or unassigned (the warning
     * tone), progress through the open items, and the next one to do. Progress is units
     * done over units in the open items, so a half-picked list shows as half done.
     */
    public function workQueues(Request $request)
    {
        $company = session('company');
        // Receiving: purchase orders not yet fully received.
        $poStatuses = Warehouses::INCOMING_PURCHASE;
        $pos        = $this->scopeWarehouse(PurchaseOrder::where('company_uuid', $company)->whereIn('status', $poStatuses), $request, 'warehouse_uuid');
        $poCount    = (clone $pos)->count();
        $poLate     = (clone $pos)->whereNotNull('expected_delivery_at')->where('expected_delivery_at', '<', now())->count();
        $poQty      = DB::table('pallet_purchase_order_items')->whereNull('deleted_at')->whereIn('purchase_order_uuid', (clone $pos)->select('uuid'))->selectRaw('COALESCE(SUM(quantity),0) as ordered, COALESCE(SUM(quantity_received),0) as received')->first();
        $poNext     = (clone $pos)->orderByRaw('expected_delivery_at IS NULL')->orderBy('expected_delivery_at')->orderBy('created_at')->first();

        // Picking: pick lists not completed.
        $plStatuses   = ['pending', 'assigned', 'in_progress'];
        $pls          = $this->scopeWarehouse(PickList::where('company_uuid', $company)->whereIn('status', $plStatuses), $request, 'warehouse_uuid');
        $plCount      = (clone $pls)->count();
        $plUnassigned = (clone $pls)->whereNull('assigned_to_uuid')->count();
        $plQty        = DB::table('pallet_pick_list_items')->whereNull('deleted_at')->whereIn('pick_list_uuid', (clone $pls)->select('uuid'))->selectRaw('COALESCE(SUM(quantity_requested),0) as total, COALESCE(SUM(quantity_picked),0) as done')->first();
        $plNext       = (clone $pls)->orderBy('created_at')->first();

        // Counting: cycle counts not yet approved.
        $ccStatuses = ['scheduled', 'pending', 'in_progress', 'counting', 'completed'];
        $ccs        = $this->scopeWarehouse(CycleCount::where('company_uuid', $company)->whereIn('status', $ccStatuses), $request, 'warehouse_uuid');
        $ccCount    = (clone $ccs)->count();
        $ccQty      = DB::table('pallet_cycle_count_items')->whereNull('deleted_at')->whereIn('cycle_count_uuid', (clone $ccs)->select('uuid'))->selectRaw('COUNT(*) as total, SUM(CASE WHEN counted_quantity IS NOT NULL THEN 1 ELSE 0 END) as done')->first();
        $ccNext     = (clone $ccs)->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at')->first();

        // Transfers: not yet received at the destination.
        $warehouse  = $request->input('warehouse');
        $trs        = StockTransfer::where('company_uuid', $company)->whereIn('status', ['pending', 'approved', 'shipped', 'in_transit'])
            ->when($warehouse, fn ($query) => $query->where(fn ($q) => $q->where('from_warehouse_uuid', $warehouse)->orWhere('to_warehouse_uuid', $warehouse)));
        $trCount    = (clone $trs)->count();
        $trQty      = DB::table('pallet_stock_transfer_items')->whereNull('deleted_at')->whereIn('stock_transfer_uuid', (clone $trs)->select('uuid'))->selectRaw('COALESCE(SUM(quantity),0) as total, COALESCE(SUM(quantity_received),0) as done')->first();
        $trNext     = (clone $trs)->orderBy('created_at')->first();

        // Reservations: active holds.
        $rss        = $this->scopeWarehouse(InventoryReservation::where('company_uuid', $company)->active(), $request, 'warehouse_uuid');
        $rsCount    = (clone $rss)->count();
        $rsUnits    = (int) (clone $rss)->sum('quantity');
        $rsNoExpiry = (clone $rss)->whereNull('expires_at')->count();
        $rsNext     = (clone $rss)->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->first();

        $ratio = fn ($done, $total) => $total > 0 ? round(min(1, $done / $total), 3) : null;
        $due   = function ($date) {
            if (!$date) {
                return 'no expected date';
            }
            // expected_delivery_at is not cast on the model, so it can arrive as a string.
            $days = (int) now()->startOfDay()->diffInDays(Carbon::parse($date)->startOfDay(), false);

            return $days < 0 ? abs($days) . ' d late' : ($days === 0 ? 'due today' : "due in {$days} d");
        };

        return response()->json([
            'receiving' => [
                'count'    => $poCount,
                'warn'     => $poLate > 0,
                'progress' => $ratio((int) $poQty->received, (int) $poQty->ordered),
                'meta'     => $poLate ? "{$poLate} late" : ((int) $poQty->ordered ? ((int) $poQty->received) . ' of ' . ((int) $poQty->ordered) . ' units' : null),
                'next'     => $poNext ? ['label' => trim(($poNext->order_number ?? $poNext->public_id) . ' · ' . $due($poNext->expected_delivery_at)), 'id' => $poNext->public_id] : null,
            ],
            'picking' => [
                'count'    => $plCount,
                'warn'     => $plUnassigned > 0,
                'progress' => $ratio((int) $plQty->done, (int) $plQty->total),
                'meta'     => $plUnassigned ? "{$plUnassigned} unassigned" : ((int) $plQty->total ? ((int) $plQty->done) . ' of ' . ((int) $plQty->total) . ' units' : null),
                'next'     => $plNext ? ['label' => trim(($plNext->pick_list_number ?? $plNext->public_id) . ($plNext->assigned_to_uuid ? '' : ' · unassigned')), 'id' => $plNext->public_id] : null,
            ],
            'counting' => [
                'count'    => $ccCount,
                'warn'     => false,
                'progress' => $ratio((int) $ccQty->done, (int) $ccQty->total),
                'meta'     => (int) $ccQty->total ? ((int) $ccQty->done) . ' of ' . ((int) $ccQty->total) . ' lines' : null,
                'next'     => $ccNext ? ['label' => trim(($ccNext->count_number ?? $ccNext->public_id) . ' · ' . str_replace('_', ' ', (string) $ccNext->status)), 'id' => $ccNext->public_id] : null,
            ],
            'transfers' => [
                'count'    => $trCount,
                'warn'     => false,
                'progress' => $ratio((int) $trQty->done, (int) $trQty->total),
                'meta'     => (int) $trQty->total ? ((int) $trQty->done) . ' of ' . ((int) $trQty->total) . ' units' : null,
                'next'     => $trNext ? ['label' => trim(($trNext->transfer_number ?? $trNext->public_id) . ' · ' . str_replace('_', ' ', (string) $trNext->status)), 'id' => $trNext->public_id] : null,
            ],
            'reservations' => [
                'count'    => $rsCount,
                'warn'     => false,
                'progress' => null,
                'meta'     => $rsCount ? "{$rsUnits} units held" . ($rsNoExpiry ? " · {$rsNoExpiry} without expiry" : '') : null,
                'next'     => $rsNext ? ['label' => $rsNext->expires_at ? 'next expires ' . $rsNext->expires_at->diffForHumans() : 'no expiry set', 'id' => $rsNext->public_id] : null,
            ],
        ]);
    }

    /**
     * GET pallet/metrics/inventory-health.
     */
    public function inventoryHealth(Request $request)
    {
        $companyUuid = session('company');
        $base        = Inventory::where('company_uuid', $companyUuid);

        return response()->json([
            'total'         => (clone $base)->count(),
            'in_stock'      => (clone $base)->where('available_quantity', '>', 0)->where(function ($query) {
                $query->whereNull('min_quantity')->orWhereColumn('available_quantity', '>', 'min_quantity');
            })->count(),
            'low_stock'     => $this->lowStockQuery($companyUuid)->count(),
            'out_of_stock'  => (clone $base)->where('available_quantity', '<=', 0)->count(),
            'expired'       => (clone $base)->expired()->count(),
            'expiring_soon' => (clone $base)->expiringSoon(30)->count(),
        ]);
    }

    /**
     * GET pallet/metrics/warehouse-utilization.
     */
    public function warehouseUtilization(Request $request)
    {
        $companyUuid = session('company');
        $limit       = (int) $request->input('limit', 8);

        $warehouses = Warehouse::where('pallet_warehouses.company_uuid', $companyUuid)
            ->leftJoin('pallet_inventories', 'pallet_inventories.warehouse_uuid', '=', 'pallet_warehouses.uuid')
            ->selectRaw('
                pallet_warehouses.uuid,
                pallet_warehouses.name,
                COUNT(DISTINCT pallet_inventories.product_uuid) as sku_count,
                COALESCE(SUM(pallet_inventories.quantity), 0) as units,
                COALESCE(SUM(pallet_inventories.available_quantity), 0) as available_units,
                COALESCE(SUM(pallet_inventories.reserved_quantity), 0) as reserved_units,
                COALESCE(SUM(pallet_inventories.quantity * COALESCE(pallet_inventories.unit_cost, 0)), 0) as stock_value
            ')
            ->groupBy('pallet_warehouses.uuid', 'pallet_warehouses.name')
            ->orderByDesc('units')
            ->limit($limit)
            ->get()
            ->map(function ($warehouse) {
                return [
                    'uuid'            => $warehouse->uuid,
                    'name'            => $warehouse->name,
                    'sku_count'       => (int) $warehouse->sku_count,
                    'units'           => (int) $warehouse->units,
                    'available_units' => (int) $warehouse->available_units,
                    'reserved_units'  => (int) $warehouse->reserved_units,
                    'stock_value'     => round((float) $warehouse->stock_value, 2),
                ];
            });

        return response()->json(['warehouses' => $warehouses]);
    }

    /**
     * GET pallet/metrics/stock-movement.
     */
    public function stockMovement(Request $request)
    {
        $companyUuid = session('company');
        $days        = (int) $request->input('days', 14);

        $rows = DB::table('pallet_stock_transactions')
            ->where('company_uuid', $companyUuid)
            ->where('created_at', '>=', now()->subDays($days))
            ->selectRaw("DATE(COALESCE(transaction_created_at, created_at)) as date, COALESCE(transaction_type, 'movement') as type, SUM(ABS(quantity)) as quantity")
            ->groupBy('date', 'type')
            ->orderBy('date')
            ->get();

        $totals = $rows
            ->groupBy('type')
            ->map(function ($items, $type) {
                return [
                    'type'     => $type,
                    'label'    => str_replace('_', ' ', $type),
                    'quantity' => (int) $items->sum('quantity'),
                ];
            })
            ->sortByDesc('quantity')
            ->values();

        $dates = collect(range($days - 1, 0))
            ->map(fn ($offset) => now()->subDays($offset)->toDateString())
            ->push(now()->toDateString())
            ->unique()
            ->values();

        $daily = $dates->map(function ($date) use ($rows) {
            $quantity = (int) $rows->where('date', $date)->sum('quantity');

            return [
                'date'     => $date,
                'quantity' => $quantity,
            ];
        });

        return response()->json([
            'series'         => $rows,
            'totals'         => $totals,
            'daily'          => $daily,
            'total_quantity' => (int) $totals->sum('quantity'),
        ]);
    }

    /**
     * GET pallet/metrics/fulfillment-workload.
     */
    public function fulfillmentWorkload(Request $request)
    {
        $companyUuid = session('company');

        return response()->json([
            'reservations' => InventoryReservation::where('company_uuid', $companyUuid)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
            'waves'        => Wave::where('company_uuid', $companyUuid)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
            'pick_lists'   => PickList::where('company_uuid', $companyUuid)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
            'cycle_counts' => CycleCount::where('company_uuid', $companyUuid)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
            'transfers'    => StockTransfer::where('company_uuid', $companyUuid)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
        ]);
    }

    /**
     * GET pallet/metrics/reorder-risk.
     */
    public function reorderRisk(Request $request)
    {
        $companyUuid = session('company');
        $limit       = (int) $request->input('limit', 10);

        $availableStockSubquery = Inventory::query()
            ->selectRaw('COALESCE(SUM(available_quantity), 0)')
            ->whereColumn('product_uuid', 'pallet_products.uuid')
            ->where('company_uuid', $companyUuid);

        $reservedStockSubquery = Inventory::query()
            ->selectRaw('COALESCE(SUM(reserved_quantity), 0)')
            ->whereColumn('product_uuid', 'pallet_products.uuid')
            ->where('company_uuid', $companyUuid);

        $products = Product::where('company_uuid', $companyUuid)
            ->whereNotNull('reorder_point')
            ->where('reorder_point', '>', 0)
            ->with('supplier:uuid,name')
            ->select('pallet_products.*')
            ->selectSub($availableStockSubquery, 'dashboard_available_stock')
            ->selectSub($reservedStockSubquery, 'dashboard_reserved_stock')
            // filtered with WHERE, not HAVING: this query has no GROUP BY, and
            // only MySQL tolerates a HAVING clause in that position
            ->whereRaw(
                '(' . $availableStockSubquery->toSql() . ') <= pallet_products.reorder_point',
                $availableStockSubquery->getBindings()
            )
            ->orderBy('dashboard_available_stock')
            ->limit($limit)
            ->get()
            ->map(function ($product) {
                return [
                    'uuid'             => $product->uuid,
                    'public_id'        => $product->public_id,
                    'name'             => $product->name,
                    'sku'              => $product->sku,
                    'available_stock'  => (int) $product->dashboard_available_stock,
                    'reserved_stock'   => (int) $product->dashboard_reserved_stock,
                    'reorder_point'    => (int) $product->reorder_point,
                    'reorder_quantity' => (int) $product->reorder_quantity,
                    'supplier_name'    => $product->supplier->name ?? null,
                    'shortage'         => max(0, (int) $product->reorder_point - (int) $product->dashboard_available_stock),
                ];
            });

        return response()->json(['products' => $products]);
    }

    /**
     * GET pallet/metrics/inventory-summary.
     *
     * Returns top-level KPIs: total SKUs, total units, total stock value,
     * warehouse count, and low-stock count.
     */
    public function inventorySummary(Request $request)
    {
        $companyUuid = session('company');

        $totalSkus = Inventory::where('company_uuid', $companyUuid)
            ->selectRaw('COUNT(DISTINCT COALESCE(variant_uuid, product_uuid)) as aggregate_count')
            ->value('aggregate_count');

        $totals = Inventory::where('company_uuid', $companyUuid)
            ->selectRaw('SUM(quantity) as total_units, SUM(quantity * COALESCE(unit_cost, 0)) as total_value')
            ->first();

        $warehouseCount = Warehouse::where('company_uuid', $companyUuid)->count();

        $lowStockCount = $this->lowStockQuery($companyUuid)->count();

        return response()->json([
            'total_skus'      => $totalSkus,
            'total_units'     => (int) ($totals->total_units ?? 0),
            'total_value'     => round((float) ($totals->total_value ?? 0), 2),
            'warehouse_count' => $warehouseCount,
            'low_stock_count' => $lowStockCount,
        ]);
    }

    /**
     * GET pallet/metrics/low-stock.
     *
     * Returns products at or below their minimum stock level.
     */
    public function lowStock(Request $request)
    {
        $companyUuid = session('company');
        $limit       = (int) $request->input('limit', 10);

        $items = $this->lowStockQuery($companyUuid)
            ->with(['product:uuid,name,sku', 'variant:uuid,name,sku'])
            ->orderBy('quantity', 'asc')
            ->limit($limit)
            ->get()
            ->map(function ($inv) {
                return [
                    'uuid'      => $inv->uuid,
                    'name'      => $inv->variant->display_name ?? $inv->product->name ?? null,
                    'sku'       => $inv->variant->sku ?? $inv->product->sku ?? null,
                    'quantity'  => $inv->available_quantity,
                    'min_stock' => $inv->min_quantity,
                ];
            });

        return response()->json(['items' => $items]);
    }

    /**
     * GET pallet/metrics/po-status.
     *
     * Returns purchase order counts by status and the 5 most recent orders.
     */
    public function poStatus(Request $request)
    {
        $companyUuid = session('company');

        $counts = PurchaseOrder::where('company_uuid', $companyUuid)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $recent = PurchaseOrder::where('company_uuid', $companyUuid)
            ->with('supplier:uuid,name')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function ($po) {
                return [
                    'uuid'          => $po->uuid,
                    'public_id'     => $po->public_id,
                    'status'        => $po->status,
                    'supplier_name' => $po->supplier->name ?? null,
                ];
            });

        return response()->json([
            // everything nothing has arrived for yet, from a draft to one the supplier confirmed
            'pending'            => (int) collect($counts)->only(['pending', 'draft', 'awaiting_approval', 'approved', 'ordered', 'sent', 'confirmed'])->sum(),
            'partially_received' => (int) (($counts['partially_received'] ?? 0) + ($counts['partial'] ?? 0)),
            'received'           => (int) ($counts['received'] ?? 0),
            'cancelled'          => (int) ($counts['cancelled'] ?? 0),
            'recent'             => $recent,
        ]);
    }

    /**
     * GET pallet/metrics/so-status.
     *
     * Returns sales order counts by status and the 5 most recent orders.
     */
    public function soStatus(Request $request)
    {
        $companyUuid = session('company');

        $counts = SalesOrder::where('company_uuid', $companyUuid)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $recent = SalesOrder::where('company_uuid', $companyUuid)
            ->with('customer:uuid,name')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function ($so) {
                return [
                    'uuid'          => $so->uuid,
                    'public_id'     => $so->public_id,
                    'status'        => $so->status,
                    'customer_name' => $so->customer?->name ?? $so->customer_reference_code,
                ];
            });

        return response()->json([
            'pending'              => (int) ($counts['pending'] ?? 0),
            'partially_fulfilled'  => (int) (($counts['partially_fulfilled'] ?? 0) + ($counts['partial'] ?? 0)),
            'fulfilled'            => (int) ($counts['fulfilled'] ?? 0),
            'cancelled'            => (int) ($counts['cancelled'] ?? 0),
            'recent'               => $recent,
        ]);
    }

    /**
     * GET pallet/metrics/stock-value.
     *
     * Returns total stock value broken down by warehouse.
     */
    public function stockValue(Request $request)
    {
        $companyUuid = session('company');

        $warehouses = Inventory::where('pallet_inventories.company_uuid', $companyUuid)
            ->join('pallet_warehouses', 'pallet_inventories.warehouse_uuid', '=', 'pallet_warehouses.uuid')
            ->selectRaw('pallet_warehouses.name, SUM(pallet_inventories.quantity * COALESCE(pallet_inventories.unit_cost, 0)) as value')
            ->groupBy('pallet_warehouses.uuid', 'pallet_warehouses.name')
            ->orderByDesc('value')
            ->get()
            ->map(function ($row) {
                return [
                    'name'  => $row->name,
                    'value' => round((float) $row->value, 2),
                ];
            });

        $totalValue = $warehouses->sum('value');

        return response()->json([
            'warehouses'  => $warehouses,
            'total_value' => round($totalValue, 2),
        ]);
    }

    /**
     * GET pallet/int/v1/metrics/expiring-stock?warehouse=&days=90&limit=10.
     *
     * Lots with stock expiring within `days`, first-expiring first, and what an empty list
     * means: how many lots are tracked and which carry no expiry at all.
     */
    public function expiringStock(Request $request)
    {
        $company = session('company');
        $days    = max(1, min(365, (int) $request->input('days', 90)));
        $limit   = max(1, min(50, (int) $request->input('limit', 10)));
        $base    = $this->scopeWarehouse(Inventory::where('company_uuid', $company)->where('quantity', '>', 0), $request, 'warehouse_uuid');

        $items = (clone $base)
            ->whereNotNull('expiry_date_at')
            ->whereDate('expiry_date_at', '<=', now()->addDays($days))
            ->whereDate('expiry_date_at', '>=', now())
            ->with(['product:uuid,public_id,name,sku', 'warehouse:uuid,name'])
            ->orderBy('expiry_date_at', 'asc')
            ->limit($limit)
            ->get()
            ->map(fn ($inv) => [
                'uuid'         => $inv->uuid,
                'product_id'   => $inv->product->public_id ?? null,
                'product_name' => $inv->product->name ?? null,
                'sku'          => $inv->product->sku ?? null,
                'warehouse'    => $inv->warehouse->name ?? null,
                'lot_number'   => $inv->lot_number,
                'quantity'     => (int) $inv->quantity,
                'expiry_date'  => $inv->expiry_date_at,
                'days'         => (int) now()->startOfDay()->diffInDays($inv->expiry_date_at->copy()->startOfDay(), false),
            ]);

        // a lot is a lot number or a batch, whichever the row carries
        $lotRows = (clone $base)->where(fn ($q) => $q->whereNotNull('lot_number')->orWhereNotNull('batch_uuid'))->with('batch:uuid,batch_number')->get(['uuid', 'lot_number', 'batch_uuid', 'expiry_date_at']);
        $label   = fn ($row) => $row->lot_number ?: ($row->batch->batch_number ?? null);
        $lots    = $lotRows->map($label)->filter()->unique()->count();
        $undated = $lotRows->whereNull('expiry_date_at')->map($label)->filter()->unique()->values();

        return response()->json([
            'days'    => $days,
            'until'   => now()->addDays($days)->toDateString(),
            'items'   => $items,
            'lots'    => $lots,
            'undated' => ['count' => $undated->count(), 'first' => $undated->first()],
        ]);
    }

    /**
     * GET pallet/int/v1/metrics/top-products?warehouse=&from=&to=&limit=5.
     *
     * The products that left stock in the period, by units out: fulfilments, transfers out,
     * write-offs and negative adjustments.
     */
    public function topProducts(Request $request)
    {
        $period = $this->period($request);
        $limit  = max(1, min(20, (int) $request->input('limit', 5)));

        $rows = $this->scopeWarehouse(DB::table('pallet_stock_transactions as t'), $request, 't.destination_uuid')
            ->join('pallet_products as p', 't.product_uuid', '=', 'p.uuid')
            ->where('t.company_uuid', session('company'))
            ->whereNull('t.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('t.transaction_type', self::ON_HAND_TYPES)
            ->where('t.quantity', '<', 0)
            ->whereBetween(DB::raw('COALESCE(t.transaction_created_at, t.created_at)'), [$period['from'], $period['to']])
            ->selectRaw('p.public_id, p.name, p.sku, SUM(-t.quantity) as units_out')
            ->groupBy('p.public_id', 'p.name', 'p.sku')
            ->orderByDesc('units_out')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => ['id' => $row->public_id, 'name' => $row->name, 'sku' => $row->sku, 'units_out' => (int) $row->units_out]);
        // photo_url is an accessor on the model (it resolves the file's url), so it is read there
        $photos = Product::whereIn('public_id', $rows->pluck('id'))->get()->mapWithKeys(fn ($product) => [$product->public_id => $product->photo_url]);
        $rows   = $rows->map(fn ($row) => [...$row, 'photo_url' => $photos[$row['id']] ?? null]);

        return response()->json(['period' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()], 'products' => $rows]);
    }

    /**
     * GET pallet/int/v1/metrics/utilisation?warehouse=.
     *
     * Capacity used, from the capacities set on zones and locations: each warehouse as a
     * percentage of its zones' capacity, then its zones and locations as units against
     * capacity. Only stock put away into a zone or location fills capacity, so a warehouse
     * whose stock is all unbinned reads 0%; one with no capacity set reads as a dash.
     */
    public function utilisation(Request $request)
    {
        $company   = session('company');
        $warehouse = $request->input('warehouse');
        $limit     = max(1, min(20, (int) $request->input('limit', 6)));

        $warehouses = Warehouse::where('company_uuid', $company)->when($warehouse, fn ($q) => $q->where('uuid', $warehouse))->orderBy('name')->get(['uuid', 'name']);
        $zones      = DB::table('pallet_warehouse_zones')->where('company_uuid', $company)->whereNull('deleted_at')->whereIn('warehouse_uuid', $warehouses->pluck('uuid'))->get(['uuid', 'warehouse_uuid', 'name', 'code', 'capacity']);
        $locations  = DB::table('pallet_bin_locations')->where('company_uuid', $company)->whereNull('deleted_at')->whereIn('warehouse_uuid', $warehouses->pluck('uuid'))->whereNotNull('capacity')->where('capacity', '>', 0)->get(['uuid', 'warehouse_uuid', 'zone_uuid', 'bin_number', 'capacity']);

        $stock      = Inventory::where('company_uuid', $company)->whereIn('warehouse_uuid', $warehouses->pluck('uuid'))->get(['warehouse_uuid', 'zone_uuid', 'bin_location_uuid', 'quantity']);
        $locZone    = $locations->pluck('zone_uuid', 'uuid');
        $byZone     = [];
        $byLocation = [];
        foreach ($stock as $row) {
            $quantity = (int) $row->quantity;
            if ($row->bin_location_uuid) {
                $byLocation[$row->bin_location_uuid] = ($byLocation[$row->bin_location_uuid] ?? 0) + $quantity;
            }
            $zone = $row->zone_uuid ?? ($locZone[$row->bin_location_uuid] ?? null);
            if ($zone) {
                $byZone[$zone] = ($byZone[$zone] ?? 0) + $quantity;
            }
        }

        // warehouses with capacity set come first, so the meters that mean something lead
        $warehouses = $warehouses->sortBy(fn ($wh) => [$zones->where('warehouse_uuid', $wh->uuid)->sum('capacity') > 0 ? 0 : 1, $wh->name])->values();

        $rows = [];
        foreach ($warehouses as $wh) {
            $whZones  = $zones->where('warehouse_uuid', $wh->uuid);
            $capacity = (int) $whZones->sum('capacity');
            $used     = (int) $whZones->sum(fn ($zone) => $byZone[$zone->uuid] ?? 0);
            $rows[]   = ['kind' => 'warehouse', 'label' => $wh->name, 'used' => $used, 'capacity' => $capacity ?: null, 'percent' => $capacity ? round($used / $capacity * 100) : null];
            foreach ($whZones->where('capacity', '>', 0) as $zone) {
                $rows[] = ['kind' => 'zone', 'label' => trim(($zone->code ? $zone->code . ' · ' : '') . $zone->name), 'used' => (int) ($byZone[$zone->uuid] ?? 0), 'capacity' => (int) $zone->capacity, 'percent' => round(($byZone[$zone->uuid] ?? 0) / $zone->capacity * 100)];
            }
            foreach ($locations->where('warehouse_uuid', $wh->uuid) as $location) {
                $rows[] = ['kind' => 'location', 'label' => $location->bin_number, 'used' => (int) ($byLocation[$location->uuid] ?? 0), 'capacity' => (int) $location->capacity, 'percent' => round(($byLocation[$location->uuid] ?? 0) / $location->capacity * 100)];
            }
        }

        return response()->json(['rows' => array_slice($rows, 0, $limit), 'total' => count($rows)]);
    }

    /**
     * GET pallet/int/v1/metrics/activity?warehouse=&page=1&limit=8.
     *
     * The latest audit events as rows a person can act on: when, a sentence, the record's
     * own number, who, which warehouse, the quantity it moved, the record's status now and
     * the one thing to do next. Events on records that have since been deleted are left
     * out here; the audit trail keeps them.
     */
    public function activity(Request $request)
    {
        $company   = session('company');
        $warehouse = $request->input('warehouse');
        $limit     = max(1, min(50, (int) $request->input('limit', 8)));
        $page      = max(1, (int) $request->input('page', 1));

        $audits = DB::table('pallet_audits')->where('company_uuid', $company)->whereNull('deleted_at')->orderByDesc('created_at')->limit(300)->get();

        // Load each subject once, by type, without the soft-deleted ones.
        $subjects = [];
        foreach ($audits->groupBy('auditable_type') as $type => $group) {
            if (!class_exists($type)) {
                continue;
            }
            $subjects[$type] = $type::whereIn('uuid', $group->pluck('auditable_uuid')->unique())->get()->keyBy('uuid');
        }
        $users      = DB::table('users')->whereIn('uuid', $audits->pluck('performed_by_uuid')->filter()->unique())->pluck('name', 'uuid');
        $warehouses = Warehouse::where('company_uuid', $company)->pluck('name', 'uuid');

        $rows = [];
        foreach ($audits as $audit) {
            $subject = $subjects[$audit->auditable_type][$audit->auditable_uuid] ?? null;
            if (!$subject) {
                continue;
            }
            $meta  = json_decode($audit->meta ?? 'null', true) ?: [];
            $whId  = $subject->warehouse_uuid ?? $subject->from_warehouse_uuid ?? ($meta['warehouse_uuid'] ?? $meta['from_warehouse_uuid'] ?? null);
            if ($warehouse && $whId !== $warehouse && ($subject->to_warehouse_uuid ?? null) !== $warehouse) {
                continue;
            }
            $rows[] = $this->activityRow($audit, $subject, $meta, $users[$audit->performed_by_uuid] ?? null, $warehouses[$whId] ?? null);
        }

        $total = count($rows);

        return response()->json([
            'rows' => array_slice($rows, ($page - 1) * $limit, $limit),
            'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'pages' => max(1, (int) ceil($total / $limit))],
        ]);
    }

    protected function activityRow(object $audit, $subject, array $meta, ?string $by, ?string $warehouse): array
    {
        $kind      = Str::snake(class_basename($audit->auditable_type));
        $reference = $subject->order_number ?? $subject->count_number ?? $subject->wave_number ?? $subject->transfer_number ?? $subject->pick_list_number ?? $subject->batch_number ?? $subject->public_id;
        if ($kind === 'stock_adjustment' && !empty($audit->reason) && preg_match('/\b(TR|CC|PO|SO)-[A-Z0-9]+\b/', $audit->reason, $match)) {
            $reference = $match[0];
        }

        $event = ucfirst(strtolower((string) $audit->action));
        if ($audit->reason) {
            $event .= ' · ' . lcfirst(Str::limit($audit->reason, 48));
        }

        $sum = fn (string $list, string $key) => array_sum(array_map(fn ($item) => (int) ($item[$key] ?? 0), $meta[$list] ?? []));
        $qty = null;
        if (!empty($meta['received_items'])) {
            $qty = '+' . $sum('received_items', 'quantity_received');
        } elseif (!empty($meta['fulfilled_items'])) {
            $qty = '−' . $sum('fulfilled_items', 'quantity_fulfilled');
        } elseif (isset($meta['quantity_delta'])) {
            $delta = (int) $meta['quantity_delta'];
            $qty   = ($delta > 0 ? '+' : ($delta < 0 ? '−' : '')) . abs($delta);
        } elseif (isset($meta['total_quantity']) && $kind === 'stock_transfer') {
            $qty = (string) (int) $meta['total_quantity'];
        } elseif ($kind === 'cycle_count' && isset($meta['discrepancies_count']) && $audit->type === 'approved') {
            $qty = ((int) $meta['discrepancies_count']) . ' variance';
        } elseif ($kind === 'purchase_order' && $audit->type === 'created') {
            $qty = ((int) $subject->items()->count()) . ' lines';
        }

        $status = $kind === 'stock_adjustment' ? 'posted' : ($subject->status ?? null);

        return [
            'id'        => $audit->public_id,
            'at'        => Carbon::parse($audit->created_at)->toIso8601String(),
            'event'     => $event,
            'kind'      => $kind,
            'subject'   => ['id' => $subject->public_id, 'reference' => $reference],
            'by'        => $by,
            'warehouse' => $warehouse,
            'qty'       => $qty,
            'status'    => $status,
            'next'      => $this->activityNext($kind, $subject, $status),
        ];
    }

    /** The one thing to do next about an event's record, as a label and the route that does it. */
    protected function activityNext(string $kind, $subject, ?string $status): ?array
    {
        $routes = [
            'purchase_order'   => 'orders.purchase-orders.details',
            'sales_order'      => 'orders.sales-orders.details',
            'cycle_count'      => 'operations.cycle-counts.details',
            'wave'             => 'operations.waves.details',
            'stock_transfer'   => 'operations.transfers.details',
            'pick_list'        => 'operations.pick-lists.details',
            'stock_adjustment' => 'inventory.adjustments',
            'inventory'        => 'inventory.index',
        ];
        $route = $routes[$kind] ?? null;
        if (!$route) {
            return null;
        }
        $id = in_array($kind, ['stock_adjustment', 'inventory']) ? null : $subject->public_id;

        if ($kind === 'purchase_order') {
            $lines = $subject->items()->count();
            if (!$lines && in_array($status, ['pending', 'draft'])) {
                return ['label' => 'Add lines', 'type' => 'primary', 'route' => 'orders.purchase-orders.index.edit', 'id' => $subject->public_id];
            }

            return ['label' => in_array($status, ['received', 'closed', 'closed_short']) ? 'View receipt' : 'Receive', 'type' => in_array($status, ['received', 'closed', 'closed_short']) ? null : 'primary', 'route' => $route, 'id' => $id];
        }
        if ($kind === 'wave' && $status === 'released') {
            $unassigned = DB::table('pallet_pick_lists')->where('wave_uuid', $subject->uuid)->whereNull('deleted_at')->whereNull('assigned_to_uuid')->count();
            if ($unassigned) {
                return ['label' => 'Assign picker', 'route' => $route, 'id' => $id];
            }
        }
        $labels = ['sales_order' => 'View order', 'cycle_count' => 'View count', 'wave' => 'View wave', 'stock_transfer' => 'View transfer', 'pick_list' => 'View pick list', 'stock_adjustment' => 'View movement', 'inventory' => 'View stock'];

        return ['label' => $labels[$kind] ?? 'View', 'route' => $route, 'id' => $id];
    }
}
