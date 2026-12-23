<?php

use Fleetbase\Pallet\Http\Controllers\LocationFlowController;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\LocationChanges;
use Fleetbase\Pallet\Support\Locations;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/*
 * The zones and locations window and its six flows: create in bulk, capacity, block, move
 * out, retire and restore. What each refuses, what follows the stock, and that all undo.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6)]);
    $this->zone      = WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'name' => 'Pick face', 'code' => 'PICK-A', 'type' => 'pick', 'status' => 'active']);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket ' . Str::random(4), 'sku' => 'S-' . Str::random(8)]);
    $this->bin       = fn (string $name, array $more = []) => BinLocation::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'zone_uuid' => $this->zone->uuid, 'bin_number' => $name, 'barcode' => $name, 'type' => 'pick', 'status' => 'active', 'capacity' => 120, 'is_pickable' => true]);
    $this->stock     = fn (Product $product, int $units, BinLocation $bin) => Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => $bin->uuid, 'zone_uuid' => $bin->zone_uuid, 'quantity' => $units, 'status' => 'active']);
    $this->hold      = function (Inventory $row, int $units) {
        $order = SalesOrder::create(['company_uuid' => $this->company, 'status' => 'confirmed']);
        $row->fresh()->reserve($units);

        return InventoryReservation::create(['company_uuid' => $this->company, 'inventory_uuid' => $row->uuid, 'product_uuid' => $row->product_uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'sales_order_uuid' => $order->uuid, 'quantity' => $units, 'status' => 'active', 'reserved_at' => now()]);
    };
    $this->call = function (string $action, array $input = [], ...$ids) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));
        $flow     = new LocationFlowController();
        $method   = new ReflectionMethod($flow, $action);
        $response = $flow->$action(...($method->getNumberOfParameters() > count($ids) ? [$request, ...$ids] : $ids));

        return $response->getData(true);
    };
    $this->undo = fn (array $told) => ChangeSet::where('company_uuid', $this->company)->where(fn ($query) => $query->where('uuid', $told['id'])->orWhere('public_id', $told['id']))->firstOrFail()->undo();
});

test('a bulk-create names every location first, moves in what exists and is undone as one', function () {
    $old   = WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'name' => 'Dock', 'code' => 'RCV', 'type' => 'receiving', 'status' => 'active']);
    $there = ($this->bin)('A-01-01', ['zone_uuid' => $old->uuid]);
    $row   = ($this->stock)(($this->product)(), 14, $there);
    $input = ['warehouse' => $this->warehouse->uuid, 'zone' => $this->zone->uuid, 'pattern' => '{aisle}-{rack}-{shelf}', 'aisles' => 'A', 'racks' => '01-02', 'shelves' => '01-03', 'defaults' => ['type' => 'pick', 'capacity' => 120, 'is_pickable' => true], 'priority_by' => 'shelf'];

    $preview = ($this->call)('bulk', $input + ['dry_run' => true]);
    expect($preview['summary'])->toMatchArray(['new' => 5, 'move' => 1, 'clash' => 0])
        ->and($preview['empties'][0]['zone'])->toBe('RCV')
        ->and(BinLocation::where('warehouse_uuid', $this->warehouse->uuid)->count())->toBe(1);
    expect(($this->call)('bulk', $input + ['dry_run' => true, 'skip' => [$there->uuid]])['summary'])->toMatchArray(['new' => 5, 'skip' => 1]);

    $made = ($this->call)('bulk', $input);
    expect($made)->toMatchArray(['created' => 5, 'moved' => 1])
        ->and($there->fresh()->zone_uuid)->toBe($this->zone->uuid)
        ->and($row->fresh()->zone_uuid)->toBe($this->zone->uuid)
        ->and((int) BinLocation::where('bin_number', 'A-02-03')->where('warehouse_uuid', $this->warehouse->uuid)->first()->priority)->toBe(3);
    expect(($this->call)('bulk', $input)['errors'][0])->toContain('exist already');

    $undone = ($this->undo)($made['change_set']);
    expect($undone)->toMatchArray(['undone' => 6, 'kept' => []])
        ->and($there->fresh()->zone_uuid)->toBe($old->uuid)
        ->and(BinLocation::where('warehouse_uuid', $this->warehouse->uuid)->count())->toBe(1);
});

test('a pattern that cannot tell its locations apart is refused', function () {
    $input = ['warehouse' => $this->warehouse->uuid, 'zone' => $this->zone->uuid, 'pattern' => '{aisle}-{rack}', 'aisles' => 'A', 'racks' => '01', 'shelves' => '01-02'];
    expect(($this->call)('bulk', $input)['errors'][0])->toContain('{shelf}');
});

test('capacity never goes below what is there, and a refusal changes none of them', function () {
    $full  = ($this->bin)('A-01-01');
    $other = ($this->bin)('A-01-02');
    ($this->stock)(($this->product)(), 132, $full);

    expect(($this->call)('capacity', ['rows' => [['id' => $other->uuid, 'capacity' => 90], ['id' => $full->uuid, 'capacity' => 100]]])['errors'][0])->toContain('A-01-01 holds 132');
    expect((float) $other->fresh()->capacity)->toBe(120.0);

    $saved = ($this->call)('capacity', ['rows' => [['id' => $other->uuid, 'capacity' => 90, 'max_weight' => 400], ['id' => $full->public_id, 'capacity' => 130]]]);
    expect($saved['changed'])->toBe(2)->and((float) $full->fresh()->capacity)->toBe(130.0);
    ($this->undo)($saved['change_set']);
    expect((float) $other->fresh()->capacity)->toBe(120.0)->and($other->fresh()->max_weight)->toBeNull();
});

test('a block stops what it says and sends the reservations to other stock', function () {
    $product = ($this->product)();
    $blocked = ($this->bin)('A-01-01');
    $spare   = ($this->bin)('A-01-02');
    $row     = ($this->stock)($product, 20, $blocked);
    $there   = ($this->stock)($product, 8, $spare);
    $hold    = ($this->hold)($row, 10);

    $input = ['ids' => [$blocked->uuid], 'reason' => 'Damaged', 'stops' => ['putaway', 'picking']];
    $dry   = ($this->call)('block', $input + ['dry_run' => true]);
    expect($dry['effects']['holds'][0])->toMatchArray(['quantity' => 10, 'stays' => 2])
        ->and($hold->fresh()->quantity)->toEqual(10);

    $done = ($this->call)('block', $input);
    expect($done['errors'] ?? null)->toBeNull();
    expect(Locations::stop($blocked->fresh(), 'picking'))->toContain('blocked')
        ->and(Locations::stop($blocked->fresh(), 'counting'))->toBeNull()
        ->and($there->fresh()->reserved_quantity)->toEqual(8)
        ->and($row->fresh()->reserved_quantity)->toEqual(2)
        ->and(Locations::allowing(Inventory::where('product_uuid', $product->uuid), 'picking')->pluck('uuid')->all())->toBe([$there->uuid]);
    expect(($this->call)('table', ['warehouse' => $this->warehouse->uuid, 'view' => 'blocked'])['data'])->toHaveCount(1);

    ($this->undo)($done['change_set']);
    expect(Locations::stop($blocked->fresh(), 'picking'))->toBeNull();
});

test('unblocking with a count keeps picking stopped until the count is approved', function () {
    $bin = ($this->bin)('A-01-01');
    ($this->stock)(($this->product)(), 20, $bin);
    ($this->call)('block', ['ids' => [$bin->uuid], 'reason' => 'Damaged', 'stops' => Locations::STOPS]);
    $done = ($this->call)('unblock', ['ids' => [$bin->uuid], 'count_first' => true]);
    expect($done['counts'])->toHaveCount(1)
        ->and(Locations::stop($bin->fresh(), 'putaway'))->toBeNull()
        ->and(Locations::stop($bin->fresh(), 'picking'))->toContain('count');
    LocationChanges::counted(CycleCount::where('public_id', $done['counts'][0]['id'])->first());
    expect(Locations::stop($bin->fresh(), 'picking'))->toBeNull();
});

test('moving a location empty takes reservations and pick lines along, retires it, and undoes both', function () {
    $product = ($this->product)();
    $from    = ($this->bin)('A-01-01');
    $to      = ($this->bin)('A-01-02');
    $row     = ($this->stock)($product, 20, $from);
    $hold    = ($this->hold)($row, 6);
    $list    = PickList::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'sales_order_uuid' => $hold->sales_order_uuid, 'status' => 'assigned']);
    $line    = PickListItem::create(['company_uuid' => $this->company, 'pick_list_uuid' => $list->uuid, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'bin_location_uuid' => $from->uuid, 'quantity_requested' => 6, 'status' => 'pending']);
    $input   = ['rows' => [['inventory' => $row->uuid, 'to' => $to->uuid, 'quantity' => 20]], 'move_reservations' => true, 'finish' => ['action' => 'retire', 'reason' => 'Rack removed']];

    $plan = ($this->call)('plan', ['rows' => [['inventory' => $row->uuid, 'quantity' => 20]]], $from->uuid);
    expect($plan['lines'][0]['to']['name'])->toBe('A-01-02');
    $dry = ($this->call)('move', $input + ['dry_run' => true], $from->uuid);
    expect($dry['follows']['reservations'])->toHaveCount(1)->and($dry['follows']['picks'])->toHaveCount(1)->and(Locations::load($from->uuid))->toBe(20);

    $done = ($this->call)('move', $input, $from->uuid);
    expect($done)->not->toHaveKey('errors');
    expect(Locations::load($from->uuid))->toBe(0)->and(Locations::load($to->uuid))->toBe(20)
        ->and($from->fresh()->retired_at)->not->toBeNull()
        ->and($line->fresh()->bin_location_uuid)->toBe($to->uuid)
        ->and(StockTransaction::where('product_uuid', $product->uuid)->whereNotNull('pair_uuid')->count())->toBe(2);
    $seen = ($this->call)('location', [], $to->uuid);
    expect($seen['movements'][0])->toMatchArray(['quantity' => 20, 'after' => 20]);

    ($this->undo)($done['change_set']);
    expect(Locations::load($from->uuid))->toBe(20)->and($from->fresh()->retired_at)->toBeNull();
});

test('rows going to one location share its room and what it may hold, before and while posting', function () {
    $from = ($this->bin)('A-01-01');
    $to   = ($this->bin)('A-01-02');
    $rows = collect([80, 12])->map(fn ($units) => ['inventory' => ($this->stock)(($this->product)(), $units, $from)->uuid, 'to' => $to->uuid, 'quantity' => $units])->all();

    expect(($this->call)('move', ['rows' => $rows, 'dry_run' => true], $from->uuid)['issues'])->toBe([]);
    $to->forceFill(['capacity' => 90])->save();
    expect(($this->call)('move', ['rows' => $rows, 'dry_run' => true], $from->uuid)['issues'][0])->toMatchArray(['kind' => 'full', 'line' => 1]);
    $to->forceFill(['capacity' => 120, 'allow_mixed' => false])->save();
    expect(($this->call)('move', ['rows' => $rows], $from->uuid)['issues'][0])->toMatchArray(['kind' => 'mixed', 'level' => 'stop']);
    $to->forceFill(['allow_mixed' => true])->save();
    expect(($this->call)('move', ['rows' => $rows], $from->uuid))->not->toHaveKey('errors')
        ->and(Locations::load($to->uuid))->toBe(92);
});

test('a location in use is not retired, each thing that stops it can be fixed, and it comes back blocked', function () {
    $bin   = ($this->bin)('A-01-01');
    $other = ($this->bin)('A-01-02');
    $this->warehouse->forceFill(['meta' => ['rules' => ['defaults' => ['receiving' => $bin->uuid]]]])->save();
    $count = CycleCount::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'status' => 'pending', 'type' => 'spot', 'scheduled_at' => now()]);
    CycleCountItem::create(['company_uuid' => $this->company, 'cycle_count_uuid' => $count->uuid, 'product_uuid' => ($this->product)()->uuid, 'bin_location_uuid' => $bin->uuid, 'expected_quantity' => 0, 'counted_quantity' => 0, 'variance' => 0, 'status' => 'pending']);

    $dry = ($this->call)('retire', ['ids' => [$bin->uuid], 'dry_run' => true]);
    expect(array_column($dry['locations'][0]['blockers'], 'kind'))->toBe(['default', 'count']);
    expect(($this->call)('retire', ['ids' => [$bin->uuid]])['errors'][0])->toContain('cannot be retired yet');

    ($this->call)('redirect', ['to' => $other->uuid], $bin->uuid);
    expect(data_get($this->warehouse->fresh()->meta, 'rules.defaults.receiving'))->toBe($other->uuid);
    expect(($this->call)('uncount', [], $bin->uuid)['blockers'])->toBe([]);

    ($this->call)('retire', ['ids' => [$bin->uuid], 'reason' => 'Rack removed', 'keep_code' => true]);
    expect(($this->call)('counts', ['warehouse' => $this->warehouse->uuid])['views'])->toMatchArray(['all' => 1, 'retired' => 1]);
    expect(($this->call)('save', ['warehouse' => $this->warehouse->uuid, 'bin_number' => 'A-01-01'])['errors'][0])->toContain('kept for a retired location');

    ($this->call)('restore', ['ids' => [$bin->uuid]]);
    expect($bin->fresh()->retired_at)->toBeNull()->and(Locations::isBlocked($bin->fresh()))->toBeTrue();
});

test('the window reads its tree, floor, room and zone from the same locations', function () {
    $full = ($this->bin)('A-07-02');
    ($this->bin)('A-08-03');
    ($this->stock)(($this->product)(), 132, $full);

    $tree = ($this->call)('tree');
    expect($tree['warehouses'][0]['zones'][0]['aisles'][0])->toMatchArray(['aisle' => 'A', 'count' => 2])
        ->and(array_column($tree['warehouses'][0]['zones'][0]['aisles'][0]['racks'], 'rack'))->toBe(['07', '08']);
    expect(($this->call)('table', ['warehouse' => $this->warehouse->uuid, 'aisle' => 'A', 'rack' => '08'])['data'])->toHaveCount(1);
    expect(($this->call)('floor', ['warehouse' => $this->warehouse->uuid])['locations'])->toHaveCount(2);
    expect(($this->call)('room', ['near' => $full->uuid, 'quantity' => 12])['locations'][0]['name'])->toBe('A-08-03');
    $seen = ($this->call)('location', [], $full->public_id);
    expect($seen['location'])->toMatchArray(['state' => 'over', 'on_hand' => 132])->and($seen['near'][0]['name'])->toBe('A-08-03');
    $zone = ($this->call)('zone', [], $this->zone->uuid);
    expect($zone)->toMatchArray(['locations' => 2, 'on_hand' => 132])->and($zone['racks'][0]['over'])->toBe(['A-07-02']);
    expect(($this->call)('removeZone', [], $this->zone->uuid)['errors'][0])->toContain('still has 2 locations');
});
