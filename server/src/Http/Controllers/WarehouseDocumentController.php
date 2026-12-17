<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Comment;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\DockAppointment;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Models\Wave;
use Fleetbase\Pallet\Notifications\WarehouseMention;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Locations;
use Fleetbase\Pallet\Support\WarehouseFields;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Warehouses;
use Fleetbase\Pallet\Support\WarehouseTimeline;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The warehouses list, the warehouse document and its form. What a warehouse is set up to
 * do (docks, people, rules, labels) is in `WarehouseSetupController`.
 */
class WarehouseDocumentController extends Controller
{
    /* ── The list ─────────────────────────────────────────────────────── */

    /** GET warehouses/table?view&query&type&status&country&sort&page&limit */
    public function table(Request $request)
    {
        $query = $this->listed($request);
        $sort  = (string) $request->input('sort', 'name');
        $by    = ltrim($sort, '-');
        $way   = str_starts_with($sort, '-') ? 'desc' : 'asc';
        if (in_array($by, ['name', 'code', 'type', 'status', 'capacity', 'created_at', 'updated_at', 'on_hand', 'unbinned', 'zones_count', 'locations_count', 'city'])) {
            $query->orderBy($by, $way);
        }
        $page = $query->orderBy('pallet_warehouses.id')->paginate(min(200, max(1, (int) $request->input('limit', 50))));

        return response()->json(['data' => collect($page->items())->map(fn ($warehouse) => $this->row($warehouse)), 'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()]]);
    }

    /** Warehouses the list's search, view and filters leave, with the numbers a row shows. */
    private function listed(Request $request)
    {
        $query = Warehouses::query()->with('manager:uuid,name')->leftJoin('places as p', 'p.uuid', '=', 'pallet_warehouses.place_uuid')->select('pallet_warehouses.*', 'p.city as city', 'p.country as country');
        $count = fn (string $table, string $as, string $more = '') => $query->selectRaw("(select count(*) from {$table} x where x.warehouse_uuid = pallet_warehouses.uuid and x.deleted_at is null {$more}) as {$as}");
        $count('pallet_warehouse_zones', 'zones_count');
        $count('pallet_bin_locations', 'locations_count', 'and x.retired_at is null');
        $count('pallet_warehouse_docks', 'docks_count');
        $units = fn (string $as, string $sum, string $more = '') => $query->selectRaw("(select coalesce(sum(i.{$sum}), 0) from pallet_inventories i where i.warehouse_uuid = pallet_warehouses.uuid and i.deleted_at is null {$more}) as {$as}");
        $units('on_hand', 'quantity');
        $units('available', 'available_quantity');
        $units('unbinned', 'quantity', 'and i.bin_location_uuid is null and i.quantity > 0');
        $query->selectRaw('(select coalesce(sum(b.capacity), 0) from pallet_bin_locations b where b.warehouse_uuid = pallet_warehouses.uuid and b.deleted_at is null and b.retired_at is null) as locations_capacity');

        if ($search = trim((string) $request->input('query'))) {
            $query->where(fn ($where) => collect(['pallet_warehouses.name', 'pallet_warehouses.code', 'pallet_warehouses.description', 'pallet_warehouses.public_id', 'p.city', 'p.street1'])->each(fn ($column) => $where->orWhere($column, 'like', '%' . addcslashes($search, '%_') . '%')));
        }
        $view = $request->input('view');
        if (in_array($view, Warehouses::STATUSES)) {
            $query->where('pallet_warehouses.status', $view);
        } elseif ($view === 'needs_setup') {
            $query->whereIn('pallet_warehouses.uuid', collect(Warehouses::checklist(Warehouses::query()->get()))->where('missing', '>', 0)->pluck('uuid'));
        }
        foreach (['type' => 'pallet_warehouses.type', 'status' => 'pallet_warehouses.status', 'country' => 'p.country'] as $key => $column) {
            $query->when($request->input($key), fn ($where, $value) => $where->whereIn($column, (array) $value));
        }

        return $query;
    }

    private function row(Warehouse $warehouse): array
    {
        $capacity = Warehouses::capacity($warehouse, (float) $warehouse->locations_capacity);

        return [
            'uuid'       => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'code' => $warehouse->code, 'type' => $warehouse->type, 'status' => $warehouse->status,
            'is_default' => (bool) $warehouse->is_default, 'city' => $warehouse->city, 'country' => $warehouse->country, 'phone' => $warehouse->phone, 'manager' => $warehouse->manager?->name,
            'has_place'  => (bool) $warehouse->place_uuid, 'point' => Warehouses::point($warehouse),
            'zones'      => (int) $warehouse->zones_count, 'locations' => (int) $warehouse->locations_count, 'docks' => (int) $warehouse->docks_count,
            'on_hand'    => (int) $warehouse->on_hand, 'available' => (int) $warehouse->available, 'unbinned' => (int) $warehouse->unbinned,
            'capacity'   => $capacity, 'utilization' => $capacity > 0 ? round($warehouse->on_hand / $capacity * 100, 1) : null,
            'created_at' => $warehouse->created_at, 'updated_at' => $warehouse->updated_at,
        ];
    }

    /** GET warehouses/counts: what the tabs, the notice and the checklist need. */
    public function counts()
    {
        $all      = Warehouses::query()->get();
        $uuids    = $all->pluck('uuid');
        $setup    = Warehouses::checklist($all);
        $stock    = DB::table('pallet_inventories')->whereIn('warehouse_uuid', $uuids)->whereNull('deleted_at')->selectRaw('coalesce(sum(quantity), 0) as on_hand, coalesce(sum(case when bin_location_uuid is null and quantity > 0 then quantity else 0 end), 0) as unbinned')->first();
        $default  = $all->firstWhere('is_default', true);
        $statuses = $all->countBy('status');

        return response()->json([
            'views'     => ['all' => $all->count(), 'needs_setup' => collect($setup)->where('missing', '>', 0)->count()] + collect(Warehouses::STATUSES)->mapWithKeys(fn ($status) => [$status => $statuses[$status] ?? 0])->all(),
            'totals'    => [
                'warehouses' => $all->count(), 'zones' => WarehouseZone::whereIn('warehouse_uuid', $uuids)->count(), 'locations' => BinLocation::whereIn('warehouse_uuid', $uuids)->whereNull('retired_at')->count(),
                'on_hand'    => (int) $stock->on_hand, 'unbinned' => (int) $stock->unbinned,
            ],
            'default'   => $default ? ['uuid' => $default->uuid, 'public_id' => $default->public_id, 'name' => $default->name] : null,
            'types'     => $all->pluck('type')->filter()->unique()->values(),
            'countries' => $all->map(fn ($warehouse) => $warehouse->place?->country)->filter()->unique()->values(),
            'setup'     => $setup,
        ]);
    }

    /** GET warehouses/map: where each one is, what is on its way between them and from suppliers. */
    public function map()
    {
        $all   = Warehouses::query()->get();
        $uuids = $all->pluck('uuid');
        $sum   = fn (string $more) => DB::table('pallet_inventories')->whereIn('warehouse_uuid', $uuids)->whereNull('deleted_at')->whereRaw($more)->groupBy('warehouse_uuid')->selectRaw('warehouse_uuid, sum(quantity) as units')->pluck('units', 'warehouse_uuid');
        $held  = $sum('1 = 1');
        $loose = $sum('bin_location_uuid is null and quantity > 0');
        $open  = fn ($query, array $statuses) => $query->whereIn('warehouse_uuid', $uuids)->whereIn('status', $statuses)->groupBy('warehouse_uuid')->selectRaw('warehouse_uuid, count(*) as total')->toBase()->pluck('total', 'warehouse_uuid');
        $in    = $open(PurchaseOrder::query(), Warehouses::OPEN_PURCHASE);
        $out   = $open(SalesOrder::query(), Warehouses::OPEN_SALES);
        $moves = StockTransfer::where('company_uuid', session('company'))->whereIn('status', Warehouses::IN_TRANSIT)->get(['uuid', 'public_id', 'transfer_number', 'from_warehouse_uuid', 'to_warehouse_uuid']);

        $suppliers = PurchaseOrder::with('supplier')->whereIn('warehouse_uuid', $uuids)->whereIn('status', Warehouses::OPEN_PURCHASE)->whereNotNull('supplier_uuid')->get()
            ->groupBy(fn ($order) => "{$order->supplier_uuid}|{$order->warehouse_uuid}")->map(function ($orders) {
                $supplier = $orders->first()->supplier;
                $place    = $supplier?->place_uuid ? Place::where('uuid', $supplier->place_uuid)->first() : null;
                $lat      = $place?->location ? (float) $place->location->getLat() : 0.0;
                $lng      = $place?->location ? (float) $place->location->getLng() : 0.0;

                return ['name' => $supplier?->name, 'public_id' => $supplier?->public_id, 'warehouse' => $orders->first()->warehouse_uuid, 'orders' => $orders->count(), 'point' => $lat || $lng ? ['lat' => $lat, 'lng' => $lng] : null];
            })->values();

        return response()->json([
            'warehouses' => $all->sortBy('name')->values()->map(fn ($warehouse) => [
                'uuid'    => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'status' => $warehouse->status, 'point' => Warehouses::point($warehouse), 'has_address' => Warehouses::hasStreet($warehouse),
                'address' => collect([$warehouse->place?->street1, $warehouse->place?->city, $warehouse->place?->country])->filter()->implode(', ') ?: null,
                'on_hand' => (int) ($held[$warehouse->uuid] ?? 0), 'unbinned' => (int) ($loose[$warehouse->uuid] ?? 0), 'inbound' => (int) ($in[$warehouse->uuid] ?? 0) + $moves->where('to_warehouse_uuid', $warehouse->uuid)->count(), 'to_ship' => (int) ($out[$warehouse->uuid] ?? 0),
            ]),
            'transfers'  => $moves->map(fn ($move) => ['public_id' => $move->public_id, 'number' => $move->transfer_number ?: $move->public_id, 'from' => $move->from_warehouse_uuid, 'to' => $move->to_warehouse_uuid]),
            'suppliers'  => $suppliers,
        ]);
    }

    /** GET warehouses/table/export */
    public function exportTable(Request $request)
    {
        $rows = $this->listed($request)->when($request->input('ids'), fn ($query, $ids) => $query->whereIn('pallet_warehouses.uuid', (array) (is_string($ids) ? explode(',', $ids) : $ids)))->orderBy('pallet_warehouses.name')->get();

        return WarehouseTimeline::csv(
            ['Warehouse', 'Code', 'Type', 'Status', 'Default', 'Street', 'City', 'Postal code', 'Country', 'Latitude', 'Longitude', 'Timezone', 'Phone', 'Email', 'Manager', 'Capacity', 'Zones', 'Locations', 'Docks', 'On hand', 'Available', 'Unbinned'],
            $rows->map(function ($warehouse) {
                $row   = $this->row($warehouse);
                $place = $warehouse->place;

                return [$row['name'], $row['code'], $row['type'], $row['status'], $row['is_default'] ? 'Yes' : 'No', $place?->street1, $place?->city, $place?->postal_code, $place?->country, $row['point']['lat'] ?? null, $row['point']['lng'] ?? null, $warehouse->timezone, $warehouse->phone, $warehouse->email, $row['manager'], $row['capacity'], $row['zones'], $row['locations'], $row['docks'], $row['on_hand'], $row['available'], $row['unbinned']];
            }),
            'warehouses.csv'
        );
    }

    /* ── The document ─────────────────────────────────────────────────── */

    /** GET warehouses/{id}/document */
    public function show(string $id)
    {
        $warehouse = Warehouses::find($id)->load('manager');
        $uuid      = $warehouse->uuid;
        $at        = 'coalesce(received_at, created_at)';
        $stock     = DB::table('pallet_inventories')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->where('quantity', '!=', 0)->selectRaw(
            'count(*) as stock_rows, count(distinct product_uuid) as products, coalesce(sum(quantity), 0) as on_hand, coalesce(sum(available_quantity), 0) as available, coalesce(sum(reserved_quantity), 0) as reserved, '
            . "coalesce(sum(case when bin_location_uuid is null and quantity > 0 then quantity else 0 end), 0) as unbinned, sum(bin_location_uuid is null and quantity > 0) as unbinned_rows, min(case when bin_location_uuid is null then {$at} end) as first_at, max(case when bin_location_uuid is null then {$at} end) as last_at"
        )->first();
        $held      = DB::table('pallet_inventories')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->whereNotNull('bin_location_uuid')->groupBy('bin_location_uuid')->selectRaw('bin_location_uuid, sum(quantity) as units')->pluck('units', 'bin_location_uuid');
        $locations = BinLocation::where('warehouse_uuid', $uuid)->whereNull('retired_at')->get();
        $zones     = WarehouseZone::where('warehouse_uuid', $uuid)->orderBy('code')->get();
        $used      = fn ($group) => (int) $group->sum(fn ($location) => $held[$location->uuid] ?? 0);
        $loose     = $locations->whereNull('zone_uuid');
        $capacity  = Warehouses::capacity($warehouse, (float) $locations->sum('capacity'));
        $holds     = DB::table('pallet_inventory_reservations')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->where('status', 'active')->selectRaw('count(*) as holds, count(distinct coalesce(sales_order_uuid, order_uuid)) as orders')->first();

        $purchases = PurchaseOrder::where('warehouse_uuid', $uuid)->whereIn('status', Warehouses::OPEN_PURCHASE);
        $sales     = SalesOrder::where('warehouse_uuid', $uuid)->whereIn('status', Warehouses::OPEN_SALES);
        $picking   = PickList::where('warehouse_uuid', $uuid)->whereIn('status', Warehouses::OPEN_PICKING);
        $coming    = StockTransfer::where('to_warehouse_uuid', $uuid)->whereIn('status', Warehouses::OPEN_TRANSFER);
        $going     = StockTransfer::where('from_warehouse_uuid', $uuid)->whereIn('status', Warehouses::OPEN_TRANSFER);
        $next      = fn (string $kind, $query, string $number) => ['kind' => $kind, 'open' => (clone $query)->count(), 'next' => ($first = (clone $query)->orderBy('created_at')->first()) ? ['id' => $first->public_id, 'number' => $first->{$number} ?: $first->public_id] : null];
        $queues    = [$next('purchases', $purchases, 'order_number'), $next('sales', $sales, 'order_number'), $next('picking', $picking, 'pick_list_number'), $next('transfers', StockTransfer::whereIn('status', Warehouses::OPEN_TRANSFER)->where(fn ($where) => $where->where('from_warehouse_uuid', $uuid)->orWhere('to_warehouse_uuid', $uuid)), 'transfer_number')];
        $default   = Warehouses::default();
        $lanes     = $locations->filter(fn ($location) => $location->type === 'staging' || $zones->firstWhere('uuid', $location->zone_uuid)?->type === 'staging');
        $docks     = WarehouseDock::where('warehouse_uuid', $uuid)->count();

        return response()->json([
            'warehouse' => $this->payload($warehouse),
            'figures'   => [
                'on_hand'   => (int) $stock->on_hand, 'stock_rows' => (int) $stock->stock_rows, 'products' => (int) $stock->products, 'available' => (int) $stock->available, 'reserved' => (int) $stock->reserved, 'held_orders' => (int) $holds->orders,
                'unbinned'  => (int) $stock->unbinned, 'unbinned_rows' => (int) $stock->unbinned_rows, 'unbinned_first' => $stock->first_at, 'unbinned_last' => $stock->last_at,
                'locations' => $locations->count(), 'zones' => $zones->count(), 'blocked' => $locations->filter(fn ($location) => Locations::isBlocked($location))->count(),
                'capacity'  => $capacity, 'utilization' => $capacity > 0 ? round($stock->on_hand / $capacity * 100, 1) : null, 'unit' => Locations::unit(),
                // pick locations under their minimum, when the warehouse wants them topped up
                'low_pick'        => Warehouses::settings($warehouse, 'rules')['picking']['top_up'] ? $locations->filter(fn ($location) => $location->type === 'pick' && $location->topup_min && (int) ($held[$location->uuid] ?? 0) < (int) $location->topup_min)->pluck('bin_number')->values() : [],
                'inbound_orders'  => (clone $purchases)->count(), 'inbound_transfers' => $coming->count(), 'inbound_empty' => (clone $purchases)->whereDoesntHave('items')->count(),
                'outbound_orders' => (clone $sales)->count(), 'outbound_transfers' => $going->count(),
            ],
            'rail'      => ['structure' => $locations->count(), 'docks' => $docks + $lanes->count(), 'stock' => (int) $stock->stock_rows, 'flow' => array_sum(array_column($queues, 'open')), 'activity' => WarehouseTimeline::of($warehouse)->count()],
            'zones'     => $zones->map(fn ($zone) => ['uuid' => $zone->uuid, 'public_id' => $zone->public_id, 'code' => $zone->code, 'name' => $zone->name, 'type' => $zone->type, 'capacity' => (float) $zone->capacity, 'locations' => $locations->where('zone_uuid', $zone->uuid)->count(), 'used' => $used($locations->where('zone_uuid', $zone->uuid))]),
            'no_zone'   => ['locations' => $loose->count(), 'capacity' => (float) $loose->sum('capacity'), 'used' => $used($loose)],
            'sums'      => ['warehouse' => (float) $warehouse->capacity, 'zones' => (float) $zones->sum('capacity'), 'locations' => (float) $locations->sum('capacity'), 'located' => $used($locations)],
            'docks'     => $docks,
            'queues'    => $queues,
            'default'   => $default ? ['uuid' => $default->uuid, 'name' => $default->name, 'public_id' => $default->public_id] : null,
            'can'       => collect(Warehouses::ABILITIES)->mapWithKeys(fn ($ability) => [$ability => Warehouses::refusal($warehouse, $ability) === null]),
        ]);
    }

    private function payload(Warehouse $warehouse): array
    {
        $place = $warehouse->place;

        return [
            'uuid'       => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'code' => $warehouse->code, 'description' => $warehouse->description, 'type' => $warehouse->type, 'status' => $warehouse->status,
            'is_default' => (bool) $warehouse->is_default, 'is_3pl' => (bool) $place?->is_3pl, 'capacity' => (float) $warehouse->capacity, 'capacity_from' => data_get($warehouse->meta, 'capacity_from', 'set'), 'floor_area_sqm' => $warehouse->floor_area_sqm,
            'timezone'   => $warehouse->timezone, 'phone' => $warehouse->phone, 'email' => $warehouse->email, 'after_hours' => data_get($warehouse->meta, 'after_hours'),
            'manager'    => $warehouse->manager ? ['uuid' => $warehouse->manager->uuid, 'name' => $warehouse->manager->name] : null,
            'hours'      => Warehouses::hours($warehouse), 'has_hours' => Warehouses::hasHours($warehouse), 'metadata' => (object) data_get($warehouse->meta, 'data', []),
            'point'      => Warehouses::point($warehouse),
            'place'      => $place ? ['public_id' => $place->public_id, 'name' => $place->name, 'street1' => $place->street1, 'street2' => $place->street2, 'building' => $place->building, 'district' => $place->district, 'city' => $place->city, 'province' => $place->province, 'postal_code' => $place->postal_code, 'country' => $place->country] : null,
            'created_at' => $warehouse->created_at, 'updated_at' => $warehouse->updated_at,
        ];
    }

    /** GET warehouses/{id}/performance?days= */
    public function performance(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $uuid      = $warehouse->uuid;
        $days      = in_array((int) $request->input('days'), [30, 90, 365]) ? (int) $request->input('days') : 90;
        $since     = now()->subDays($days);
        $happened  = 'coalesce(t.transaction_created_at, t.created_at)';
        $ledger    = fn (array $types) => WarehouseTimeline::ledgerOf($warehouse)->whereIn('t.transaction_type', $types)->whereRaw("{$happened} >= ?", [$since]);
        $seen      = fn ($query, string $column) => ['count' => (clone $query)->count(), 'last' => (clone $query)->max($column)];

        $received = $ledger(['received'])->get(['t.meta', DB::raw("{$happened} as at")]);
        $shipped  = StockTransfer::with('toWarehouse:uuid,name')->where('from_warehouse_uuid', $uuid)->where('shipped_at', '>=', $since)->get();
        $waves    = Wave::where('warehouse_uuid', $uuid)->where('created_at', '>=', $since)->whereNotIn('status', ['draft', 'planned'])->get(['status', 'started_at', 'created_at']);
        $counted  = CycleCount::where('warehouse_uuid', $uuid)->where('completed_at', '>=', $since)->get(['status', 'completed_at']);
        $put      = $ledger(['put_away'])->where('t.quantity', '>', 0)->get([DB::raw('i.received_at as received'), DB::raw("{$happened} as at")])->filter(fn ($row) => $row->received);
        $oldest   = DB::table('pallet_inventories')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->whereNull('bin_location_uuid')->where('quantity', '>', 0)->selectRaw('sum(quantity) as units, min(coalesce(received_at, created_at)) as first')->first();
        $picked   = DB::table('pallet_pick_list_items as x')->join('pallet_pick_lists as l', 'l.uuid', '=', 'x.pick_list_uuid')->where('l.warehouse_uuid', $uuid)->where('x.picked_at', '>=', $since)->whereNull('x.deleted_at')->selectRaw('count(*) as total, sum(x.quantity_picked = x.quantity_requested) as exact')->first();
        $adjusted = $ledger(['adjusted', 'adjustment', 'damaged', 'expired', 'lost', 'found'])->selectRaw("count(*) as total, coalesce(sum(t.quantity), 0) as net, max({$happened}) as last")->first();

        return response()->json([
            'days'        => $days,
            'receipts'    => ['count' => $received->map(fn ($row) => data_get(json_decode($row->meta ?? 'null', true), 'purchase_order_uuid', $row->at))->unique()->count(), 'last' => $received->max('at')],
            'transfers'   => ['count' => $shipped->count(), 'to' => $shipped->map(fn ($transfer) => $transfer->toWarehouse?->name)->filter()->unique()->values()],
            'waves'       => ['count' => $waves->count(), 'cancelled' => $waves->where('status', 'cancelled')->count()],
            'counts'      => ['count' => $counted->count(), 'rejected' => $counted->where('status', 'rejected')->count()],
            'dock_hours'  => $put->isEmpty() ? null : round($put->avg(fn ($row) => max(0, Carbon::parse($row->received)->diffInMinutes(Carbon::parse($row->at)))) / 60, 1),
            'backlog'     => ['units' => (int) $oldest->units, 'days' => $oldest->first ? (int) Carbon::parse($oldest->first)->diffInDays(now()) : null],
            'accuracy'    => $picked->total ? round($picked->exact / $picked->total * 100, 1) : null,
            'picked'      => (int) $picked->total,
            'adjustments' => ['count' => (int) $adjusted->total, 'net' => (int) $adjusted->net, 'last' => $adjusted->last],
        ]);
    }

    /**
     * GET warehouses/{id}/structure: zones, locations and what is in them, in one read. How a
     * warehouse is divided is decided here and in `Support\Locations` only; the screens take
     * the zone, aisle, rack, shelf and state as given.
     */
    public function structure(string $id)
    {
        $warehouse = Warehouses::find($id);
        $uuid      = $warehouse->uuid;
        $held      = DB::table('pallet_inventories')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->whereNotNull('bin_location_uuid')->groupBy('bin_location_uuid')->selectRaw('bin_location_uuid, sum(quantity) as units, sum(reserved_quantity) as reserved, count(*) as stock_rows')->get()->keyBy('bin_location_uuid');
        $locations = BinLocation::where('warehouse_uuid', $uuid)->orderBy('bin_number')->get()->map(function ($location) use ($held) {
            $position = BinLocation::positionFor($location);
            $units    = (int) ($held[$location->uuid]->units ?? 0);
            $capacity = (float) $location->capacity;

            return [
                'uuid'  => $location->uuid, 'public_id' => $location->public_id, 'name' => $location->bin_number, 'barcode' => $location->barcode, 'zone' => $location->zone_uuid, 'aisle' => $position['aisle'], 'rack' => $position['rack'], 'level' => $position['level'], 'bin' => $location->bin_code,
                'type'  => $location->type, 'capacity' => $capacity, 'on_hand' => $units, 'reserved' => (int) ($held[$location->uuid]->reserved ?? 0), 'stock_rows' => (int) ($held[$location->uuid]->stock_rows ?? 0), 'priority' => (int) $location->priority, 'dock' => $location->dock_uuid, 'last_printed_at' => $location->last_printed_at,
                'state' => match (true) {
                    $location->retired_at !== null                           => 'retired',
                    Locations::isBlocked($location)                          => 'blocked',
                    in_array($location->status, Locations::OUT_OF_USE)       => $location->status,
                    $capacity > 0 && $units > $capacity                      => 'over',
                    $units === 0                                             => 'empty',
                    default                                                  => 'active',
                },
                'reason' => $location->blocked_reason,
            ];
        });

        return response()->json([
            'zones'     => WarehouseZone::where('warehouse_uuid', $uuid)->orderBy('code')->get()->map(fn ($zone) => ['uuid' => $zone->uuid, 'public_id' => $zone->public_id, 'code' => $zone->code, 'name' => $zone->name, 'type' => $zone->type, 'status' => $zone->status, 'capacity' => (float) $zone->capacity]),
            'locations' => $locations->values(),
            'unbinned'  => (int) DB::table('pallet_inventories')->where('warehouse_uuid', $uuid)->whereNull('deleted_at')->whereNull('bin_location_uuid')->where('quantity', '>', 0)->sum('quantity'),
            'unit'      => Locations::unit(),
            'types'     => Locations::TYPES,
        ]);
    }

    /* ── Stock held here ──────────────────────────────────────────────── */

    /** GET warehouses/{id}/stock?view&group&zone&status&as_of&query&limit&format */
    public function stock(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $rows      = $this->stockRows($warehouse, $request);
        $views     = ['all', 'unbinned', 'reserved', 'expiring', 'quarantined', 'over', 'negative'];
        $in        = fn ($row, string $view) => match ($view) {
            'unbinned'    => !$row['location'],
            'reserved'    => $row['reserved'] > 0,
            'expiring'    => $row['expires_in'] !== null && $row['expires_in'] <= 30,
            'quarantined' => $row['quarantined'],
            'over'        => $row['is_over'],
            'negative'    => $row['on_hand'] < 0,
            default       => true,
        };
        $view  = in_array($request->input('view'), $views) ? $request->input('view') : 'all';
        $shown = $rows->filter(fn ($row) => $in($row, $view))->values();
        if ($request->input('format') === 'csv') {
            return WarehouseTimeline::csv(['Product', 'SKU', 'Variant', 'Lot', 'Location', 'Zone', 'Status', 'Expiry', 'Received', 'On hand', 'Reserved', 'Available'], $shown->map(fn ($row) => [$row['product'], $row['sku'], $row['variant'], $row['lot'], $row['location']['name'] ?? 'Unbinned', $row['zone'], $row['status'], $row['expiry'], $row['received'], $row['on_hand'], $row['reserved'], $row['available']]), 'stock.csv');
        }
        $limit = min(1000, max(1, (int) $request->input('limit', 100)));
        $list  = $this->grouped($shown, (string) $request->input('group', 'rows'));

        return response()->json([
            'rows'   => $list->take($limit)->values(),
            'total'  => $list->count(),
            'views'  => collect($views)->mapWithKeys(fn ($name) => [$name => $rows->filter(fn ($row) => $in($row, $name))->count()]),
            'totals' => ['rows' => $shown->count(), 'products' => $shown->pluck('product_uuid')->unique()->count(), 'lots' => $shown->pluck('lot')->filter()->unique()->count(), 'on_hand' => $shown->sum('on_hand'), 'reserved' => $shown->sum('reserved'), 'available' => $shown->sum('available')],
            'as_of'  => $request->input('as_of'),
        ]);
    }

    private function stockRows(Warehouse $warehouse, Request $request): Collection
    {
        $asOf  = $request->input('as_of') ? Carbon::parse($request->input('as_of'), $warehouse->timezone ?: config('app.timezone'))->endOfDay()->timezone(config('app.timezone')) : null;
        $since = $asOf && $asOf->isPast() ? WarehouseTimeline::ledgerOf($warehouse)->whereRaw('coalesce(t.transaction_created_at, t.created_at) > ?', [$asOf])->groupBy('t.inventory_uuid')->selectRaw('t.inventory_uuid, sum(t.quantity) as units')->pluck('units', 'inventory_uuid') : null;
        $query = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')
            ->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 'i.variant_uuid')->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')
            ->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_warehouse_zones as z', 'z.uuid', '=', DB::raw('coalesce(b.zone_uuid, i.zone_uuid)'))
            ->where('i.warehouse_uuid', $warehouse->uuid)
            ->when($since === null, fn ($where) => $where->whereNull('i.deleted_at')->where('i.quantity', '!=', 0))
            ->when($request->input('zone'), fn ($where, $zone) => $where->where('z.uuid', $zone))
            ->when($request->input('status'), fn ($where, $status) => $where->where('i.status', $status))
            ->when(trim((string) $request->input('query')), function ($where, $search) {
                $like = '%' . addcslashes($search, '%_') . '%';
                $where->where(fn ($any) => collect(['p.name', 'p.sku', 'v.name', 'v.sku', 'i.lot_number', 'l.batch_number', 'b.bin_number'])->each(fn ($column) => $any->orWhere($column, 'like', $like)));
            })
            ->orderBy('p.name')->orderBy('b.bin_number')->limit(5000)
            ->get(['i.uuid', 'i.public_id', 'i.product_uuid', 'i.variant_uuid', 'i.batch_uuid', 'i.status', 'i.quarantined', 'i.quantity', 'i.reserved_quantity', 'i.available_quantity', 'i.expiry_date_at', 'i.received_at', 'i.created_at', 'p.public_id as product_id', 'p.name as product', 'p.sku', 'v.name as variant', 'v.sku as variant_sku', DB::raw('coalesce(i.lot_number, l.batch_number) as lot'), 'b.uuid as bin', 'b.public_id as bin_id', 'b.bin_number', 'b.capacity', 'z.code as zone_code', 'z.name as zone_name']);
        $load  = $query->groupBy('bin')->map(fn ($rows) => $rows->sum('quantity'));

        return $query->map(function ($row) use ($since, $load, $asOf) {
            $onHand = (int) $row->quantity - (int) ($since[$row->uuid] ?? 0);

            return [
                'uuid'        => $row->uuid, 'public_id' => $row->public_id, 'product' => $row->product, 'product_id' => $row->product_id, 'product_uuid' => $row->product_uuid, 'variant' => $row->variant, 'variant_uuid' => $row->variant_uuid, 'batch_uuid' => $row->batch_uuid, 'sku' => $row->variant_sku ?: $row->sku, 'lot' => $row->lot,
                'location'    => $row->bin ? ['uuid' => $row->bin, 'public_id' => $row->bin_id, 'name' => $row->bin_number] : null, 'zone' => $row->zone_code ?: $row->zone_name, 'status' => $row->status,
                'quarantined' => (int) $row->quarantined > 0 || $row->status === 'quarantined', 'is_over' => $row->bin && (float) $row->capacity > 0 && $load[$row->bin] > (float) $row->capacity,
                'expiry'      => $row->expiry_date_at, 'expires_in' => $row->expiry_date_at ? (int) now()->startOfDay()->diffInDays(Carbon::parse($row->expiry_date_at)->startOfDay(), false) : null, 'received' => $row->received_at ?? $row->created_at,
                'on_hand'     => $onHand, 'reserved' => $asOf && $since !== null ? 0 : (int) $row->reserved_quantity, 'available' => $asOf && $since !== null ? $onHand : (int) $row->available_quantity,
            ];
        })->filter(fn ($row) => $row['on_hand'] !== 0)->values();
    }

    private function grouped(Collection $rows, string $by): Collection
    {
        $keys = ['product' => fn ($row) => $row['product_uuid'] . $row['variant_uuid'], 'location' => fn ($row) => $row['location']['uuid'] ?? '', 'lot' => fn ($row) => $row['lot'] ?? ''];
        if (!isset($keys[$by])) {
            return $rows;
        }

        return $rows->groupBy($keys[$by])->map(function ($group, $key) use ($by) {
            $first = $group->first();

            return [
                'uuid'    => "{$by}-{$key}", 'group' => $by, 'rows' => $group->count(), 'products' => $group->pluck('product_uuid')->unique()->count(), 'locations' => $group->pluck('location.uuid')->unique()->count(), 'lots' => $group->pluck('lot')->filter()->unique()->count(),
                'product' => $first['product'], 'product_id' => $first['product_id'], 'variant' => $first['variant'], 'sku' => $first['sku'], 'lot' => $by === 'lot' ? $first['lot'] : null, 'location' => $by === 'location' ? $first['location'] : null, 'zone' => $by === 'location' ? $first['zone'] : null,
                'expiry'  => $group->pluck('expiry')->filter()->min(), 'on_hand' => $group->sum('on_hand'), 'reserved' => $group->sum('reserved'), 'available' => $group->sum('available'),
            ];
        })->values();
    }

    /** GET warehouses/{id}/stock-summary: how old it is, where it sits, what it is worth and what moved lately. */
    public function stockSummary(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $rows      = Inventory::with('product:uuid,unit_cost,unit_price,currency')->where('warehouse_uuid', $warehouse->uuid)->where('quantity', '>', 0)->get();
        $ages      = ['30' => 0, '90' => 0, '180' => 0, 'over' => 0];
        foreach ($rows as $row) {
            $days = (int) Carbon::parse($row->received_at ?? $row->created_at)->diffInDays(now());
            $ages[$days <= 30 ? '30' : ($days <= 90 ? '90' : ($days <= 180 ? '180' : 'over'))] += (int) $row->quantity;
        }
        $total    = (int) $rows->sum('quantity');
        $isHeld   = fn ($row) => (int) $row->quarantined > 0 || $row->status === 'quarantined' || $row->binLocation?->type === 'quarantine';
        $leaving  = (int) DB::table('pallet_stock_transfer_items as x')->join('pallet_stock_transfers as t', 't.uuid', '=', 'x.stock_transfer_uuid')->where('t.from_warehouse_uuid', $warehouse->uuid)->whereIn('t.status', Warehouses::IN_TRANSIT)->whereNull('x.deleted_at')->whereNull('t.deleted_at')->selectRaw('coalesce(sum(greatest(x.quantity - coalesce(x.quantity_received, 0), 0)), 0) as units')->value('units');
        $home     = PalletSettings::currency();
        $worth    = fn (string $field) => $rows->groupBy(fn ($row) => $row->product?->currency ?: $home)->map(fn ($group) => $group->sum(fn ($row) => (int) $row->quantity * (float) ($field === 'unit_cost' && (float) $row->unit_cost > 0 ? $row->unit_cost : $row->product?->{$field})))->filter()->all();
        $location = (int) $rows->whereNotNull('bin_location_uuid')->reject($isHeld)->sum('quantity');

        return response()->json([
            'ages'      => $ages,
            'total'     => $total,
            'places'    => ['located' => $location, 'unbinned' => (int) $rows->whereNull('bin_location_uuid')->reject($isHeld)->sum('quantity'), 'in_transit' => $leaving, 'quarantine' => (int) $rows->filter($isHeld)->sum('quantity')],
            'cost'      => (object) $worth('unit_cost'),
            'price'     => (object) $worth('unit_price'),
            'expiring'  => (int) $rows->filter(fn ($row) => $row->expiry_date_at && Carbon::parse($row->expiry_date_at)->lte(now()->addDays(30)))->sum('quantity'),
            'movements' => WarehouseTimeline::movementsOf($warehouse, min(100, max(1, (int) $request->input('limit', 6)))),
        ]);
    }

    /* ── Inbound, outbound ────────────────────────────────────────────── */

    /** GET warehouses/{id}/flow?range=open|today|week|past&dock= */
    public function flow(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $uuid      = $warehouse->uuid;
        $zone      = $warehouse->timezone ?: config('app.timezone');
        $range     = $request->input('range', 'open');
        $today     = now()->timezone($zone)->startOfDay();
        $booked    = DockAppointment::with('dock:uuid,dock_number')->where('warehouse_uuid', $uuid)->whereNotIn('status', ['cancelled'])->where('starts_at', '>=', now()->subDays(90))->orderBy('starts_at')->get();
        $dock      = $request->input('dock');
        $at        = $booked->whereNotNull('subject_uuid')->groupBy('subject_uuid');
        $within    = function ($query, string $column, array $open) use ($range, $today) {
            $due = fn ($from, $to) => $query->whereIn('status', $open)->where(fn ($where) => $where->whereBetween($column, [$from, $to])->orWhereIn('uuid', DockAppointment::whereBetween('starts_at', [$from, $to])->whereNotNull('subject_uuid')->select('subject_uuid')));
            match ($range) {
                'today' => $due($today->copy()->utc(), $today->copy()->endOfDay()->utc()),
                'week'  => $due($today->copy()->utc(), $today->copy()->addDays(7)->endOfDay()->utc()),
                'past'  => $query->where('created_at', '>=', now()->subDays(90)),
                default => $query->whereIn('status', $open),
            };

            return $query->latest('created_at')->limit(200)->get();
        };
        $slot = function ($record) use ($at) {
            $appointment = ($at[$record->uuid] ?? collect())->first(fn ($one) => $one->status !== 'done') ?? ($at[$record->uuid] ?? collect())->last();

            return $appointment ? ['id' => $appointment->public_id, 'dock' => $appointment->dock?->dock_number, 'dock_uuid' => $appointment->dock_uuid, 'at' => $appointment->starts_at] : null;
        };
        $onDock = fn ($rows) => $dock ? $rows->filter(fn ($row) => ($row['appointment']['dock_uuid'] ?? null) === $dock)->values() : $rows->values();

        $purchases = $within(PurchaseOrder::without(['items.product', 'items.variant', 'items.warehouse'])->with(['supplier', 'items'])->where('warehouse_uuid', $uuid), 'expected_delivery_at', Warehouses::OPEN_PURCHASE)->map(fn ($order) => [
            'uuid'     => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'supplier' => $order->supplier?->name, 'lines' => $order->items->count(), 'ordered' => (int) $order->items->sum('quantity'), 'received' => (int) $order->items->sum('quantity_received'),
            'expected' => $order->expected_delivery_at, 'status' => $order->status, 'is_open' => in_array($order->status, Warehouses::OPEN_PURCHASE), 'appointment' => $slot($order),
        ]);
        $closed  = PurchaseOrder::with('supplier')->where('warehouse_uuid', $uuid)->whereNotIn('status', Warehouses::OPEN_PURCHASE)->where('updated_at', '>=', now()->subDays(90))->latest('updated_at')->get();
        $done    = $closed->whereIn('status', ['received', 'completed', 'closed', 'closed_short'])->first();
        $holds   = DB::table('pallet_inventory_reservations')->where('warehouse_uuid', $uuid)->where('status', 'active')->whereNull('deleted_at')->whereNotNull('sales_order_uuid')->groupBy('sales_order_uuid')->selectRaw('sales_order_uuid, sum(quantity) as units')->pluck('units', 'sales_order_uuid');
        $orders  = $within(SalesOrder::without(['items.product', 'items.variant', 'items.warehouse', 'items.inventory'])->with(['customer', 'items'])->where('warehouse_uuid', $uuid), 'expected_delivery_at', Warehouses::OPEN_SALES);
        $lists   = PickList::whereIn('sales_order_uuid', $orders->pluck('uuid'))->latest('created_at')->get()->groupBy('sales_order_uuid');
        $sales   = $orders->map(function ($order) use ($holds, $lists, $slot) {
            $shipped = (int) $order->items->sum('quantity_fulfilled');
            $ordered = (int) $order->items->sum('quantity');
            $held    = (int) ($holds[$order->uuid] ?? 0);
            $list    = ($lists[$order->uuid] ?? collect())->first();

            return [
                'uuid'       => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'customer' => $order->customer?->name, 'lines' => $order->items->count(), 'ordered' => $ordered, 'shipped' => $shipped, 'held' => $held,
                'allocation' => $shipped >= $ordered && $ordered > 0 ? 'shipped' : ($shipped > 0 ? 'partly_shipped' : ($held >= $ordered && $ordered > 0 ? 'allocated' : ($held > 0 ? 'partly_allocated' : 'none'))),
                'pick_list'  => $list ? ['id' => $list->public_id, 'number' => $list->pick_list_number ?: $list->public_id] : null, 'promised' => $order->expected_delivery_at, 'status' => $order->status, 'is_open' => in_array($order->status, Warehouses::OPEN_SALES), 'appointment' => $slot($order),
            ];
        });
        $picking = PickList::with(['wave', 'assignedTo', 'items'])->where('warehouse_uuid', $uuid)->when($range === 'past', fn ($query) => $query->where('created_at', '>=', now()->subDays(90)), fn ($query) => $query->whereIn('status', Warehouses::OPEN_PICKING))->latest('created_at')->limit(200)->get()->map(fn ($list) => [
            'uuid'       => $list->uuid, 'public_id' => $list->public_id, 'number' => $list->pick_list_number ?: $list->public_id, 'type' => $list->type, 'wave' => $list->wave?->wave_number, 'assigned' => $list->assignedTo?->name, 'lines' => $list->items->count(), 'started' => $list->started_at, 'status' => $list->status, 'is_open' => in_array($list->status, Warehouses::OPEN_PICKING),
            'stale_days' => $list->status === 'in_progress' && $list->started_at && !$list->completed_at ? (int) Carbon::parse($list->started_at)->diffInDays(now()) : null,
        ]);
        $transfers = fn (string $mine, string $theirs) => StockTransfer::with(["{$theirs}Warehouse:uuid,name", 'items'])->where("{$mine}_warehouse_uuid", $uuid)->when($range !== 'open', fn ($query) => $query->where(fn ($where) => $where->whereIn('status', Warehouses::OPEN_TRANSFER)->orWhere('created_at', '>=', now()->subDays(90))), fn ($query) => $query->where(fn ($where) => $where->whereIn('status', Warehouses::OPEN_TRANSFER)->orWhere('created_at', '>=', now()->subDays(90))))
            ->latest('created_at')->limit(200)->get()->map(fn ($transfer) => [
                'uuid' => $transfer->uuid, 'public_id' => $transfer->public_id, 'number' => $transfer->transfer_number ?: $transfer->public_id, 'other' => $transfer->{"{$theirs}Warehouse"}?->name, 'quantity' => (int) $transfer->items->sum('quantity'), 'received' => (int) $transfer->items->sum('quantity_received'), 'shipped' => $transfer->shipped_at, 'status' => $transfer->status, 'is_open' => in_array($transfer->status, Warehouses::OPEN_TRANSFER), 'appointment' => $slot($transfer),
            ]);
        $coming = $transfers('to', 'from');

        return response()->json([
            'now'       => now(), 'timezone' => $zone,
            'purchases' => $onDock($purchases), 'closed' => $closed->count(), 'closed_rows' => $closed->take(20)->values()->map(fn ($order) => ['public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'supplier' => $order->supplier?->name, 'status' => $order->status, 'at' => $order->updated_at]),
            'received'  => $done ? ['public_id' => $done->public_id, 'number' => $done->order_number ?: $done->public_id, 'supplier' => $done->supplier?->name, 'at' => $done->updated_at] : null,
            'coming'    => $onDock($coming->where('is_open', true)->values()), 'sales' => $onDock($sales), 'picking' => $picking, 'going' => $onDock($transfers('from', 'to')),
            'docks'     => WarehouseDock::where('warehouse_uuid', $uuid)->orderBy('dock_number')->get(['uuid', 'dock_number']),
            'strip'     => $booked->filter(fn ($one) => $one->starts_at->copy()->timezone($zone)->isSameDay($today))->values()->map(fn ($one) => ['id' => $one->public_id, 'direction' => $one->direction, 'label' => $one->subject_number ?: $one->party, 'dock' => $one->dock?->dock_number, 'from' => $one->starts_at, 'to' => $one->ends_at, 'status' => $one->status]),
        ]);
    }

    /* ── Activity ─────────────────────────────────────────────────────── */

    /** GET warehouses/{id}/activity?kind&by&since&limit&format=csv */
    public function activity(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $days      = (int) $request->input('days');
        $all       = WarehouseTimeline::of($warehouse)
            ->when($request->input('by'), fn ($events, $by) => $events->where('by', $by))
            ->when($days > 0, fn ($events) => $events->where('at', '>=', now()->subDays($days)->toIso8601String()))->values();
        $counts = $all->countBy('kind');
        $events = $all->when(in_array($request->input('kind'), WarehouseTimeline::KINDS), fn ($rows) => $rows->where('kind', $request->input('kind')))->values();

        if ($request->input('format') === 'csv') {
            return WarehouseTimeline::csv(['When', 'Kind', 'Event', 'Reference', 'Product', 'Change', 'Balance', 'By'], $events->map(fn ($event) => [$event['at'], $event['kind'], $event['action'] ?? $event['event'] ?? $event['type'] ?? 'comment', $event['reference'] ?? null, $event['product'] ?? null, $event['quantity'] ?? $event['content'] ?? collect($event['changes'] ?? [])->map(fn ($change) => "{$change['field']}: {$this->plain($change['from'])} -> {$this->plain($change['to'])}")->implode('; '), $event['balance'] ?? null, $event['by']]), 'warehouse-activity.csv');
        }

        return response()->json([
            'events' => $events->take(min(500, max(1, (int) $request->input('limit', 25))))->values(),
            'total'  => $events->count(),
            'counts' => ['all' => $all->count()] + collect(WarehouseTimeline::KINDS)->mapWithKeys(fn ($kind) => [$kind => $counts[$kind] ?? 0])->all(),
            'people' => WarehouseTimeline::of($warehouse)->pluck('by')->filter()->unique()->values(),
        ]);
    }

    private function plain($value): string
    {
        return is_scalar($value) ? (string) $value : ($value === null ? '-' : json_encode($value));
    }

    /** POST warehouses/{id}/comments { content, mentions: [user uuid] } */
    public function comment(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $content   = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a comment first.', 422);
        }
        $comment = new Comment(['content' => $content]);
        $comment->forceFill(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $warehouse->uuid, 'subject_type' => Warehouse::class])->save();

        // only people named in the text who belong to this company hear about it
        $named  = (array) $request->input('mentions', []);
        $people = !$named ? collect() : User::whereIn('uuid', $named)->where('uuid', '!=', session('user'))->whereExists(fn ($query) => $query->from('company_users')->whereColumn('company_users.user_uuid', 'users.uuid')->where('company_users.company_uuid', session('company'))->whereNull('company_users.deleted_at'))->get()->filter(fn ($person) => str_contains($content, "@{$person->name}"));
        $people->isNotEmpty() && Notification::send($people, new WarehouseMention($warehouse, $content, (string) DB::table('users')->where('uuid', session('user'))->value('name')));

        return response()->json(['id' => $comment->public_id, 'content' => $comment->content, 'notified' => $people->count()]);
    }

    /* ── The form ─────────────────────────────────────────────────────── */

    /** GET warehouses/{id}/form: the record as the edit sheet takes it, with what still points at it. */
    public function form(string $id)
    {
        $warehouse = Warehouses::find($id)->load('manager');
        $default   = Warehouses::default();

        return response()->json(['warehouse' => $this->payload($warehouse), 'links' => Warehouses::links($warehouse), 'closing' => Warehouses::closingRefusal($warehouse), 'default' => $default ? ['uuid' => $default->uuid, 'name' => $default->name] : null, 'unit' => Locations::unit(), 'locations_capacity' => (float) BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->sum('capacity'), 'others' => $this->others($warehouse->uuid), 'fields' => WarehouseFields::rows(), 'values' => (object) WarehouseFields::values($warehouse), 'docks' => WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->count()]);
    }

    /** Warehouses something could be moved to, or that could be the default instead. */
    private function others(?string $but = null): Collection
    {
        return Warehouses::query()->where('pallet_warehouses.status', 'active')->when($but, fn ($query) => $query->where('pallet_warehouses.uuid', '!=', $but))->orderBy('name')->get()->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name]);
    }

    /** GET warehouses/check?code=&id= */
    public function check(Request $request)
    {
        $default = Warehouses::default();

        return response()->json(['clash' => $this->clash(trim((string) $request->input('code')), $request->input('id')), 'default' => $default ? ['uuid' => $default->uuid, 'name' => $default->name] : null, 'unit' => Locations::unit(), 'types' => Warehouses::TYPES, 'statuses' => Warehouses::STATUSES, 'fields' => WarehouseFields::rows()]);
    }

    /** GET warehouses/timezone?lat&lng&country */
    public function timezone(Request $request)
    {
        $at = fn (string $key) => is_numeric($request->input($key)) ? (float) $request->input($key) : null;

        return response()->json(['timezone' => Warehouses::timezoneAt($at('lat'), $at('lng'), $request->input('country')), 'zones' => \DateTimeZone::listIdentifiers()]);
    }

    /** The warehouse that has this code. An archived one only warns: its records still carry the code. */
    private function clash(string $code, ?string $but = null): ?array
    {
        if ($code === '') {
            return null;
        }
        $other = Warehouse::withTrashed()->without(['place', 'sections', 'zones', 'docks'])->where('company_uuid', session('company'))->where('code', $code)->when($but, fn ($query) => $query->where('uuid', '!=', $but)->where('public_id', '!=', $but))->orderByRaw('deleted_at is not null')->first();

        return $other ? ['name' => $other->name, 'archived' => $other->deleted_at !== null] : null;
    }

    /** POST warehouses/form */
    public function store(Request $request)
    {
        return $this->write($request, new Warehouse(['company_uuid' => session('company'), 'created_by_uuid' => session('user')]));
    }

    /** PUT warehouses/{id}/form: only what is sent changes. */
    public function update(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        if ($refusal = Warehouses::refusal($warehouse, 'rules')) {
            return response()->error($refusal, 403);
        }

        return $this->write($request, $warehouse);
    }

    private function write(Request $request, Warehouse $warehouse)
    {
        $isNew  = !$warehouse->exists;
        $place  = (array) $request->input('place', []);
        $values = $request->only(['name', 'code', 'description', 'type', 'status', 'capacity', 'floor_area_sqm', 'timezone', 'phone', 'email', 'manager_uuid']);
        $issues = $this->issues($request, $warehouse, $values, $place);
        if ($issues) {
            return response()->json(['errors' => array_values($issues), 'issues' => $issues], 422);
        }

        DB::transaction(function () use ($request, $warehouse, $values, $place, $isNew) {
            foreach (['name', 'code', 'description', 'phone', 'email', 'timezone'] as $key) {
                if (array_key_exists($key, $values)) {
                    $values[$key] = trim((string) $values[$key]) ?: null;
                }
            }
            $before = $isNew ? null : $warehouse->getOriginal();
            $warehouse->fill($values);
            if ($isNew) {
                $warehouse->type ??= 'standard';
                $warehouse->status ??= 'active';
            }
            $meta = (array) $warehouse->meta;
            foreach (['capacity_from' => 'capacity_from', 'after_hours' => 'after_hours', 'metadata' => 'data'] as $key => $stored) {
                if ($request->has($key)) {
                    $meta[$stored] = $request->input($key);
                }
            }
            $warehouse->meta = $meta;
            if ($request->has('hours')) {
                $warehouse->operating_hours = collect($request->input('hours'))->mapWithKeys(fn ($day) => [$day['day'] => ['open' => (bool) $day['open']] + collect($day)->only(['from', 'to', 'receive_from', 'receive_to'])->map(fn ($time) => $day['open'] ? $time : null)->all()])->all();
            }
            if ($place || $request->has('is_3pl')) {
                $this->writePlace($warehouse, $place, $request);
            }
            $warehouse->save();
            WarehouseFields::save($warehouse, (array) $request->input('custom_fields', []));

            if ($isNew) {
                foreach (Warehouses::STARTS[$request->input('start', 'empty')] ?? [] as [$code, $name, $type]) {
                    WarehouseZone::create(['company_uuid' => $warehouse->company_uuid, 'created_by_uuid' => session('user'), 'warehouse_uuid' => $warehouse->uuid, 'code' => $code, 'name' => $name, 'type' => $type, 'status' => 'active']);
                }
            } elseif ($before) {
                // the activity log keeps name, code, type, status and capacity; the rest is written here
                $kept    = ['description', 'floor_area_sqm', 'timezone', 'phone', 'email'];
                $changed = array_filter($kept, fn ($key) => array_key_exists($key, $values) && (string) ($before[$key] ?? '') !== (string) $values[$key]);
                $extra   = ($place ? ['address'] : []);
                if ($changed || $extra) {
                    Warehouses::note($warehouse, 'Warehouse edited', collect($changed)->mapWithKeys(fn ($key) => [$key => $before[$key] ?? null])->all(), collect($changed)->mapWithKeys(fn ($key) => [$key => $values[$key]])->all() + ($extra ? ['address' => $warehouse->place()->first()?->address] : []));
                }
            }
        });

        if ($request->has('is_default') && $request->boolean('is_default') !== (bool) $warehouse->is_default) {
            Warehouses::makeDefault($request->boolean('is_default') ? $warehouse : null);
        }

        return response()->json(['warehouse' => $this->payload($warehouse->fresh(['place', 'manager']))]);
    }

    /** Why it cannot be saved, by field. */
    private function issues(Request $request, Warehouse $warehouse, array $values, array $place): array
    {
        $issues = [];
        $type   = $values['type'] ?? $warehouse->type;
        $status = $values['status'] ?? $warehouse->status ?? 'active';
        if ((!$warehouse->exists || array_key_exists('name', $values)) && trim((string) ($values['name'] ?? '')) === '') {
            $issues['name'] = 'A warehouse needs a name.';
        }
        $clash = array_key_exists('code', $values) ? $this->clash(trim((string) $values['code']), $warehouse->uuid) : null;
        if ($clash && !$clash['archived']) {
            $issues['code'] = "The code {$values['code']} is already used by {$clash['name']}.";
        }
        if (!in_array($status, Warehouses::STATUSES)) {
            $issues['status'] = 'Choose a status.';
        } elseif ($status === 'closed' && $warehouse->exists && $warehouse->status !== 'closed' && ($refusal = Warehouses::closingRefusal($warehouse))) {
            $issues['status'] = $refusal;
        }
        if (!$warehouse->exists || $request->has('custom_fields')) {
            foreach (WarehouseFields::rows()->where('required', true) as $field) {
                if (trim((string) $request->input("custom_fields.{$field['uuid']}", '')) === '') {
                    $issues["custom-{$field['uuid']}"] = "{$field['label']} is needed.";
                }
            }
        }
        $default = $request->has('is_default') ? $request->boolean('is_default') : (bool) $warehouse->is_default;
        if ($default && $status !== 'active') {
            $issues['is_default'] = 'Only an active warehouse can be the default.';
        }
        $has = fn (string $key) => array_key_exists($key, $place) ? $place[$key] : data_get($warehouse->place, $key);
        $lat = $place['lat'] ?? data_get(Warehouses::point($warehouse), 'lat');
        $lng = $place['lng'] ?? data_get(Warehouses::point($warehouse), 'lng');
        if (in_array($type, ['cold-storage', 'hazmat']) && (!$has('street1') || !is_numeric($lat) || !is_numeric($lng))) {
            $issues['place'] = $type === 'cold-storage' ? 'Cold storage needs an address with coordinates.' : 'Hazmat storage needs an address with coordinates.';
        }
        if ((isset($place['lat']) && abs((float) $place['lat']) > 90) || (isset($place['lng']) && abs((float) $place['lng']) > 180)) {
            $issues['place'] = 'Those coordinates are not on the map.';
        }
        if (!empty($values['email']) && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $issues['email'] = 'That is not an email address.';
        }
        if (!empty($values['timezone']) && !in_array($values['timezone'], \DateTimeZone::listIdentifiers())) {
            $issues['timezone'] = 'Choose a time zone from the list.';
        }
        foreach ((array) $request->input('hours', []) as $day) {
            $open = !empty($day['open']);
            if ($open && (empty($day['from']) || empty($day['to']) || $day['from'] >= $day['to'])) {
                $issues['hours'] = 'An open day needs an opening time before its closing time.';
            } elseif ($open && !empty($day['receive_from']) && !empty($day['receive_to']) && $day['receive_from'] >= $day['receive_to']) {
                $issues['hours'] = 'Receiving has to start before it ends.';
            }
        }
        foreach (['capacity', 'floor_area_sqm'] as $key) {
            if (isset($values[$key]) && (!is_numeric($values[$key]) || $values[$key] < 0)) {
                $issues[$key] = 'Give a number of 0 or more.';
            }
        }
        if (!empty($values['manager_uuid']) && !DB::table('company_users')->where('company_uuid', session('company'))->where('user_uuid', $values['manager_uuid'])->whereNull('deleted_at')->exists()) {
            $issues['manager_uuid'] = 'That person is not in this organisation.';
        }

        return $issues;
    }

    private function writePlace(Warehouse $warehouse, array $values, Request $request): void
    {
        $place  = $warehouse->place_uuid ? Place::where('uuid', $warehouse->place_uuid)->first() : null;
        $fields = collect($values)->only(['street1', 'street2', 'building', 'district', 'city', 'province', 'postal_code', 'country'])->map(fn ($value) => trim((string) $value) ?: null);
        $hasPin = is_numeric($values['lat'] ?? null) && is_numeric($values['lng'] ?? null);
        if (!$place) {
            if ($fields->filter()->isEmpty() && !$hasPin && !$request->boolean('is_3pl')) {
                return;
            }
            $place = new Place(['company_uuid' => $warehouse->company_uuid, 'type' => 'pallet-warehouse', 'location' => new Point(0, 0)]);
        }
        $place->name = $warehouse->name;
        foreach ($fields as $key => $value) {
            $place->{$key} = $value;
        }
        if ($hasPin) {
            $place->location = new Point((float) $values['lat'], (float) $values['lng']);
        }
        if ($request->has('is_3pl')) {
            $place->is_3pl = $request->boolean('is_3pl');
        }
        $place->save();
        $warehouse->place_uuid = $place->uuid;
        $warehouse->setRelation('place', $place);
    }

    /** POST warehouses/{id}/status { status } */
    public function status(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        if ($refusal = Warehouses::refusal($warehouse, 'rules')) {
            return response()->error($refusal, 403);
        }
        $status = (string) $request->input('status');
        $why    = !in_array($status, Warehouses::STATUSES) ? 'Choose a status.' : ($status === 'closed' ? Warehouses::closingRefusal($warehouse) : null);
        if (!$why && $warehouse->is_default && $status !== 'active') {
            $why = "{$warehouse->name} is the default warehouse. Choose another default first.";
        }
        if ($why) {
            return response()->error($why, 422);
        }
        $warehouse->status = $status;
        $warehouse->save();

        return response()->json(['status' => $status]);
    }

    /** GET warehouses/{id}/default: what making it the default changes. */
    public function defaultInfo(string $id)
    {
        $warehouse = Warehouses::find($id);
        $default   = Warehouses::default();

        return response()->json([
            'refusal' => Warehouses::defaultRefusal($warehouse), 'now' => $default ? ['uuid' => $default->uuid, 'name' => $default->name] : null,
            'zones'   => WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->count(), 'locations' => BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->count(),
            'others'  => Extensions::collect(Extensions::WAREHOUSE_DEFAULT, $warehouse, $default)->all(),
        ]);
    }

    /** POST warehouses/default { warehouse: id|null } */
    public function makeDefault(Request $request)
    {
        $was       = Warehouses::default();
        $warehouse = $request->input('warehouse') ? Warehouses::find($request->input('warehouse')) : null;
        if ($warehouse && ($refusal = Warehouses::refusal($warehouse, 'rules') ?? Warehouses::defaultRefusal($warehouse))) {
            return response()->error($refusal, 422);
        }
        Warehouses::makeDefault($warehouse);

        return response()->json(['default' => $warehouse ? ['uuid' => $warehouse->uuid, 'name' => $warehouse->name] : null, 'was' => ['warehouse' => $was?->uuid]]);
    }

    /** GET warehouses/{id}/links, for the delete dialog. */
    public function links(string $id)
    {
        $warehouse = Warehouses::find($id);

        return response()->json(Warehouses::links($warehouse) + ['refusal' => Warehouses::closingRefusal($warehouse)]);
    }
}
