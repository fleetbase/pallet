<?php

use Fleetbase\Pallet\Http\Controllers\FloorPlanController;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\FloorPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/*
 * The drawn floor plan: what a shape may stand for, what a save keeps and refuses, and that it
 * touches nothing else the warehouse keeps beside it.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6), 'status' => 'active', 'meta' => ['docks' => ['next_free' => true]]]);
    $this->zone      = WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'name' => 'Pick face', 'code' => 'PICK-A', 'type' => 'pick', 'status' => 'active']);
    $this->dock      = WarehouseDock::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'dock_number' => 'D-01', 'direction' => 'inbound', 'status' => 'available']);
    $this->bin       = fn (string $name, array $more = []) => BinLocation::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'zone_uuid' => $this->zone->uuid, 'bin_number' => $name, 'type' => 'pick', 'status' => 'active', 'capacity' => 120]);
    $this->plan      = new FloorPlanController();
    $this->ask       = function (array $input = []) {
        $request = Request::create('/', 'PUT', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    $this->box = fn (string $kind, string $ref, array $more = []) => $more + ['kind' => $kind, 'ref' => $ref, 'x' => 2, 'y' => 3, 'w' => 4, 'h' => 5];
});

test('a rack is the locations of one zone that share an aisle and a rack, read from codes too', function () {
    ($this->bin)('A-01-01');
    ($this->bin)('A-01-02');
    ($this->bin)('B-07-01', ['zone_uuid' => null]);
    ($this->bin)('X9', ['aisle_code' => 'C', 'rack_code' => '3', 'level_code' => '1']);
    ($this->bin)('FLOOR');
    ($this->bin)('A-02-01')->forceFill(['retired_at' => now()])->save();

    $things = FloorPlan::things($this->warehouse);
    expect($things['rack'])->toEqualCanonicalizing([FloorPlan::rackKey($this->zone->uuid, 'A', '01'), FloorPlan::rackKey(null, 'B', '07'), FloorPlan::rackKey($this->zone->uuid, 'C', '3')])
        ->and($things['zone'])->toBe([$this->zone->uuid, 'none'])
        ->and($things['dock'])->toBe([$this->dock->uuid]);
});

test('a save keeps the shapes, rounds them, and leaves the rest of meta alone', function () {
    ($this->bin)('A-01-01');
    $rack  = FloorPlan::rackKey($this->zone->uuid, 'A', '01');
    $saved = $this->plan->save(($this->ask)(['shapes' => [
        ($this->box)('zone', $this->zone->uuid, ['x' => 1.23456]),
        ($this->box)('rack', $rack),
        ($this->box)('dock', $this->dock->uuid),
        ($this->box)('rack', $rack, ['w' => 9]),
        ($this->box)('rack', FloorPlan::rackKey($this->zone->uuid, 'Z', '99')),
    ]]), $this->warehouse->public_id)->getData(true);

    expect($saved['dropped'])->toBe(1)->and($saved['shapes'])->toHaveCount(3);
    $meta = $this->warehouse->fresh()->meta;
    expect(data_get($meta, 'docks.next_free'))->toBeTrue()
        ->and(data_get($meta, 'floor_plan.unit'))->toBe('m')
        ->and(collect(data_get($meta, 'floor_plan.shapes'))->firstWhere('kind', 'zone')['x'])->toBe(1.23)
        ->and(collect(data_get($meta, 'floor_plan.shapes'))->firstWhere('kind', 'rack')['w'])->toEqual(9)
        ->and(Audit::where('auditable_uuid', $this->warehouse->uuid)->where('action', 'Floor plan saved')->count())->toBe(1);

    $view = $this->plan->show(($this->ask)(['warehouse' => $this->warehouse->uuid]))->getData(true);
    expect($view['plan']['shapes'])->toHaveCount(3)
        ->and($view['plan']['saved_at'])->not->toBeNull()
        ->and($view['docks'][0])->toMatchArray(['uuid' => $this->dock->uuid, 'number' => 'D-01', 'direction' => 'inbound'])
        ->and($view['locations'])->toHaveCount(1)
        ->and($view['zones'][0]['code'])->toBe('PICK-A');
});

test('a shape whose rack, zone or dock has gone is not read back', function () {
    $bin = ($this->bin)('A-01-01');
    $this->plan->save(($this->ask)(['shapes' => [($this->box)('rack', FloorPlan::rackKey($this->zone->uuid, 'A', '01')), ($this->box)('dock', $this->dock->uuid)]]), $this->warehouse->uuid);
    $bin->forceFill(['retired_at' => now()])->save();
    $this->dock->delete();

    expect(FloorPlan::shapes($this->warehouse->fresh()))->toBe([]);
});

test('a shape that is not a shape is refused and nothing is saved', function (array $shape, string $says) {
    $shape = ['ref' => $this->zone->uuid] + $shape;
    $said  = $this->plan->save(($this->ask)(['shapes' => [($this->box)('zone', $this->zone->uuid), $shape]]), $this->warehouse->uuid);

    expect($said->getStatusCode())->toBe(422)
        ->and($said->getData(true)['errors'][0])->toContain($says)
        ->and(data_get($this->warehouse->fresh()->meta, 'floor_plan'))->toBeNull();
})->with([
    'a kind nobody draws' => [['kind' => 'wall', 'x' => 0, 'y' => 0, 'w' => 2, 'h' => 2], 'a zone, a rack or a dock'],
    'no size'             => [['kind' => 'zone', 'x' => 0, 'y' => 0, 'w' => 'wide', 'h' => 2], 'a place and a size'],
    'too far away'        => [['kind' => 'zone', 'x' => 90000, 'y' => 0, 'w' => 2, 'h' => 2], 'Move it closer'],
    'too small'           => [['kind' => 'zone', 'x' => 0, 'y' => 0, 'w' => 0.1, 'h' => 2], 'Resize it'],
]);

test('clearing goes back to the plan laid out from the structure, and another company cannot reach it', function () {
    $this->plan->save(($this->ask)(['shapes' => [($this->box)('zone', $this->zone->uuid)]]), $this->warehouse->uuid);
    expect($this->plan->clear($this->warehouse->uuid)->getData(true)['shapes'])->toBe([])
        ->and(data_get($this->warehouse->fresh()->meta, 'floor_plan.shapes'))->toBe([])
        ->and(Audit::where('auditable_uuid', $this->warehouse->uuid)->where('action', 'Floor plan cleared')->count())->toBe(1);

    session(['company' => (string) Str::uuid()]);
    expect(fn () => $this->plan->save(($this->ask)(['shapes' => []]), $this->warehouse->uuid))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and($this->plan->show(($this->ask)(['warehouse' => $this->warehouse->uuid]))->getData(true)['plan'])->toBeNull();
});
