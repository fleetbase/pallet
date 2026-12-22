<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\ProductWarehouseSetting;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductChanges;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\StockAdjustments;
use Fleetbase\Pallet\Support\StockMoves;
use Fleetbase\Pallet\Support\StockOnHand;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The Stock window: what is on hand by product, location or lot, now or on a past date. */
class StockController extends Controller
{
    /** GET stock?by=product|location|lot&view=&days=&query=&warehouse=&as_of=&zeros=&empty=&sort=&page=&limit= */
    public function index(Request $request)
    {
        $page  = max(1, (int) $request->input('page', 1));
        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $by    = $request->input('by', 'product');
        $args  = $request->only(['view', 'days', 'query', 'warehouse', 'product', 'location', 'zeros']);

        if ($by === 'lot') {
            [$rows, $total, $counts] = StockOnHand::lots($args, $page, $limit);

            return response()->json(['data' => $rows, 'meta' => $this->meta($page, $limit, $total) + ['counts' => $counts]]);
        }
        if (($args['view'] ?? null) === 'low') {
            $rows = collect(StockOnHand::low($args['warehouse'] ?? null, $args['query'] ?? null));

            return response()->json(['data' => $rows->forPage($page, $limit)->values(), 'meta' => $this->meta($page, $limit, $rows->count())]);
        }

        $stock = new StockOnHand($this->at($request));
        $query = $stock->filter($stock->query(), $args);
        if ($by === 'location') {
            [$rows, $total] = $stock->byLocation($query, $request->boolean('empty') && empty($args['view']), $page, $limit, $args['warehouse'] ?? null, $args['query'] ?? null);
        } elseif (in_array($args['view'] ?? null, ['expiring', 'expired'])) {
            $total = (clone $query)->count();
            $rows  = $stock->rows($query->orderByRaw('coalesce(i.expiry_date_at, l.expiry_date_at)')->orderBy('p.name')->offset(($page - 1) * $limit)->limit($limit));
        } else {
            [$rows, $total] = $stock->byProduct($query, (string) $request->input('sort', 'name'), $page, $limit);
        }

        return response()->json(['data' => $rows, 'meta' => $this->meta($page, $limit, $total) + ['totals' => $stock->totals($stock->filter($stock->query(), $args))]]);
    }

    /** GET stock/counts */
    public function counts(Request $request)
    {
        $at = $this->at($request);

        return response()->json((new StockOnHand($at))->counts($request->only(['warehouse', 'query'])) + [
            'ledger'     => StockOnHand::gaps(),
            'last_count' => CycleCount::where('company_uuid', session('company'))->max('completed_at'),
            'unmatched'  => $at ? null : count(array_filter((new StockLedgerController())->compare(), fn ($row) => $row['off'] !== 0)),
        ]);
    }

    /** GET stock/export: the rows of the view that is open, as a CSV file */
    public function export(Request $request)
    {
        $args = $request->only(['view', 'days', 'query', 'warehouse', 'product', 'location', 'zeros']);
        if (($args['view'] ?? null) === 'low') {
            return ProductTimeline::csv(['Product', 'SKU', 'Warehouse', 'On hand', 'Reserved', 'Available', 'Reorder point', 'Max', 'Short', 'Incoming'], array_map(fn ($row) => [$row['product'], $row['sku'], $row['warehouse'], $row['on_hand'], $row['reserved'], $row['available'], $row['reorder_point'], $row['max'], $row['short'], $row['incoming']], StockOnHand::low($args['warehouse'] ?? null, $args['query'] ?? null)), 'low-stock.csv');
        }
        if ($request->input('by') === 'lot') {
            return ProductTimeline::csv(['Lot', 'Supplier lot', 'Product', 'SKU', 'Made', 'Expires', 'Received', 'On hand', 'Status'], StockOnHand::lots($args, 1, 100000)[0]->map(fn ($row) => [$row['lot'], $row['supplier_lot'], $row['product'], $row['sku'], $row['made'], $row['expires'], $row['received'], $row['on_hand'], $row['state']]), 'lots.csv');
        }
        $at    = $this->at($request);
        $stock = new StockOnHand($at);
        $rows  = $stock->rows($stock->filter($stock->query(), $args)->orderBy('p.name')->orderBy('w.name')->orderBy('b.bin_number'));
        $money = fn ($value) => $value === null ? null : round($value / 100, 2);

        return ProductTimeline::csv(['Product', 'SKU', 'Warehouse', 'Zone', 'Location', 'Lot', 'Expires', 'On hand', 'Reserved', 'Available', 'Unit cost', 'Value', 'Currency', 'Status', 'Stock row'], $rows->map(fn ($row) => [$row['product'], $row['sku'], $row['warehouse'], $row['zone'], $row['location'] ?? 'Unbinned', $row['lot'], $row['expires'], $row['on_hand'], $row['reserved'], $row['available'], $money($row['cost']), $money($row['value']), $row['currency'], $row['state'], $row['public_id']]), $at ? 'stock-' . $at->format('Y-m-d-Hi') . '.csv' : 'stock.csv');
    }

