<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the locations screens read: the list, the tree, the floor, one location and one zone. */
class LocationViews
{
    public const VIEWS = ['blocked', 'over', 'empty', 'incomplete', 'retired', 'created'];

    /* ── The list ───────────────────────────────────────────────────────── */

    /** The warehouse the screens open on when none is asked for: the default, else the one with most locations. */
    public static function warehouse(?string $id): ?Warehouse
    {
        $query = fn () => Warehouses::query()->without(['place', 'sections', 'zones', 'docks']);
        if ($id) {
            return $query()->where(fn ($where) => $where->where('pallet_warehouses.uuid', $id)->orWhere('pallet_warehouses.public_id', $id))->first();
        }

        return $query()->where('is_default', true)->first() ?? $query()->withCount(['binLocations' => fn ($bins) => $bins->whereNull('retired_at')])->orderByDesc('bin_locations_count')->orderBy('name')->first();
    }

    /** Locations as asked for: warehouse, zone (`none`), aisle, rack, type, view and words. */
    public static function query(array $input, ?Warehouse $warehouse)
    {
        $query = BinLocation::query()->where('pallet_bin_locations.company_uuid', session('company'))->where('pallet_bin_locations.warehouse_uuid', $warehouse?->uuid);
        $zone  = data_get($input, 'zone');
        if ($zone === 'none') {
            $query->whereNull('zone_uuid');
        } elseif ($zone) {
            $query->whereIn('zone_uuid', WarehouseZone::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $zone)->orWhere('public_id', $zone))->select('uuid'));
        }
        if (data_get($input, 'aisle') || data_get($input, 'rack')) {
            // a position can be read from the code, which only PHP knows how to do
            $racks = array_filter(explode(',', (string) data_get($input, 'rack')), 'strlen');
            $fits  = (clone $query)->get(['uuid', 'bin_number', 'aisle_code', 'rack_code', 'level_code'])->filter(function ($location) use ($input, $racks) {
                $at = BinLocation::positionFor($location);

                return (!data_get($input, 'aisle') || $at['aisle'] === data_get($input, 'aisle')) && (!$racks || in_array($at['rack'], $racks, true));
            });
            $query->whereIn('uuid', $fits->pluck('uuid'));
        }
        if ($types = array_filter(explode(',', (string) data_get($input, 'type')))) {
            $query->whereIn('type', $types);
        }
        if ($search = trim((string) data_get($input, 'query'))) {
            $like = '%' . addcslashes($search, '%_') . '%';
            $query->where(fn ($where) => $where->where('bin_number', 'like', $like)->orWhere('barcode', 'like', $like));
        }

        return $query;
    }

    public static function view($query, ?string $view)
    {
        $load = Locations::LOAD;
        if ($view !== 'retired') {
            $query->whereNull('retired_at');
        }
        $open = fn ($where) => $where->whereNotNull('blocked_at')->where(fn ($until) => $until->whereNull('blocked_until')->orWhere('blocked_until', '>', now()));

        match (true) {
            $view === 'blocked'    => $query->where(fn ($where) => $where->where($open)->orWhereIn('status', Locations::OUT_OF_USE)),
            $view === 'over'       => $query->where('capacity', '>', 0)->whereRaw("{$load} > capacity"),
            $view === 'empty'      => $query->whereRaw("{$load} = 0")->whereNotNull('zone_uuid')->where('capacity', '>', 0),
            $view === 'incomplete' => $query->where(fn ($where) => $where->whereNull('zone_uuid')->orWhereNull('capacity')->orWhere('capacity', '<=', 0)),
            $view === 'retired'    => $query->whereNotNull('retired_at'),
            $view === 'created'    => $query->whereIn('uuid', array_column((array) self::lastBulk()?->rows, 'uuid')),
            (bool) $view           => $query->where('type', $view),
            default                => null,
        };

        return $query;
    }

    /** The last bulk-create of this person that can still be undone. */
    public static function lastBulk(): ?ChangeSet
    {
        return ChangeSet::where('company_uuid', session('company'))->where('created_by_uuid', session('user'))->where('type', 'location_bulk')->where('status', 'applied')->where('undo_until', '>', now())->latest('id')->first();
    }

    public static function table(array $input): array
    {
        $warehouse = self::warehouse(data_get($input, 'warehouse'));
        $query     = self::view(self::query($input, $warehouse), data_get($input, 'view'));
        $sort      = (string) (data_get($input, 'sort') ?: 'place');
        $way       = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $load      = Locations::LOAD;
        match (ltrim($sort, '-')) {
            'name'     => $query->orderBy('bin_number', $way),
            'capacity' => $query->orderBy('capacity', $way),
            'on_hand'  => $query->orderByRaw("{$load} {$way}"),
            'level'    => $query->orderByRaw("case when capacity > 0 then {$load} / capacity else -1 end {$way}"),
            'type'     => $query->orderBy('type', $way),
            'retired'  => $query->orderBy('retired_at', $way),
            default    => $query->orderByRaw("(select coalesce(z.code, z.name) from pallet_warehouse_zones z where z.uuid = pallet_bin_locations.zone_uuid) {$way}"),
        };
        $limit = min(500, max(1, (int) data_get($input, 'limit', 50)));
        $page  = $query->orderBy('bin_number')->paginate($limit, ['pallet_bin_locations.*'], 'page', max(1, (int) data_get($input, 'page', 1)));

        return [
            'data' => self::rows(collect($page->items()), $warehouse),
            'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'last_page' => $page->lastPage(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage()],
        ];
    }

    /** Locations as every screen shows them. */
    public static function rows(Collection $locations, ?Warehouse $warehouse = null): array
    {
        $uuids = $locations->pluck('uuid');
        $held  = DB::table('pallet_inventories')->whereIn('bin_location_uuid', $uuids)->whereNull('deleted_at')->where('quantity', '!=', 0)->groupBy('bin_location_uuid')
            ->selectRaw('bin_location_uuid, sum(quantity) as units, sum(reserved_quantity) as reserved, count(distinct product_uuid) as skus, max(last_counted_at) as counted')->get()->keyBy('bin_location_uuid');
        $places = $warehouse ? collect([$warehouse->uuid => $warehouse]) : Warehouse::without(['place', 'sections', 'zones', 'docks'])->whereIn('uuid', $locations->pluck('warehouse_uuid')->unique())->get()->keyBy('uuid');

        return $locations->map(function ($location) use ($held, $places) {
            $here     = $held[$location->uuid] ?? null;
            $at       = BinLocation::positionFor($location);
            $units    = (int) ($here->units ?? 0);
            $capacity = (float) $location->capacity;

            return [
                'uuid'             => $location->uuid,
                'public_id'        => $location->public_id,
                'name'             => $location->bin_number,
                'barcode'          => $location->barcode,
                'warehouse'        => ['uuid' => $location->warehouse_uuid, 'public_id' => $places[$location->warehouse_uuid]?->public_id ?? null, 'name' => $places[$location->warehouse_uuid]?->name ?? null],
                'zone'             => $location->zone ? ['uuid' => $location->zone->uuid, 'public_id' => $location->zone->public_id, 'code' => $location->zone->code, 'name' => $location->zone->name, 'type' => $location->zone->type] : null,
                'aisle'            => $at['aisle'],
                'rack'             => $at['rack'],
                'shelf'            => $at['level'],
                'bin'              => $location->bin_code,
                'is_read'          => $at['read'],
                'type'             => $location->type,
                'status'           => $location->status,
                'state'            => self::state($location, $units),
                'reason'           => $location->blocked_at ? $location->blocked_reason : null,
                'blocked_until'    => $location->blocked_until?->toIso8601String(),
                'stops'            => array_values(array_filter(Locations::STOPS, fn ($stop) => Locations::isBlocked($location) && $location->{"stops_{$stop}"})),
                'retired_at'       => $location->retired_at?->toIso8601String(),
                'capacity'         => $capacity,
                'max_weight'       => $location->max_weight !== null ? (float) $location->max_weight : null,
                'dimensions'       => is_array($location->dimensions) ? $location->dimensions : null,
                'on_hand'          => $units,
                'reserved'         => (int) ($here->reserved ?? 0),
                'skus'             => (int) ($here->skus ?? 0),
                'level'            => $capacity > 0 ? round($units / $capacity * 100, 1) : null,
                'is_pickable'      => (bool) $location->is_pickable,
                'is_replenishable' => (bool) $location->is_replenishable,
                'allow_mixed'      => $location->allow_mixed,
                'priority'         => (int) $location->priority,
                'topup_min'        => $location->topup_min,
                'topup_max'        => $location->topup_max,
                'last_counted_at'  => $here->counted ?? null,
                'last_printed_at'  => $location->last_printed_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    public static function state(BinLocation $location, int $units): string
    {
        return match (true) {
            $location->retired_at !== null                                           => 'retired',
            Locations::isBlocked($location)                                          => 'blocked',
            in_array($location->status, Locations::OUT_OF_USE)                       => $location->status,
            (float) $location->capacity > 0 && $units > (float) $location->capacity  => 'over',
            !$location->zone_uuid || (float) $location->capacity <= 0                => 'incomplete',
            $units === 0                                                             => 'empty',
            default                                                                  => 'active',
        };
    }

    /** How many locations each tab holds, within the part of the tree that is open. */
    public static function counts(array $input): array
    {
        $warehouse = self::warehouse(data_get($input, 'warehouse'));
        $base      = fn () => self::query($input, $warehouse);
        $views     = ['all' => self::view($base(), null)->count()];
        foreach (self::view($base(), null)->toBase()->groupBy('type')->selectRaw('type, count(*) as total')->pluck('total', 'type') as $type => $total) {
            $views["type:{$type}"] = (int) $total;
        }
        foreach (['blocked', 'over', 'empty', 'incomplete', 'retired'] as $view) {
            $views[$view] = self::view($base(), $view)->count();
        }
        $bulk = self::lastBulk();

        return [
            'warehouse' => $warehouse ? ['uuid' => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'code' => $warehouse->code, 'when_full' => Locations::whenFull($warehouse)] : null,
            'views'     => $views,
            'types'     => Locations::TYPES,
            'unit'      => Locations::unit(),
            'bulk'      => $bulk && data_get($bulk->meta, 'warehouse') === $warehouse?->public_id ? [
                'id'      => $bulk->uuid, 'label' => $bulk->label, 'undo_until' => $bulk->undo_until->toIso8601String(), 'at' => $bulk->created_at->toIso8601String(),
                'zone'    => data_get($bulk->meta, 'zone') ? WarehouseZone::where('public_id', data_get($bulk->meta, 'zone'))->first(['uuid', 'public_id', 'name', 'code']) : null,
                'created' => collect((array) $bulk->rows)->where('outcome', 'created')->count(), 'moved' => collect((array) $bulk->rows)->where('outcome', 'changed')->count(),
                'new'     => collect((array) $bulk->rows)->where('outcome', 'created')->pluck('uuid')->all(),
                'by'      => DB::table('users')->where('uuid', $bulk->created_by_uuid)->value('name'),
            ] : null,
        ];
    }

    /** Every warehouse with its zones, aisles and racks, and how many locations are in each. */
    public static function tree(): array
    {
        $warehouses = Warehouses::query()->without(['place', 'sections', 'zones', 'docks'])->orderByDesc('is_default')->orderBy('name')->get();
        $uuids      = $warehouses->pluck('uuid');
        $zones      = WarehouseZone::whereIn('warehouse_uuid', $uuids)->orderBy('code')->orderBy('name')->get()->groupBy('warehouse_uuid');
        $places     = BinLocation::withOnly([])->whereIn('warehouse_uuid', $uuids)->orderBy('bin_number')->get(['uuid', 'warehouse_uuid', 'zone_uuid', 'bin_number', 'aisle_code', 'rack_code', 'level_code', 'retired_at'])->groupBy('warehouse_uuid');
        $loose      = DB::table('pallet_inventories')->whereIn('warehouse_uuid', $uuids)->whereNull('deleted_at')->whereNull('bin_location_uuid')->where('quantity', '>', 0)->groupBy('warehouse_uuid')->selectRaw('warehouse_uuid, sum(quantity) as units')->pluck('units', 'warehouse_uuid');
        $branch     = fn (Collection $here) => $here->map(fn ($location) => BinLocation::positionFor($location))->groupBy(fn ($at) => (string) $at['aisle'])
            ->map(fn ($inAisle, $aisle) => ['aisle' => (string) $aisle ?: null, 'count' => $inAisle->count(), 'racks' => $inAisle->groupBy(fn ($at) => (string) $at['rack'])->map(fn ($inRack, $rack) => ['rack' => (string) $rack, 'count' => $inRack->count()])->filter(fn ($row) => $row['rack'] !== '')->sortBy('rack', SORT_NATURAL)->values()->all()])
            ->sortBy('aisle', SORT_NATURAL)->values()->all();

        return ['warehouses' => $warehouses->map(function ($warehouse) use ($zones, $places, $loose, $branch) {
            $all  = $places[$warehouse->uuid] ?? collect();
            $live = $all->whereNull('retired_at');

            return [
                'uuid'  => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'code' => $warehouse->code, 'is_default' => (bool) $warehouse->is_default,
                'count' => $live->count(), 'retired' => $all->count() - $live->count(), 'unbinned' => (int) ($loose[$warehouse->uuid] ?? 0), 'no_zone' => $live->whereNull('zone_uuid')->count(),
                'zones' => ($zones[$warehouse->uuid] ?? collect())->map(function ($zone) use ($live, $branch) {
                    $here = $live->where('zone_uuid', $zone->uuid);

                    return ['uuid' => $zone->uuid, 'public_id' => $zone->public_id, 'code' => $zone->code, 'name' => $zone->name, 'type' => $zone->type, 'status' => $zone->status, 'count' => $here->count(), 'aisles' => $branch($here)];
                })->values()->all(),
            ];
        })->all()];
    }

    /** One warehouse's locations with everything the floor can be coloured by. */
    public static function floor(?string $id): array
    {
        $warehouse = self::warehouse($id);
        $locations = $warehouse ? self::view(self::query([], $warehouse), null)->orderBy('bin_number')->get() : collect();
        $picks     = DB::table('pallet_pick_list_items')->whereIn('bin_location_uuid', $locations->pluck('uuid'))->whereNull('deleted_at')->where('status', 'picked')->where('picked_at', '>=', now()->subDays(30))->groupBy('bin_location_uuid')->selectRaw('bin_location_uuid, count(*) as total')->pluck('total', 'bin_location_uuid');
        $counted   = self::countedAt($locations->pluck('uuid'));

        return [
            'warehouse'  => $warehouse ? ['uuid' => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name] : null,
            'zones'      => $warehouse ? WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->orderBy('code')->get()->map(fn ($zone) => ['uuid' => $zone->uuid, 'public_id' => $zone->public_id, 'code' => $zone->code, 'name' => $zone->name, 'type' => $zone->type, 'is_cold' => (bool) $zone->temperature_controlled, 'range' => is_array($zone->temperature_range) ? $zone->temperature_range : null])->all() : [],
            'locations'  => array_map(fn ($row) => ['picks' => (int) ($picks[$row['uuid']] ?? 0), 'last_counted_at' => $counted[$row['uuid']] ?? $row['last_counted_at']] + $row, self::rows($locations, $warehouse)),
            'every_days' => (int) PalletSettings::get('counts.every_days', 30),
            'unit'       => Locations::unit(),
        ];
    }

    private static function countedAt(Collection $uuids): Collection
    {
        return DB::table('pallet_cycle_count_items')->whereIn('bin_location_uuid', $uuids)->whereNull('deleted_at')->whereNotNull('counted_at')->groupBy('bin_location_uuid')->selectRaw('bin_location_uuid, max(counted_at) as at')->pluck('at', 'bin_location_uuid');
    }

    /* ── One location ───────────────────────────────────────────────────── */

    public static function location(BinLocation $location): array
    {
        $row     = self::rows(collect([$location]))[0];
        $stock   = Inventory::with(['batch'])->where('bin_location_uuid', $location->uuid)->where('quantity', '!=', 0)->orderByDesc('quantity')->get();
        $holds   = InventoryReservation::whereIn('inventory_uuid', $stock->pluck('uuid'))->where('status', 'active')->get();
        $weights = $stock->map(fn ($item) => Locations::kilos($item));
        $at      = BinLocation::positionFor($location);
        $beside  = $at['level'] ? BinLocation::withOnly([])->where('warehouse_uuid', $location->warehouse_uuid)->where('zone_uuid', $location->zone_uuid)->whereNull('retired_at')->where('aisle_code', $at['aisle'])->where('rack_code', $at['rack'])->where('level_code', $at['level'])->orderBy('bin_number')->pluck('uuid')->values() : collect();
        $over    = (float) $location->capacity > 0 ? max(0, $row['on_hand'] - (float) $location->capacity) : 0;

        return [
            'location'  => ['last_counted_at' => self::countedAt(collect([$location->uuid]))[$location->uuid] ?? $row['last_counted_at'], 'created_at' => $location->created_at?->toIso8601String()] + $row,
            'contents'  => $stock->map(fn ($item) => self::stock($item))->all(),
            'orders'    => $holds->pluck('sales_order_uuid')->filter()->unique()->count(),
            'bins'      => $beside->count() ? ['at' => ($beside->search($location->uuid) ?: 0) + 1, 'of' => $beside->count()] : null,
            'weight'    => ['now' => round($weights->filter()->sum(), 1), 'unknown' => $weights->filter(fn ($kilos) => $kilos === null)->count()],
            'when_full' => Locations::whenFull($location->warehouse),
            'mixing'    => data_get(Warehouses::settings($location->warehouse, 'rules'), 'capacity.mixed_products'),
            'unit'      => Locations::unit(),
            'near'      => $over > 0 ? Locations::suggest($location->warehouse_uuid, (int) ceil($over), $location, [], 2)->all() : [],
            'block'     => Locations::isBlocked($location) ? ['at' => $location->blocked_at->toIso8601String(), 'until' => $location->blocked_until?->toIso8601String(), 'reason' => $location->blocked_reason, 'note' => $location->blocked_note, 'by' => self::person($location->blocked_by_uuid)] : null,
            'retired'   => $location->retired_at ? ['at' => $location->retired_at->toIso8601String(), 'reason' => $location->retired_reason, 'by' => self::person($location->retired_by_uuid), 'keeps_code' => $location->keeps_code] : null,
            'movements' => self::movements($location, 6),
            'history'   => self::ledger($location)->count(),
            'activity'  => self::activity($location),
            'change'    => self::lastChange($location),
        ];
    }

    private static function person(?string $uuid): ?string
    {
        return $uuid ? DB::table('users')->where('uuid', $uuid)->value('name') : null;
    }

    private static function lastChange(BinLocation $location): ?array
    {
        $set = ChangeSet::where('company_uuid', session('company'))->where('type', 'like', 'location_%')->where('status', 'applied')->where('undo_until', '>', now())->where('rows', 'like', '%' . $location->uuid . '%')->latest('id')->first();

        return $set ? ['id' => $set->uuid, 'type' => $set->type, 'label' => $set->label, 'undo_until' => $set->undo_until->toIso8601String()] : null;
    }

    /** What people did to the location itself, newest first. */
    private static function activity(BinLocation $location): array
    {
        return DB::table('pallet_audits as a')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')->where('a.auditable_uuid', $location->uuid)->whereNull('a.deleted_at')->orderByDesc('a.id')->limit(12)
            ->get(['a.public_id as id', 'a.action', 'a.type', 'a.reason', 'a.old_values', 'a.new_values', 'a.created_at as at', 'u.name as by'])
            ->map(fn ($row) => ['before' => json_decode($row->old_values ?? 'null', true), 'after' => json_decode($row->new_values ?? 'null', true), 'at' => \Illuminate\Support\Carbon::parse($row->at)->toIso8601String()] + array_diff_key((array) $row, ['old_values' => 1, 'new_values' => 1]))->all();
    }

    public static function stock(Inventory $item): array
    {
        return [
            'uuid'         => $item->uuid,
            'public_id'    => $item->public_id,
            'product'      => $item->product?->name,
            'product_id'   => $item->product?->public_id,
            'product_uuid' => $item->product_uuid,
            'variant'      => $item->variant?->name,
            'sku'          => $item->variant?->sku ?: $item->product?->sku,
            'lot'          => $item->lot_number ?: $item->batch?->batch_number,
            'expiry'       => $item->expiry_date_at,
            'on_hand'      => (int) $item->quantity,
            'held'         => (int) $item->reserved_quantity,
            'free'         => (int) $item->available_quantity,
            'since'        => ($item->received_at ?? $item->created_at)?->toIso8601String(),
        ];
    }

    /** Ledger rows that happened here. Rows from before the ledger named a location are read through their stock row. */
    public static function ledger(BinLocation $location)
    {
        $rows = Inventory::withTrashed()->where('bin_location_uuid', $location->uuid)->pluck('uuid');

        return DB::table('pallet_stock_transactions as t')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.company_uuid', $location->company_uuid)->whereNull('t.deleted_at')->whereNotIn('t.transaction_type', ['reserved', 'released'])
            ->where(fn ($where) => $where->where('t.bin_location_uuid', $location->uuid)->orWhere(fn ($old) => $old->whereNull('t.bin_location_uuid')->whereIn('t.inventory_uuid', $rows)));
    }

    /** Movements with what the location held after each, worked back from what it holds now. */
    public static function movements(BinLocation $location, int $limit, int $offset = 0): array
    {
        $rows  = WarehouseTimeline::movements(self::ledger($location), $limit, $offset);
        $after = Locations::load($location->uuid);
        if ($offset > 0) {
            $after -= (int) WarehouseTimeline::movements(self::ledger($location), $offset)->sum('quantity');
        }
        $about = DB::table('pallet_stock_transactions as t')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->whereIn('t.public_id', $rows->pluck('id'))->get(['t.public_id as id', 'p.name', 'p.sku', 'p.public_id as product_id', 't.meta'])->keyBy('id');

        return $rows->map(function ($row) use (&$after, $about) {
            $here = $after;
            $after -= $row['quantity'];
            $meta = json_decode($about[$row['id']]->meta ?? 'null', true);

            return ['after' => $here, 'product' => $about[$row['id']]->name ?? null, 'sku' => $about[$row['id']]->sku ?? null, 'product_id' => $about[$row['id']]->product_id ?? null, 'from' => data_get($meta, 'from_location'), 'to' => data_get($meta, 'to_location')] + $row;
        })->all();
    }

    /* ── What follows stock that moves ──────────────────────────────────── */

    /** Reservations and open pick lines on these stock rows. */
    public static function follows(Collection $rows): array
    {
        $uuids = $rows->pluck('uuid');

        return [
            'reservations' => InventoryReservation::with(['salesOrder'])->whereIn('inventory_uuid', $uuids)->where('status', 'active')->get()->map(fn ($hold) => ['inventory' => $hold->inventory_uuid, 'order' => $hold->salesOrder?->order_number, 'order_id' => $hold->salesOrder?->public_id, 'quantity' => (int) $hold->quantity, 'product' => $hold->product?->name])->all(),
            'picks'        => PickListItem::with(['pickList.assignedTo', 'pickList.salesOrder', 'product'])->whereIn('inventory_uuid', $uuids)->where('status', 'pending')->whereHas('pickList', fn ($query) => $query->whereIn('status', Warehouses::OPEN_PICKING))->get()->map(fn ($item) => ['inventory' => $item->inventory_uuid] + self::pickLine($item))->all(),
        ];
    }

    /** An open pick line as a screen names it. */
    public static function pickLine(PickListItem $item): array
    {
        $list = $item->pickList;

        return [
            'id'         => $list?->public_id,
            'number'     => $list?->pick_list_number ?? $list?->public_id,
            'order'      => $list?->salesOrder?->order_number,
            'line'       => (int) $item->sequence_number,
            'product'    => $item->product?->name,
            'quantity'   => (int) $item->quantity_requested,
            'status'     => $list?->status,
            'picker'     => $list?->assignedTo?->name,
            'started_at' => $list?->started_at?->toIso8601String(),
        ];
    }

    /**
     * Where each stock row could go, by the warehouse's put-away rules, splitting what does
     * not fit in one location. `$rows` is `[{ inventory, quantity }]`.
     */
    public static function plan(BinLocation $from, array $rows): array
    {
        $room  = [];
        $lines = [];
        foreach ($rows as $row) {
            $stock = Inventory::where('bin_location_uuid', $from->uuid)->where(fn ($query) => $query->where('uuid', $row['inventory'])->orWhere('public_id', $row['inventory']))->first();
            $left  = min((int) ($row['quantity'] ?? 0), (int) $stock?->quantity);
            if (!$stock || $left <= 0) {
                continue;
            }
            foreach (StockMoves::suggest($stock, $left, 12)['others'] as $place) {
                if (!$place['usable'] || in_array($place['type'], Locations::PASSING)) {
                    continue;
                }
                $room[$place['uuid']] ??= (int) floor($place['free']);
                $take = min($left, $room[$place['uuid']]);
                if ($take > 0) {
                    $room[$place['uuid']] -= $take;
                    $left -= $take;
                    $lines[] = ['inventory' => $stock->uuid, 'quantity' => $take, 'to' => ['uuid' => $place['uuid'], 'name' => $place['name'], 'zone' => $place['zone']], 'why' => $place['why']];
                }
                if ($left === 0) {
                    break;
                }
            }
            if ($left > 0) {
                $lines[] = ['inventory' => $stock->uuid, 'quantity' => $left, 'to' => null, 'why' => null];
            }
        }

        return $lines;
    }

    /* ── One zone ───────────────────────────────────────────────────────── */

    public static function zone(WarehouseZone $zone): array
    {
        $warehouse = $zone->warehouse;
        $rows      = collect(self::rows(BinLocation::where('zone_uuid', $zone->uuid)->whereNull('retired_at')->orderBy('bin_number')->get(), $warehouse));
        $rules     = Warehouses::settings($warehouse, 'rules');
        $locations = $rows->pluck('uuid')->all();
        $types     = $rows->pluck('type')->unique()->all();
        $racks     = $rows->groupBy(fn ($row) => $row['rack'] ? implode('-', array_filter([$row['aisle'], $row['rack']])) : '')->map(fn ($here, $name) => [
            'name'       => (string) $name ?: null,
            'aisle'      => $here->first()['aisle'],
            'rack'       => $here->first()['rack'],
            'locations'  => $here->count(),
            'shelves'    => $here->pluck('shelf')->filter()->unique()->count(),
            'capacity'   => $here->sum('capacity'),
            'on_hand'    => $here->sum('on_hand'),
            'level'      => $here->sum('capacity') > 0 ? round($here->sum('on_hand') / $here->sum('capacity') * 100, 1) : null,
            'blocked'    => $here->whereIn('state', ['blocked', ...Locations::OUT_OF_USE])->pluck('name')->all(),
            'over'       => $here->where('state', 'over')->pluck('name')->all(),
            'empty'      => $here->where('state', 'empty')->pluck('name')->all(),
            'incomplete' => $here->where('state', 'incomplete')->pluck('name')->all(),
        ])->sortBy('name', SORT_NATURAL)->values();

        return [
            'zone' => [
                'uuid'                   => $zone->uuid, 'public_id' => $zone->public_id, 'name' => $zone->name, 'code' => $zone->code, 'type' => $zone->type, 'status' => $zone->status, 'capacity' => (float) $zone->capacity,
                'temperature_controlled' => (bool) $zone->temperature_controlled, 'temperature_range' => is_array($zone->temperature_range) ? $zone->temperature_range : null,
                'created_at'             => $zone->created_at?->toIso8601String(), 'warehouse' => ['uuid' => $warehouse?->uuid, 'public_id' => $warehouse?->public_id, 'name' => $warehouse?->name],
            ],
            'aisles'    => $rows->pluck('aisle')->filter()->unique()->values()->all(),
            'racks'     => $racks->all(),
            'locations' => $rows->count(),
            'capacity'  => $rows->sum('capacity'),
            'on_hand'   => $rows->sum('on_hand'),
            'skus'      => Inventory::whereIn('bin_location_uuid', $locations)->where('quantity', '>', 0)->distinct()->count('product_uuid'),
            'unit'      => Locations::unit(),
            'rules'     => [
                'rotation' => $rules['rotation']['first_out'],
                'own'      => data_get($warehouse?->meta, 'rules') !== null,
                'put_away' => $warehouse ? Warehouses::putAwayRules($warehouse->uuid)->values()->map(fn ($rule, $index) => ['number' => $index + 1, 'hits' => $rule->is_on && match ($rule->target_type) {
                    'zone'     => $rule->target_value === $zone->uuid,
                    'location' => in_array($rule->target_value, $locations),
                    'type'     => in_array($rule->target_value, $types),
                    default    => false,
                }])->where('hits', true)->pluck('number')->all() : [],
                'replenish_from' => $rows->contains('is_replenishable', true) && $warehouse ? WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->where('uuid', '!=', $zone->uuid)->where('type', 'bulk')->orderBy('code')->get()->map(fn ($bulk) => $bulk->code ?: $bulk->name)->all() : [],
                'every_days'     => (int) PalletSettings::get('counts.every_days', 30),
            ],
            'retired'     => BinLocation::where('zone_uuid', $zone->uuid)->whereNotNull('retired_at')->count(),
            'open_counts' => CycleCountItem::with('cycleCount')->whereIn('bin_location_uuid', $locations)->where('status', 'pending')->whereHas('cycleCount', fn ($query) => $query->whereIn('status', Warehouses::OPEN_COUNTS))->get()->map(fn ($item) => ['id' => $item->cycleCount->public_id, 'number' => $item->cycleCount->count_number])->unique('id')->values()->all(),
        ];
    }
}
