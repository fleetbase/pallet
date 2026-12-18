<?php

use Fleetbase\Pallet\Http\Middleware\RequirePermission;
use Fleetbase\Pallet\Http\Controllers\WarehouseDocumentController;
use Fleetbase\Pallet\Http\Controllers\WarehouseSetupController;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\DockAppointment;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseMember;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\PutAway;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The warehouse screens' server: the form and what it refuses, the default, docks and
 * appointments, put-away rules, the order stock leaves in, labels, and what a role may do.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->document  = new WarehouseDocumentController();
    $this->setup     = new WarehouseSetupController();
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6), 'status' => 'active', 'type' => 'standard']);
    $this->location  = fn (string $code, array $more = []) => BinLocation::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_number' => $code, 'type' => 'storage', 'status' => 'active', 'capacity' => 100]);
    $this->item      = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket', 'sku' => 'S-' . Str::random(8)]);
    $this->hold      = fn (Product $product, int $units, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'status' => 'active']);
    $this->dock      = fn (string $number, array $more = []) => WarehouseDock::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'dock_number' => $number, 'direction' => 'inbound', 'type' => 'leveller', 'status' => 'available']);
});

function warehouseAsk(array $input = []): Request
{
    $request = Request::create('/', 'POST', $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

function warehouseSaid($response): array
{
    return $response->getData(true);
}

test('a new warehouse is made with its hours and starting zones', function () {
    $made = warehouseSaid($this->document->store(warehouseAsk([
        'name'  => 'North', 'code' => 'N-1', 'start' => 'basic', 'timezone' => 'Asia/Singapore',
        'hours' => [['day' => 'monday', 'open' => true, 'from' => '08:00', 'to' => '18:00']],
    ])))['warehouse'];
    $warehouse = Warehouse::where('uuid', $made['uuid'])->first();

    expect($warehouse->name)->toBe('North')
        ->and($warehouse->timezone)->toBe('Asia/Singapore')
        ->and(Warehouses::hasHours($warehouse))->toBeTrue()
        ->and(WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->count())->toBeGreaterThan(0);
});

test('the form says every refusal beside its field and saves nothing', function () {
    $response = $this->document->store(warehouseAsk(['name' => '', 'code' => $this->warehouse->code, 'type' => 'hazmat', 'email' => 'nobody', 'hours' => [['day' => 'monday', 'open' => true, 'from' => '18:00', 'to' => '08:00']]]));

    expect($response->status())->toBe(422)
        ->and(array_keys(warehouseSaid($response)['issues']))->toEqualCanonicalizing(['name', 'code', 'place', 'email', 'hours'])
        ->and(Warehouse::where('company_uuid', $this->company)->count())->toBe(1);
});

test('a warehouse keeps its custom field values, and a required one is asked for', function () {
    $field = fn (string $label, array $more = []) => Fleetbase\Models\CustomField::create($more + ['company_uuid' => $this->company, 'subject_uuid' => $this->company, 'subject_type' => 'company', 'name' => Str::slug($label), 'label' => $label, 'type' => 'input', 'component' => 'input', 'options' => [], 'required' => false, 'editable' => true, 'for' => Fleetbase\Pallet\Support\WarehouseFields::FOR]);
    [$gate, $note] = [$field('Gate code', ['required' => true]), $field('Yard note')];
    $row           = fn ($one, $value) => ['custom_field_uuid' => $one->uuid, 'value' => $value, 'value_type' => 'text'];

    $refused = $this->document->store(warehouseAsk(['name' => 'North', 'code' => 'N-2']));
    expect($refused->status())->toBe(422)->and(warehouseSaid($refused)['issues'])->toBe(["custom-{$gate->uuid}" => 'Gate code is needed.']);

    $made = warehouseSaid($this->document->store(warehouseAsk(['name' => 'North', 'code' => 'N-2', 'custom_field_values' => [$row($gate, '4411'), $row($note, 'Ring twice')]])))['warehouse'];
    $form = warehouseSaid($this->document->form($made['uuid']));
    expect(collect($form['warehouse']['custom_field_values'])->pluck('value', 'custom_field_uuid')->all())->toEqualCanonicalizing([$gate->uuid => '4411', $note->uuid => 'Ring twice']);

    // an edit that does not send them leaves them; emptying the required one is refused, the other goes
    expect($this->document->update(warehouseAsk(['name' => 'North 2']), $made['uuid'])->status())->toBe(200)
        ->and($this->document->update(warehouseAsk(['custom_field_values' => [$row($gate, '')]]), $made['uuid'])->status())->toBe(422)
        ->and($this->document->update(warehouseAsk(['custom_field_values' => [$row($note, '')]]), $made['uuid'])->status())->toBe(200);
    expect(collect(warehouseSaid($this->document->form($made['uuid']))['warehouse']['custom_field_values'])->pluck('value', 'custom_field_uuid')->all())->toBe([$gate->uuid => '4411']);
});

test('an edit changes only what was sent', function () {
    $this->document->update(warehouseAsk(['phone' => '123']), $this->warehouse->uuid);
    $fresh = $this->warehouse->fresh();

    expect($fresh->phone)->toBe('123')->and($fresh->name)->toBe('SDC')->and($fresh->code)->toBe($this->warehouse->code);
});

test('one warehouse is the default, and only an active one can be', function () {
    $other = Warehouse::create(['company_uuid' => $this->company, 'name' => 'KL', 'code' => 'K' . Str::random(6), 'status' => 'active']);
    Warehouses::makeDefault($this->warehouse);
    $this->document->makeDefault(warehouseAsk(['warehouse' => $other->uuid]));
    expect(Warehouses::default()->uuid)->toBe($other->uuid)->and((bool) $this->warehouse->fresh()->is_default)->toBeFalse();

    $this->warehouse->update(['status' => 'maintenance']);
    expect($this->document->makeDefault(warehouseAsk(['warehouse' => $this->warehouse->uuid]))->status())->toBe(422)
        ->and(Warehouses::default()->uuid)->toBe($other->uuid);
});

test('a warehouse that holds stock is not closed or deleted', function () {
    ($this->hold)(($this->item)(), 5);

    expect($this->document->status(warehouseAsk(['status' => 'closed']), $this->warehouse->uuid)->status())->toBe(422)
        ->and(fn () => $this->warehouse->fresh()->delete())->toThrow(RuntimeException::class)
        ->and(Warehouse::find($this->warehouse->uuid))->not->toBeNull();
});

test('what only describes a warehouse goes with it', function () {
    ($this->location)('A-1');
    ($this->dock)('D-1');
    WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'code' => 'PICK', 'name' => 'Pick', 'type' => 'pick', 'status' => 'active']);
    $this->warehouse->fresh()->delete();

    foreach ([BinLocation::class, WarehouseDock::class, WarehouseZone::class] as $part) {
        expect($part::where('warehouse_uuid', $this->warehouse->uuid)->count())->toBe(0);
    }
});