    /** GET stock/{id}: one stock row and everything that bears on it */
    public function show(string $id)
    {
        $row     = Inventory::withTrashed()->where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        $stock   = new StockOnHand();
        $line    = $stock->rows($stock->query()->where('i.uuid', $row->uuid))->first();
        $product = $row->product()->withTrashed()->first();
        if (!$line) {
            return response()->json(['stock' => ['uuid' => $row->uuid, 'public_id' => $row->public_id, 'name' => $product?->name ?? $row->public_id, 'is_gone' => true, 'gone_at' => ($row->deleted_at ?? $product?->deleted_at)?->toIso8601String(), 'product_id' => $product?->public_id, 'ledger' => $this->ledger($row)]]);
        }
        // a purchase line closed short no longer expects its last units
        $came   = fn (string $items) => 'coalesce(i.quantity_received, 0)' . ($items === 'pallet_purchase_order_items' ? ' + coalesce(i.closed_short, 0)' : '');
        $coming = fn (string $items, string $orders, string $key, array $statuses, string $to) => (int) DB::table("{$items} as i")->join("{$orders} as o", 'o.uuid', '=', "i.{$key}")->where('i.product_uuid', $row->product_uuid)->where("o.{$to}", $row->warehouse_uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', $statuses)->selectRaw("coalesce(sum(case when i.quantity > {$came($items)} then i.quantity - ({$came($items)}) else 0 end), 0) as units")->value('units');
        $stale  = ProductChanges::staleHolds($row->product_uuid)->pluck('uuid');
        $holds  = InventoryReservation::with('salesOrder')->where('inventory_uuid', $row->uuid)->where('status', 'active')->orderBy('reserved_at')->get();
        $set    = ProductWarehouseSetting::where('product_uuid', $row->product_uuid)->where('warehouse_uuid', $row->warehouse_uuid)->first();
        $count  = CycleCountItem::with('cycleCount')->where('inventory_uuid', $row->uuid)->whereNotNull('counted_at')->orderByDesc('counted_at')->first();
        $every  = (int) PalletSettings::get('counts.every_days');
        $best   = $row->bin_location_uuid || $row->quantity <= 0 ? null : StockMoves::suggest($row, (int) $row->quantity)['best'];
        $last   = $row->last_counted_at ?? $count?->counted_at;

        return response()->json(['stock' => $line + [
            'name'          => $line['product'],
            'in_transit'    => $coming('pallet_stock_transfer_items', 'pallet_stock_transfers', 'stock_transfer_uuid', Warehouses::IN_TRANSIT, 'to_warehouse_uuid'),
            'on_order'      => $coming('pallet_purchase_order_items', 'pallet_purchase_orders', 'purchase_order_uuid', Warehouses::INCOMING_PURCHASE, 'warehouse_uuid'),
            'product_row'   => ['uuid' => $product->uuid, 'public_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'currency' => $product->currency, 'is_lot_tracked' => (bool) $product->is_lot_tracked, 'is_perishable' => (bool) $product->is_perishable, 'has_variants' => (bool) $product->has_variants, 'variants' => $product->has_variants ? $product->variants()->get(['uuid', 'name', 'sku']) : []],
            'suggested'     => $best,
            'damaged'       => (int) $row->damaged,
            'min'           => $set?->min_quantity ?? ($row->min_quantity ?: null),
            'reorder_point' => $set?->reorder_point ?? ($row->reorder_point ?: null) ?? $product->reorder_point,
            'reorder_from'  => $set?->reorder_point !== null ? 'warehouse' : ($row->reorder_point ? 'row' : ($product->reorder_point !== null ? 'product' : null)),
            'max'           => $set?->max_quantity ?? $row->max_quantity ?? $product->max_quantity,
            'supplier'      => $row->supplier?->name,
            'serial'        => $row->serial_number,
            'holds'         => $holds->map(fn ($hold) => ['id' => $hold->public_id, 'uuid' => $hold->uuid, 'number' => $hold->number ?: $hold->public_id, 'quantity' => (int) $hold->quantity, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id, 'order_id' => $hold->salesOrder?->public_id, 'order_status' => $hold->salesOrder?->status, 'reserved_at' => $hold->reserved_at?->toIso8601String(), 'expires_at' => $hold->expires_at?->toIso8601String(), 'is_stale' => $stale->contains($hold->uuid), 'type' => $hold->type])->values(),
            'picking'       => (int) PickListItem::where('inventory_uuid', $row->uuid)->where('status', 'pending')->whereHas('pickList', fn ($list) => $list->whereIn('status', Warehouses::OPEN_PICKING))->selectRaw('coalesce(sum(quantity_requested - coalesce(quantity_picked, 0)), 0) as units')->value('units'),
            'open_counts'   => StockMoves::openCounts([$row->uuid]),
            'counted'       => $last ? ['at' => Carbon::parse($last)->toIso8601String(), 'count' => $count?->cycleCount?->count_number, 'count_id' => $count?->cycleCount?->public_id] : null,
            'count_every'   => $every ?: null,
            'overdue'       => $every && $last ? max(0, (int) Carbon::parse($last)->diffInDays(now(), true) - $every) : null,
            'ledger'        => $this->ledger($row),
            'ledger_total'  => DB::table('pallet_stock_transactions')->where('inventory_uuid', $row->uuid)->whereNull('deleted_at')->count(),
        ]]);
    }

    private function ledger(Inventory $row): array
    {
        return ProductTimeline::movements(DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.inventory_uuid', $row->uuid)->whereNull('t.deleted_at'), 8)->all();
    }

    /** PUT stock/reorder { rows: [{ product, warehouse }], reorder_point, max_quantity }: an empty value falls back to the product's own */
    public function reorder(Request $request)
    {
        $values = collect($request->only(['reorder_point', 'max_quantity']))->map(fn ($value) => $value === null || $value === '' ? null : (int) $value);
        if ($values->contains(fn ($value) => $value !== null && $value < 0)) {
            return response()->error('Enter zero or more.', 422);
        }
        if ($values->get('max_quantity') !== null && $values->get('reorder_point') !== null && $values['max_quantity'] <= $values['reorder_point']) {
            return response()->error('The maximum has to be more than the reorder point.', 422);
        }
        $saved = DB::transaction(function () use ($request, $values) {
            $saved = 0;
            foreach ((array) $request->input('rows', []) as $row) {
                $product   = DB::table('pallet_products')->where('company_uuid', session('company'))->where('uuid', $row['product'] ?? null)->whereNull('deleted_at')->value('uuid');
                $warehouse = Warehouses::find($row['warehouse'] ?? null);
                if (!$product) {
                    continue;
                }
                ProductWarehouseSetting::updateOrCreate(['product_uuid' => $product, 'warehouse_uuid' => $warehouse->uuid], ['company_uuid' => session('company')] + $values->all());
                $saved++;
            }

            return $saved;
        });

        return response()->json(['saved' => $saved]);
    }

    /**
     * POST stock/write-off { rows: [uuid], reason_code, disposal, reference, note, dry_run }
     * Takes everything free on each row off the books, each row as its own adjustment.
     */
    public function writeOff(Request $request)
    {
        $rows = Inventory::where('company_uuid', session('company'))->whereIn('uuid', (array) $request->input('rows', []))->where('quantity', '>', 0)->orderBy('expiry_date_at')->get();
        if ($rows->isEmpty()) {
            return response()->error('Those rows hold nothing to write off.', 422);
        }
        $input = fn (Inventory $row) => [
            'inventory_uuid' => $row->uuid, 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'warehouse_uuid' => $row->warehouse_uuid,
            'reason'         => $request->input('reason_code') ?: 'Expired', 'reason_code' => $request->input('reason_code') ?: 'Expired', 'note' => $request->input('note'), 'reference' => $request->input('reference'), 'disposal' => $request->input('disposal'),
        ];
        $free  = fn (Inventory $row) => max(0, (int) $row->quantity - (int) $row->reserved_quantity);
        try {
            if ($request->boolean('dry_run')) {
                return response()->json(['dry_run' => true, 'rows' => $rows->map(function ($row) use ($input, $free) {
                    $units = $free($row);
                    $look  = $units ? StockAdjustments::preview($input($row), 'expiry', $units, $row->product) : null;

                    return ['uuid' => $row->uuid, 'product' => $row->product->name, 'lot' => $row->lot_number ?: $row->batch?->batch_number, 'warehouse' => $row->warehouse?->name, 'location' => $row->binLocation?->bin_number, 'before' => (int) $row->quantity, 'quantity' => $units, 'after' => (int) $row->quantity - $units, 'reserved' => (int) $row->reserved_quantity, 'value' => $look && $look['value_known'] ? $look['value'] : null, 'currency' => $row->product->currency, 'approval' => $look['approval'] ?? ['required' => false, 'reason' => null]];
                })->values(), 'limits' => ['units' => PalletSettings::get('adjustments.approval_above'), 'value' => PalletSettings::get('adjustments.approval_above_value')]]);
            }
            $made = DB::transaction(fn () => $rows->filter($free)->map(fn ($row) => StockAdjustments::make($input($row), 'expiry', $free($row), $row->product))->values());
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
        if ($made->isEmpty()) {
            return response()->error('Every unit on those rows is reserved. Release the reservations first.', 422);
        }

        return response()->json(['posted' => $made->where('status', 'posted')->count(), 'waiting' => $made->where('status', 'pending')->count(), 'units' => abs((int) $made->sum('quantity')), 'adjustments' => $made->map(fn ($one) => ['uuid' => $one->uuid, 'number' => $one->number, 'status' => $one->status])]);
    }

    protected function at(Request $request): ?Carbon
    {
        $at = $request->input('as_of');
        if (!$at) {
            return null;
        }
        $at = Carbon::parse($at)->setTimezone(config('app.timezone'));

        return $at->isFuture() ? null : $at;
    }

    protected function meta(int $page, int $limit, int $total): array
    {
        return ['total' => $total, 'current_page' => $page, 'per_page' => $limit, 'last_page' => max(1, (int) ceil($total / $limit)), 'from' => $total ? ($page - 1) * $limit + 1 : 0, 'to' => min($total, $page * $limit)];
    }
}
