<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseAisle;
use Fleetbase\Pallet\Models\WarehouseBin;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseRack;
use Fleetbase\Pallet\Models\WarehouseSection;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WarehouseController extends PalletResourceController
{
    /**
     * The stock items count is requested per query path rather than declared on the
     * model. A model-level $withCount would apply to every Warehouse query including
     * the metrics GROUP BY aggregates, where Eloquent's added `table.*` breaks
     * only_full_group_by on MySQL.
     */
    public function onQueryRecord($query)
    {
        static::withStructureCounts($query);
    }

    /**
     * The document reads the same counts, and findRecordOrFail does not inherit
     * the listing callback.
     */
    public function onFindRecord($query)
    {
        static::withStructureCounts($query);
    }

    /**
     * What a warehouse row and its document header show: how much structure it has
     * (zones, locations, docks), how much stock (on hand, located in a location,
     * unbinned) and the zone capacity that utilisation is measured against. Each is a
     * correlated subquery so the list stays one query and nothing is grouped.
     */
    public static function withStructureCounts($query): void
    {
        $query->withCount(['inventories', 'zones', 'binLocations', 'docks']);

        $stock = fn (string $alias, string $condition = '') => $query->selectRaw(
            "(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.warehouse_uuid = pallet_warehouses.uuid and i.deleted_at is null {$condition}) as {$alias}"
        );

        $stock('on_hand');
        $stock('located', 'and i.bin_location_uuid is not null');
        $stock('unbinned', 'and i.bin_location_uuid is null and i.quantity > 0');
        $query->selectRaw('(select coalesce(sum(z.capacity), 0) from pallet_warehouse_zones z where z.warehouse_uuid = pallet_warehouses.uuid and z.deleted_at is null) as zone_capacity');
    }

    /**
     * The warehouse document's header and overview in one read: counts, zones with
     * their locations and stock, locations outside any zone, open work here and the
     * latest movements.
     *
     * GET warehouses/{id}/overview
     */
    public function overview(string $id)
    {
        $warehouse = $this->findWarehouse($id);
        $uuid      = $warehouse->uuid;

        $located = Inventory::where('warehouse_uuid', $uuid)->whereNotNull('bin_location_uuid')
            ->selectRaw('bin_location_uuid, sum(quantity) as quantity')->groupBy('bin_location_uuid')->pluck('quantity', 'bin_location_uuid');

        $locations = BinLocation::where('warehouse_uuid', $uuid)->orderBy('bin_number')->get(['uuid', 'public_id', 'zone_uuid', 'bin_number', 'capacity', 'status']);
        $zones     = WarehouseZone::where('warehouse_uuid', $uuid)->orderBy('name')->get(['uuid', 'public_id', 'name', 'code', 'type', 'status', 'capacity', 'temperature_controlled']);

        $zoneRows = $zones->map(function ($zone) use ($locations, $located) {
            $inZone = $locations->where('zone_uuid', $zone->uuid);
            $used   = $inZone->sum(fn ($location) => (int) ($located[$location->uuid] ?? 0));

            return [
                'uuid'                   => $zone->uuid,
                'public_id'              => $zone->public_id,
                'name'                   => $zone->name,
                'code'                   => $zone->code,
                'type'                   => $zone->type,
                'status'                 => $zone->status,
                'temperature_controlled' => (bool) $zone->temperature_controlled,
                'capacity'               => (float) $zone->capacity,
                'locations'              => $inZone->count(),
                'used'                   => $used,
            ];
        })->values();

        $stock = Inventory::where('warehouse_uuid', $uuid)->selectRaw(
            'coalesce(sum(quantity), 0) as on_hand, coalesce(sum(reserved_quantity), 0) as reserved, coalesce(sum(available_quantity), 0) as available, '
            . 'coalesce(sum(case when bin_location_uuid is null then quantity else 0 end), 0) as unbinned'
        )->first();

        // Reservations hold against a stock row; a hold the row does not carry yet
        // (reserved_quantity was never written) still counts here.
        $held = (int) InventoryReservation::where('warehouse_uuid', $uuid)->whereIn('status', ['active', 'reserved', 'pending'])->sum('quantity');

        $incoming = (int) PurchaseOrderItem::whereIn('purchase_order_uuid', PurchaseOrder::where('warehouse_uuid', $uuid)->whereIn('status', self::OPEN_PURCHASE)->select('uuid'))
            ->selectRaw('coalesce(sum(greatest(quantity - coalesce(quantity_received, 0), 0)), 0) as outstanding')->value('outstanding');

        $zoneCapacity = (float) $zones->sum('capacity');
        $usedTotal    = (int) $zoneRows->sum('used');

        return response()->json([
            'counts' => [
                'on_hand'       => (int) $stock->on_hand,
                'reserved'      => max((int) $stock->reserved, $held),
                'reserved_rows' => (int) $stock->reserved,
                'available'     => (int) $stock->available,
                'unbinned'      => (int) $stock->unbinned,
                'incoming'      => $incoming,
                'zones'         => $zones->count(),
                'locations'     => $locations->count(),
                'docks'         => WarehouseDock::where('warehouse_uuid', $uuid)->count(),
                'zone_capacity' => $zoneCapacity,
                'used'          => $usedTotal,
                'utilization'   => $zoneCapacity > 0 ? round($usedTotal / $zoneCapacity * 100, 1) : null,
            ],
            'zones'     => $zoneRows,
            'no_zone'   => $locations->whereNull('zone_uuid')->map(fn ($location) => [
                'uuid'       => $location->uuid,
                'public_id'  => $location->public_id,
                'bin_number' => $location->bin_number,
                'capacity'   => (float) $location->capacity,
                'quantity'   => (int) ($located[$location->uuid] ?? 0),
            ])->values(),
            'work'     => $this->openWork($uuid),
            'activity' => StockTransaction::with(['product:uuid,name,sku'])
                ->where(fn ($where) => $where->where('destination_uuid', $uuid)->orWhere('meta->warehouse_uuid', $uuid))
                // holds move availability, not stock; they are on the reservations list
                ->whereNotIn('transaction_type', ['reserved', 'released'])
                ->latest('created_at')->limit(8)->get()
                ->map(fn ($movement) => [
                    'uuid'     => $movement->uuid,
                    'type'     => $movement->transaction_type,
                    'quantity' => (int) $movement->quantity,
                    'product'  => $movement->product?->name,
                    'sku'      => $movement->product?->sku,
                    'at'       => $movement->created_at,
                ]),
        ]);
    }

    private const OPEN_PURCHASE = ['pending', 'approved', 'ordered', 'sent', 'partial', 'partially_received'];
    private const OPEN_SALES    = ['pending', 'confirmed', 'processing', 'partial', 'partially_fulfilled', 'allocated'];
    private const OPEN_PICKING  = ['pending', 'released', 'assigned', 'in_progress'];
    private const OPEN_COUNTS   = ['pending', 'scheduled', 'in_progress', 'counted', 'review'];
    private const OPEN_TRANSFER = ['requested', 'pending', 'approved', 'in_transit', 'shipped'];

    /**
     * What is waiting at this warehouse, by kind: the count, the first record and
     * whether any of it is unassigned.
     */
    private function openWork(string $uuid): array
    {
        $kind = function ($query, string $numberColumn) {
            $records = (clone $query)->latest('created_at')->limit(3)->get();

            return [
                'count'   => (clone $query)->count(),
                'records' => $records->map(fn ($record) => [
                    'id'     => $record->public_id,
                    'number' => $record->{$numberColumn} ?? $record->public_id,
                    'status' => $record->status,
                ])->values(),
            ];
        };

        $picking               = PickList::where('warehouse_uuid', $uuid)->whereIn('status', self::OPEN_PICKING);
        $work                  = [
            'receiving'  => $kind(PurchaseOrder::where('warehouse_uuid', $uuid)->whereIn('status', self::OPEN_PURCHASE), 'order_number'),
            'picking'    => $kind($picking, 'pick_list_number'),
            'fulfilment' => $kind(SalesOrder::where('warehouse_uuid', $uuid)->whereIn('status', self::OPEN_SALES), 'order_number'),
            'counting'   => $kind(CycleCount::where('warehouse_uuid', $uuid)->whereIn('status', self::OPEN_COUNTS), 'count_number'),
            'transfers'  => $kind(StockTransfer::where(fn ($where) => $where->where('from_warehouse_uuid', $uuid)->orWhere('to_warehouse_uuid', $uuid))->whereIn('status', self::OPEN_TRANSFER), 'transfer_number'),
        ];
        $work['picking']['unassigned'] = (clone $picking)->whereNull('assigned_to_uuid')->count();

        return $work;
    }

    /**
     * The warehouse as a tree: zone → aisle → rack → location, the locations in no
     * zone, and the stock in no location. Aisle, rack and level come from the stored
     * attributes, or are read from a name shaped like A-01-02 and flagged as read.
     *
     * GET warehouses/{id}/tree
     */
    public function tree(string $id)
    {
        $warehouse = $this->findWarehouse($id);
        $uuid      = $warehouse->uuid;

        $located = Inventory::where('warehouse_uuid', $uuid)->whereNotNull('bin_location_uuid')
            ->selectRaw('bin_location_uuid, sum(quantity) as quantity, count(*) as rows_count')->groupBy('bin_location_uuid')->get()->keyBy('bin_location_uuid');

        $locations = BinLocation::where('warehouse_uuid', $uuid)->orderBy('bin_number')->get()->map(function ($location) use ($located) {
            $position = BinLocation::positionFor($location);

            return [
                'uuid'          => $location->uuid,
                'public_id'     => $location->public_id,
                'zone_uuid'     => $location->zone_uuid,
                'bin_number'    => $location->bin_number,
                'barcode'       => $location->barcode,
                'type'          => $location->type,
                'status'        => $location->status,
                'capacity'      => (float) $location->capacity,
                'is_pickable'   => (bool) $location->is_pickable,
                'priority'      => $location->priority,
                'aisle'         => $position['aisle'],
                'rack'          => $position['rack'],
                'level'         => $position['level'],
                'position_read' => $position['read'],
                'quantity'      => (int) ($located[$location->uuid]->quantity ?? 0),
                'stock_rows'    => (int) ($located[$location->uuid]->rows_count ?? 0),
            ];
        });

        $zones = WarehouseZone::where('warehouse_uuid', $uuid)->orderBy('name')->get()->map(fn ($zone) => [
            'uuid'        => $zone->uuid,
            'public_id'   => $zone->public_id,
            'name'        => $zone->name,
            'code'        => $zone->code,
            'type'        => $zone->type,
            'capacity'    => (float) $zone->capacity,
            'aisle_order' => data_get($zone->meta, 'aisle_order', []),
        ]);

        $unbinned = Inventory::with(['product:uuid,public_id,name,sku', 'batch:uuid,batch_number'])
            ->where('warehouse_uuid', $uuid)->whereNull('bin_location_uuid')->where('quantity', '>', 0)->get()
            ->map(fn ($row) => [
                'uuid'       => $row->uuid,
                'public_id'  => $row->public_id,
                'product'    => $row->product?->name,
                'product_id' => $row->product?->public_id,
                'sku'        => $row->product?->sku,
                'lot'        => $row->batch?->batch_number ?? $row->lot_number,
                'quantity'   => (int) $row->quantity,
            ]);

        return response()->json(['zones' => $zones, 'locations' => $locations->values(), 'unbinned' => $unbinned->values()]);
    }

    /**
     * Create locations from a pattern: aisles × racks × levels, named by a template
     * with {aisle} {rack} {level}. Names that exist are skipped, or placed in the zone
     * when they have none and `assign_existing` is set; nothing else about an existing
     * location changes. A name that exists in another zone is reported as a clash and
     * stops the request before anything is written. `dry_run` returns the plan only.
     *
     * POST warehouses/{id}/locations/bulk
     */
    public function bulkLocations(Request $request, string $id)
    {
        $warehouse = $this->findWarehouse($id);
        $zoneUuid  = $request->input('zone');
        $zone      = $zoneUuid ? WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->where(fn ($where) => $where->where('uuid', $zoneUuid)->orWhere('public_id', $zoneUuid))->first() : null;
        if ($zoneUuid && !$zone) {
            return response()->error('That zone is not in this warehouse.', 422);
        }

        $aisles = BinLocation::expandRange((string) $request->input('aisles', 'A'));
        $racks  = BinLocation::expandRange((string) $request->input('racks', '01'));
        $levels = BinLocation::expandRange((string) $request->input('levels', '01'));
        $total  = count($aisles) * count($racks) * count($levels);
        if ($total === 0) {
            return response()->error('Give at least one aisle, rack and level.', 422);
        }
        if ($total > 2000) {
            return response()->error("{$total} locations is more than one request creates (2000).", 422);
        }

        $template = (string) $request->input('pattern', '{aisle}-{rack}-{level}');
        $existing = BinLocation::where('warehouse_uuid', $warehouse->uuid)->get(['uuid', 'bin_number', 'zone_uuid'])->keyBy(fn ($location) => strtoupper((string) $location->bin_number));
        $assign   = $request->boolean('assign_existing');

        $plan = [];
        foreach ($aisles as $aisle) {
            foreach ($racks as $rack) {
                foreach ($levels as $level) {
                    $name  = strtr($template, ['{aisle}' => $aisle, '{rack}' => $rack, '{level}' => $level]);
                    $found = $existing[strtoupper($name)] ?? null;
                    $state = 'new';
                    if ($found) {
                        $state = match (true) {
                            $found->zone_uuid === null                          => $assign && $zone ? 'assign' : 'skip',
                            $zone !== null && $found->zone_uuid !== $zone->uuid => 'clash',
                            default                                             => 'skip',
                        };
                    }
                    $plan[] = ['name' => $name, 'aisle' => $aisle, 'rack' => $rack, 'level' => $level, 'state' => $state, 'uuid' => $found?->uuid];
                }
            }
        }

        $summary = collect($plan)->countBy('state')->all() + ['new' => 0, 'assign' => 0, 'skip' => 0, 'clash' => 0];
        if ($request->boolean('dry_run') || $summary['clash'] > 0) {
            return response()->json(['dry_run' => true, 'summary' => $summary, 'locations' => $plan], $summary['clash'] > 0 && !$request->boolean('dry_run') ? 422 : 200);
        }

        $type        = $request->input('type', 'storage');
        $capacity    = (float) $request->input('capacity', 0);
        $barcode     = $request->input('barcode_template');
        $isPickable  = $request->has('is_pickable') ? $request->boolean('is_pickable') : true;

        DB::transaction(function () use ($plan, $warehouse, $zone, $type, $capacity, $barcode, $isPickable) {
            foreach ($plan as $row) {
                if ($row['state'] === 'assign') {
                    BinLocation::where('uuid', $row['uuid'])->update(['zone_uuid' => $zone->uuid]);
                    continue;
                }
                if ($row['state'] !== 'new') {
                    continue;
                }
                BinLocation::create([
                    'company_uuid'   => session('company'),
                    'warehouse_uuid' => $warehouse->uuid,
                    'zone_uuid'      => $zone?->uuid,
                    'bin_number'     => $row['name'],
                    'aisle_code'     => $row['aisle'],
                    'rack_code'      => $row['rack'],
                    'level_code'     => $row['level'],
                    'barcode'        => $barcode ? strtr($barcode, ['{name}' => $row['name'], '{aisle}' => $row['aisle'], '{rack}' => $row['rack'], '{level}' => $row['level']]) : $row['name'],
                    'type'           => $type,
                    'status'         => 'active',
                    'capacity'       => $capacity,
                    'is_pickable'    => $isPickable,
                ]);
            }
        });

        return response()->json(['dry_run' => false, 'summary' => $summary, 'locations' => $plan]);
    }

    /**
     * The warehouse's docks. Docks had a model but no route, so the old panel's
     * warehouse-docks request answered 404.
     *
     * GET|POST warehouses/{id}/docks, PATCH|DELETE warehouses/{id}/docks/{dock}
     */
    public function docks(string $id)
    {
        $warehouse = $this->findWarehouse($id);

        return response()->json(['docks' => WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->orderBy('dock_number')->get()->map(fn ($dock) => $this->dockPayload($dock))]);
    }

    public function createDock(Request $request, string $id)
    {
        $warehouse = $this->findWarehouse($id);
        $number    = trim((string) $request->input('dock_number'));
        if ($number === '') {
            return response()->error('A dock needs a number.', 422);
        }
        if (WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->where('dock_number', $number)->exists()) {
            return response()->error("Dock {$number} already exists at {$warehouse->name}.", 422);
        }

        $dock = WarehouseDock::create([
            'company_uuid'    => session('company'),
            'created_by_uuid' => session('user'),
            'warehouse_uuid'  => $warehouse->uuid,
            'dock_number'     => $number,
            'direction'       => $request->input('direction', 'inbound'),
            'type'            => $request->input('type', 'standard'),
            'capacity'        => $request->input('capacity'),
            'status'          => $request->input('status', 'available'),
            'meta'            => array_filter(['zone_uuid' => $request->input('zone_uuid'), 'hours' => $request->input('hours')], fn ($value) => $value !== null && $value !== ''),
        ]);

        return response()->json(['dock' => $this->dockPayload($dock)]);
    }

    public function updateDock(Request $request, string $id, string $dockId)
    {
        $warehouse = $this->findWarehouse($id);
        $dock      = WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->where(fn ($where) => $where->where('uuid', $dockId)->orWhere('public_id', $dockId))->firstOrFail();
        $dock->fill($request->only(['dock_number', 'direction', 'type', 'capacity', 'status']));
        if ($request->hasAny(['zone_uuid', 'hours'])) {
            $dock->meta = array_merge((array) $dock->meta, $request->only(['zone_uuid', 'hours']));
        }
        $dock->save();

        return response()->json(['dock' => $this->dockPayload($dock)]);
    }

    public function deleteDock(string $id, string $dockId)
    {
        $warehouse = $this->findWarehouse($id);
        WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->where(fn ($where) => $where->where('uuid', $dockId)->orWhere('public_id', $dockId))->firstOrFail()->delete();

        return response()->json(['status' => 'ok']);
    }

    private function dockPayload(WarehouseDock $dock): array
    {
        return [
            'id'          => $dock->public_id,
            'uuid'        => $dock->uuid,
            'dock_number' => $dock->dock_number,
            'direction'   => $dock->direction,
            'type'        => $dock->type,
            'capacity'    => $dock->capacity,
            'status'      => $dock->status,
            'zone_uuid'   => data_get($dock->meta, 'zone_uuid'),
            'hours'       => data_get($dock->meta, 'hours'),
        ];
    }

    /**
     * Two warehouses with one code make a scan or an import ambiguous, so a code is
     * unique within the company. Names the warehouse that has it.
     */
    private function codeClash(Request $request, ?string $id = null): ?string
    {
        $code = trim((string) $request->input('warehouse.code'));
        if ($code === '') {
            return null;
        }
        $other = Warehouse::where('company_uuid', session('company'))->where('code', $code)
            ->when($id, fn ($query) => $query->where('uuid', '!=', $id)->where('public_id', '!=', $id))->first(['name']);

        return $other ? "The code {$code} is already used by {$other->name}." : null;
    }

    /**
     * One default warehouse per company: making this one the default clears the flag
     * everywhere else, so "default" always names exactly one place.
     */
    private function keepDefaultExclusive(Warehouse $warehouse): void
    {
        if ($warehouse->is_default) {
            Warehouse::where('company_uuid', $warehouse->company_uuid)->where('uuid', '!=', $warehouse->uuid)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    private function findWarehouse(string $id): Warehouse
    {
        return Warehouse::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'warehouse';

    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
            if ($clash = $this->codeClash($request)) {
                return response()->error($clash, 422);
            }
            $record = $this->model->createRecordFromRequest($request, function ($request, &$input) {
                // Build place data from address fields and create a linked Place
                $placeData = $request->input('warehouse.place', []);
                if (empty($placeData)) {
                    $placeData = array_filter([
                        'name'         => $request->input('warehouse.name'),
                        'street1'      => $request->input('warehouse.street1'),
                        'street2'      => $request->input('warehouse.street2'),
                        'city'         => $request->input('warehouse.city'),
                        'province'     => $request->input('warehouse.province'),
                        'postal_code'  => $request->input('warehouse.postal_code'),
                        'country'      => $request->input('warehouse.country'),
                        'neighborhood' => $request->input('warehouse.neighborhood'),
                        'district'     => $request->input('warehouse.district'),
                        'building'     => $request->input('warehouse.building'),
                        'is_3pl'       => $request->input('warehouse.is_3pl'),
                        'location'     => $request->input('warehouse.location'),
                    ]);
                }
                // `name` is always present, so array_filter never leaves $placeData
                // empty and a Place was created even when no address was entered.
                // Utils::getAddressStringForPlace lists `name` first among the address
                // parts and uppercases each one, so the warehouses list rendered its
                // own name, shouted, in the ADDRESS column. Only create a place when
                // something that is actually an address was supplied.
                $hasAddress = (bool) array_diff_key($placeData, ['name' => null, 'is_3pl' => null]);

                if ($hasAddress) {
                    // places.location is NOT NULL with no default, and array_filter
                    // strips a null location — supply the Fleetbase default point
                    $placeData['location'] = $placeData['location'] ?? new SpatialPoint(0, 0);
                    $place                 = Place::create(array_merge($placeData, [
                        'company_uuid'    => session('company'),
                        'created_by_uuid' => session('user'),
                        'type'            => 'pallet-warehouse',
                    ]));

                    // Pallet added is_3pl to `places`, but the upstream Place model
                    // does not list it as fillable, so Place::create() silently drops
                    // it. Set it after the fact rather than mass-assigning it.
                    if (array_key_exists('is_3pl', $placeData)) {
                        $place->is_3pl = (bool) $placeData['is_3pl'];
                        $place->save();
                    }

                    $input['place_uuid'] = $place->uuid;
                }
            }, function ($request, $warehouse) {
                $this->keepDefaultExclusive($warehouse);

                $docks = $request->inputArray('warehouse.docks', []);
                foreach ($docks as $dock) {
                    WarehouseDock::create(array_merge($dock, [
                        'warehouse_uuid'  => $warehouse->uuid,
                        'company_uuid'    => session('company'),
                        'created_by_uuid' => session('user'),
                    ]));
                }

                $sections = $request->inputArray('warehouse.sections', []);
                foreach ($sections as $section) {
                    $createdSection = WarehouseSection::create(array_merge($section, [
                        'warehouse_uuid'  => $warehouse->uuid,
                        'company_uuid'    => session('company'),
                        'created_by_uuid' => session('user'),
                    ]));

                    $aisles = data_get($section, 'aisles', []);
                    foreach ($aisles as $aisle) {
                        $createdAisle = WarehouseAisle::create(array_merge($aisle, [
                            'section_uuid'    => $createdSection->uuid,
                            'company_uuid'    => session('company'),
                            'created_by_uuid' => session('user'),
                        ]));

                        $racks = data_get($aisle, 'racks', []);
                        foreach ($racks as $rack) {
                            $createdRack = WarehouseRack::create(array_merge($rack, [
                                'aisle_uuid'      => $createdAisle->uuid,
                                'company_uuid'    => session('company'),
                                'created_by_uuid' => session('user'),
                            ]));

                            $bins = data_get($rack, 'bins', []);
                            foreach ($bins as $bin) {
                                WarehouseBin::create(array_merge($bin, [
                                    'rack_uuid'       => $createdRack->uuid,
                                    'company_uuid'    => session('company'),
                                    'created_by_uuid' => session('user'),
                                ]));
                            }
                        }
                    }
                }
            });

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);

                return new $this->resource($record);
            }

            return new $this->resource($record);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    public function updateRecord(Request $request, string $id)
    {
        try {
            $this->validateRequest($request);
            if ($clash = $this->codeClash($request, $id)) {
                return response()->error($clash, 422);
            }
            $record = $this->model->updateRecordFromRequest($request, $id, function ($request, &$input, $warehouse) {
                // Update or create the linked Place
                $placeData = $request->input('warehouse.place', []);
                if (empty($placeData)) {
                    $placeData = array_filter([
                        'name'         => $request->input('warehouse.name'),
                        'street1'      => $request->input('warehouse.street1'),
                        'street2'      => $request->input('warehouse.street2'),
                        'city'         => $request->input('warehouse.city'),
                        'province'     => $request->input('warehouse.province'),
                        'postal_code'  => $request->input('warehouse.postal_code'),
                        'country'      => $request->input('warehouse.country'),
                        'neighborhood' => $request->input('warehouse.neighborhood'),
                        'district'     => $request->input('warehouse.district'),
                        'building'     => $request->input('warehouse.building'),
                        'is_3pl'       => $request->input('warehouse.is_3pl'),
                        'location'     => $request->input('warehouse.location'),
                    ]);
                }
                // Same guard as createRecord: a name on its own is not an address.
                // An existing place still gets its name kept in step.
                $hasAddress = (bool) array_diff_key($placeData, ['name' => null, 'is_3pl' => null]);

                if ($warehouse->place_uuid) {
                    Place::where('uuid', $warehouse->place_uuid)->update($placeData);
                } elseif ($hasAddress) {
                    // see createRecord: location is NOT NULL with no default
                    $placeData['location'] = $placeData['location'] ?? new SpatialPoint(0, 0);
                    $place                 = Place::create(array_merge($placeData, [
                        'company_uuid'    => session('company'),
                        'created_by_uuid' => session('user'),
                        'type'            => 'pallet-warehouse',
                    ]));

                    // Pallet added is_3pl to `places`, but the upstream Place model
                    // does not list it as fillable, so Place::create() silently drops
                    // it. Set it after the fact rather than mass-assigning it.
                    if (array_key_exists('is_3pl', $placeData)) {
                        $place->is_3pl = (bool) $placeData['is_3pl'];
                        $place->save();
                    }

                    $input['place_uuid'] = $place->uuid;
                }
            }, function ($request, $warehouse) {
                $this->keepDefaultExclusive($warehouse);

                $docks = $request->inputArray('warehouse.docks', []);
                foreach ($docks as $dock) {
                    WarehouseDock::updateOrCreate(
                        ['uuid' => data_get($dock, 'uuid')],
                        array_merge($dock, ['warehouse_uuid' => $warehouse->uuid, 'company_uuid' => session('company'), 'created_by_uuid' => session('user')])
                    );
                }

                $sections = $request->inputArray('warehouse.sections', []);
                foreach ($sections as $section) {
                    WarehouseSection::updateOrCreate(
                        ['uuid' => data_get($section, 'uuid')],
                        array_merge($section, ['warehouse_uuid' => $warehouse->uuid, 'company_uuid' => session('company'), 'created_by_uuid' => session('user')])
                    );

                    $aisles = data_get($section, 'aisles', []);
                    foreach ($aisles as $aisle) {
                        WarehouseAisle::updateOrCreate(
                            ['uuid' => data_get($aisle, 'uuid')],
                            array_merge($aisle, ['section_uuid' => data_get($section, 'uuid'), 'company_uuid' => session('company'), 'created_by_uuid' => session('user')])
                        );

                        $racks = data_get($aisle, 'racks', []);
                        foreach ($racks as $rack) {
                            WarehouseRack::updateOrCreate(
                                ['uuid' => data_get($rack, 'uuid')],
                                array_merge($rack, ['aisle_uuid' => data_get($aisle, 'uuid'), 'company_uuid' => session('company'), 'created_by_uuid' => session('user')])
                            );

                            $bins = data_get($rack, 'bins', []);
                            foreach ($bins as $bin) {
                                WarehouseBin::updateOrCreate(
                                    ['uuid' => data_get($bin, 'uuid')],
                                    array_merge($bin, ['rack_uuid' => data_get($rack, 'uuid'), 'company_uuid' => session('company'), 'created_by_uuid' => session('user')])
                                );
                            }
                        }
                    }
                }
            });

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);

                return new $this->resource($record);
            }

            return new $this->resource($record);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }
}