test('a dock takes one truck at a time, going its way', function () {
    $dock = ($this->dock)('D-1', ['capacity' => '10']);
    $book = fn (array $more = []) => $this->setup->saveAppointment(warehouseAsk($more + ['direction' => 'inbound', 'dock' => $dock->uuid, 'from' => '2027-01-04 09:00', 'to' => '2027-01-04 10:00']), $this->warehouse->uuid);

    expect($book()->status())->toBe(200)
        ->and($book(['from' => '2027-01-04 09:30', 'to' => '2027-01-04 10:30'])->status())->toBe(422)
        ->and($book(['from' => '2027-01-04 10:00', 'to' => '2027-01-04 11:00'])->status())->toBe(200)
        ->and($book(['direction' => 'outbound', 'from' => '2027-01-04 12:00', 'to' => '2027-01-04 13:00'])->status())->toBe(422)
        ->and($book(['pallets' => 11, 'from' => '2027-01-04 12:00', 'to' => '2027-01-04 13:00'])->status())->toBe(422)
        ->and($book(['from' => '2027-01-04 13:00', 'to' => '2027-01-04 12:00'])->status())->toBe(422);
});

test('a truck that arrives occupies its dock until it leaves', function () {
    $dock  = ($this->dock)('D-1');
    $truck = DockAppointment::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'dock_uuid' => $dock->uuid, 'direction' => 'inbound', 'status' => 'booked', 'starts_at' => now(), 'ends_at' => now()->addHour()]);

    $this->setup->appointmentStep($this->warehouse->uuid, $truck->uuid, 'arrive');
    expect($dock->fresh()->status)->toBe('occupied')
        ->and($this->setup->appointmentStep($this->warehouse->uuid, $truck->uuid, 'arrive')->status())->toBe(422);

    $this->setup->appointmentStep($this->warehouse->uuid, $truck->uuid, 'depart');
    expect($dock->fresh()->status)->toBe('available')->and($truck->fresh()->status)->toBe('done');
});

test('the first put-away rule that applies and has room decides', function () {
    $bulk = ($this->location)('B-1', ['type' => 'bulk', 'capacity' => 500]);
    $pick = ($this->location)('P-1', ['type' => 'pick', 'capacity' => 20]);
    $this->setup->saveRules(warehouseAsk(['rules' => [
        ['when_type' => 'quantity', 'when_value' => 50, 'target_type' => 'type', 'target_value' => 'bulk', 'choose_by' => 'priority', 'is_on' => true],
        ['when_type' => 'any', 'target_type' => 'type', 'target_value' => 'pick', 'choose_by' => 'priority', 'is_on' => true],
    ]]), $this->warehouse->uuid);
    $product = ($this->item)();
    $where   = fn (int $units) => PutAway::suggest($this->warehouse->fresh(), $product, $units);

    expect($where(60)['location']['uuid'])->toBe($bulk->uuid)
        ->and($where(10)['location']['uuid'])->toBe($pick->uuid)
        ->and($where(10)['skipped'])->toBe([['rule' => 1, 'why' => 'too_few']]);
});

test('a rule that is not finished is refused and the old ones stay', function () {
    $good = [['when_type' => 'any', 'target_type' => 'type', 'target_value' => 'pick', 'is_on' => true]];
    $this->setup->saveRules(warehouseAsk(['rules' => $good]), $this->warehouse->uuid);

    expect(fn () => $this->setup->saveRules(warehouseAsk(['rules' => [['when_type' => 'quantity', 'target_type' => 'type', 'target_value' => 'bulk']]]), $this->warehouse->uuid))->toThrow(HttpResponseException::class)
        ->and(Warehouses::putAwayRules($this->warehouse->uuid)->pluck('when_type')->all())->toBe(['any']);
});

test('stock leaves in the order the warehouse says', function () {
    $product = ($this->item)();
    $old     = ($this->hold)($product, 1, ['received_at' => now()->subDays(9), 'expiry_date_at' => now()->addDays(90)]);
    $soon    = ($this->hold)($product, 1, ['received_at' => now()->subDay(), 'expiry_date_at' => now()->addDays(5)]);
    $order   = fn () => Warehouses::rotate(Inventory::query()->where('product_uuid', $product->uuid), $this->warehouse->uuid)->pluck('uuid')->all();
    $set     = fn (array $rotation) => Warehouses::saveSettings($this->warehouse->fresh(), 'rules', ['rotation' => $rotation]);

    expect($order())->toBe([$soon->uuid, $old->uuid]);
    $set(['first_out' => 'fifo']);
    expect($order())->toBe([$old->uuid, $soon->uuid]);
    $set(['stop_before_days' => 10]);
    expect($order())->toBe([$old->uuid]);
});

test('a print job is kept, and can be marked as not printed', function () {
    $location = ($this->location)('A-1');
    $this->setup->printed(warehouseAsk(['kind' => 'locations', 'title' => 'A-1', 'labels' => 1, 'locations' => [$location->uuid]]), $this->warehouse->uuid);
    $job = warehouseSaid($this->setup->labels($this->warehouse->uuid))['jobs'][0];
    expect($job['status'])->toBe('printed')->and($location->fresh()->last_printed_at)->not->toBeNull();

    $this->setup->printJob(warehouseAsk(['status' => 'failed']), $this->warehouse->uuid, $job['uuid']);
    expect(warehouseSaid($this->setup->labels($this->warehouse->uuid))['jobs'][0]['status'])->toBe('failed');
});

test('what somebody may do at a warehouse is in their permissions, not in their role there', function () {
    $person = (string) Str::uuid();
    DB::table('users')->insert(['uuid' => $person, 'company_uuid' => $this->company, 'name' => 'Pat']);
    DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $person, 'status' => 'active']);
    WarehouseMember::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'user_uuid' => $person, 'role' => 'picker']);
    session(['user' => $person]);
    // nothing is guarded before Pallet's permissions are installed
    expect(Warehouses::refusal($this->warehouse, 'adjust'))->toBeNull();

    allow('create stock-adjustment', $person);
    expect(Warehouses::refusal($this->warehouse, 'adjust'))->toBeNull()
        ->and(Warehouses::refusal($this->warehouse, 'pick'))->toContain('do not have permission to pick sales orders');
});

test('each console route asks for the permission it is about', function (string $method, string $path, ?string $permission) {
    expect(RequirePermission::needed($method, $path))->toBe($permission);
})->with([
    ['GET', 'purchase-orders/table', 'view purchase-order'],
    ['POST', 'purchase-orders/PO-1/approve', 'approve purchase-order'],
    ['POST', 'purchase-orders/PO-1/receiving/post', 'receive purchase-order'],
    ['POST', 'stock-adjustments', 'create stock-adjustment'],
    ['POST', 'stock-adjustments/A-1/reject', 'approve stock-adjustment'],
    ['PUT', 'products/P-1/kit-rules', 'update product'],
    ['DELETE', 'products/P-1', 'delete product'],
    ['POST', 'sales-orders/SO-1/cancel', 'cancel sales-order'],
    ['GET', 'settings', null],
]);

test('another organisation cannot open a warehouse', function () {
    session(['company' => (string) Str::uuid()]);

    expect(fn () => $this->document->structure($this->warehouse->uuid))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});
