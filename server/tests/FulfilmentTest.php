<?php

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Fulfilment;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Shipping;
use Fleetbase\Pallet\Support\Warehouses;
use Fleetbase\Pallet\Support\Waves;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * A sales order from its holds to the customer and back: waves, walking a list, short stops,
 * cartons, shipments that post or say why not, undo, and returns up to the credit.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    peopleTables();
    $this->company = (string) Str::uuid();
    $this->user    = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Ship DC', 'code' => 'S' . Str::random(6), 'status' => 'active']);
    $this->zone      = fn (string $code) => WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'name' => "Zone {$code}", 'code' => $code]);
    $this->bin       = fn (string $name, ?WarehouseZone $zone = null) => BinLocation::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'zone_uuid' => $zone?->uuid, 'bin_number' => $name, 'barcode' => "BIN-{$name}-" . Str::random(4)]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'FU-' . Str::random(8), 'weight' => 2, 'weight_unit' => 'kg', 'unit_cost' => 300]);
    $this->stock     = fn (Product $product, int $units, ?BinLocation $bin = null, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => $bin?->uuid, 'zone_uuid' => $bin?->zone_uuid, 'quantity' => $units, 'reserved_quantity' => 0, 'available_quantity' => $units, 'status' => 'active', 'unit_cost' => 300, 'received_at' => now()]);
    $this->order     = function (array $lines, array $more = []) {
        $order = SalesOrder::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'SGD', 'status' => 'confirmed', 'allow_partial' => true, 'order_number' => 'SO-' . Str::upper(Str::random(8))]);
        foreach ($lines as [$product, $units]) {
            SalesOrderItem::create(['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_fulfilled' => 0, 'unit_price' => 1000, 'tax_rate' => 9, 'tax_name' => 'GST 9%', 'status' => 'pending']);
        }

        return $order->fresh();
    };
    // walks every stop of a list that is whole
    $this->walk = function (PickList $list) {
        Picking::start($list);
        foreach ($list->fresh()->items->sortBy('sequence_number') as $item) {
            $item->update(['located_at' => now(), 'scanned_at' => now()]);
            Picking::pick($list->fresh(), $item->uuid, (int) $item->quantity_requested);
        }

        return Picking::complete($list->fresh());
    };
    $this->pack = function (SalesOrder $order) {
        Packing::start($order);
        $show = Packing::show($order->fresh());
        foreach ($show['lines'] as $line) {
            Packing::set($order, $show['cartons'][0]['uuid'], $line['key'], $line['picked']);
        }
        $carton = Packing::show($order->fresh())['cartons'][0];
        Packing::edit($order, $carton['uuid'], ['weight' => $carton['expected'], 'status' => 'closed']);
        Packing::finish($order);

        return $order->fresh();
    };
    // an order picked and packed, with the row it came from
    $this->packed = function (int $units = 5, int $there = 8) {
        $product = ($this->product)();
        $row     = ($this->stock)($product, $there, ($this->bin)('P-' . Str::random(4)));
        $order   = ($this->order)([[$product, $units]]);
        $list    = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
        ($this->walk)($list);

        return [($this->pack)($order->fresh()), $row->fresh(), $product];
    };
});

test('fulfilment: a wave holds what its orders may have, makes a list per zone and leaves out what it cannot pick', function () {
    [$a, $b] = [($this->product)(), ($this->product)()];
    ($this->stock)($a, 10, ($this->bin)('A-01', $one = ($this->zone)('A')));
    ($this->stock)($b, 10, ($this->bin)('B-01', ($this->zone)('B')));
    $both = ($this->order)([[$a, 4], [$b, 3]]);
    $some = ($this->order)([[$a, 2]]);
    $none = ($this->order)([[($this->product)(), 2]]);

    $seen = Waves::preview(['warehouse_uuid' => $this->warehouse->uuid, 'grouping' => 'zone']);
    expect(collect($seen['orders'])->pluck('uuid')->sort()->values()->all())->toBe(collect([$both->uuid, $some->uuid])->sort()->values()->all())->and($seen['units'])->toBe(9)->and($seen['lists'])->toHaveCount(2)
        ->and($seen['left'])->toHaveCount(1)->and($seen['left'][0]['why']['kind'])->toBe('undecided')->and(InventoryReservation::where('company_uuid', $this->company)->count())->toBe(0);
    $ruled = Waves::preview(['warehouse_uuid' => $this->warehouse->uuid, 'rules' => [['field' => 'zones', 'op' => 'is', 'value' => [$one->uuid]]]]);
    expect($ruled['orders'])->toHaveCount(1)->and($ruled['orders'][0]['uuid'])->toBe($some->uuid)->and(collect($ruled['left'])->firstWhere('uuid', $both->uuid)['why']['kind'])->toBe('zones');

    $wave = Waves::create(['warehouse_uuid' => $this->warehouse->uuid, 'name' => 'Morning', 'grouping' => 'zone']);
    expect($wave->wave_number)->toBe('WAVE-0001')->and(Waves::show($wave)['state'])->toBe('pending')->and(PickList::where('wave_uuid', $wave->uuid)->count())->toBe(0);
    Waves::release($wave);
    $show = Waves::show($wave->fresh());
    expect($show['state'])->toBe('released')->and($show['lists'])->toBe(2)->and($show['units'])->toBe(9)->and($show['orders'])->toBe(2)->and((int) Inventory::where('product_uuid', $a->uuid)->value('reserved_quantity'))->toBe(6)
        ->and($both->fresh()->status)->toBe('processing')->and(PickList::where('wave_uuid', $wave->uuid)->get()->flatMap->items->every(fn ($item) => $item->reservation_uuid && $item->sales_order_uuid))->toBeTrue();
    expect(fn () => Waves::release($wave->fresh()))->toThrow(RuntimeException::class);

    foreach (PickList::where('wave_uuid', $wave->uuid)->get() as $list) {
        ($this->walk)($list);
    }
    Waves::complete($wave->fresh());
    expect(Waves::show($wave->fresh())['state'])->toBe('done')->and(Fulfilment::progress([$both])[$both->uuid]['stage'])->toBe('to_pack')->and((int) Inventory::where('product_uuid', $a->uuid)->value('quantity'))->toBe(10);
});

test('fulfilment: releasing says what changed since the wave was made and asks what to do', function () {
    $product = ($this->product)();
    ($this->stock)($product, 10, ($this->bin)('A-01'));
    [$stays, $held] = [($this->order)([[$product, 2]]), ($this->order)([[$product, 3]])];
    $wave = Waves::create(['warehouse_uuid' => $this->warehouse->uuid]);
    $held->update(['on_hold_at' => now(), 'hold_reason' => 'Credit']);

    expect(Waves::releasing($wave->fresh())['changes'])->toHaveCount(1)->and(Waves::releasing($wave->fresh())['changes'][0])->toMatchArray(['kind' => 'on_hold', 'number' => $held->order_number, 'text' => 'Credit'])
        ->and(fn () => Waves::release($wave->fresh()))->toThrow(RuntimeException::class);
    Waves::release($wave->fresh(), 'without');
    expect(Waves::show($wave->fresh())['orders'])->toBe(1)->and(Fulfilment::progress([$held])[$held->uuid]['stage'])->toBeNull();

    Waves::cancel($wave->fresh());
    expect(InventoryReservation::where('sales_order_uuid', $stays->uuid)->where('status', 'active')->whereNull('pick_list_uuid')->sum('quantity'))->toEqual(2);
});

test('fulfilment: a wrong location, product or lot is told apart and writes nothing', function () {
    [$right, $wrong] = [($this->product)(['barcode' => '111' . random_int(1000, 9999)]), ($this->product)(['barcode' => '222' . random_int(1000, 9999)])];
    [$here, $there]  = [($this->bin)('A-01'), ($this->bin)('A-02')];
    ($this->stock)($right, 5, $here);
    ($this->stock)($wrong, 5, $there);
    $order = ($this->order)([[$right, 2], [$wrong, 1]]);
    $list  = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
    Picking::start($list);
    $stop = $list->fresh()->items->firstWhere('product_uuid', $right->uuid);
    $scan = fn ($code) => Picking::scan($list->fresh(), $stop->uuid, $code);

    expect($scan($right->barcode)['result'])->toBe('location_first')->and($scan($there->barcode))->toMatchArray(['result' => 'wrong_location', 'wants' => 'A-01'])->and($scan($here->barcode)['result'])->toBe('location')
        ->and($scan($wrong->barcode))->toMatchArray(['result' => 'wrong_product'])->and($scan($wrong->barcode)['belongs'])->toMatchArray(['is_here' => true, 'location' => 'A-02'])->and($scan('nothing')['result'])->toBe('unknown')
        ->and(fn () => Picking::pick($list->fresh(), $stop->uuid, 2))->toThrow(RuntimeException::class)->and($scan($right->barcode)['result'])->toBe('product')->and(fn () => Picking::pick($list->fresh(), $stop->uuid, 1))->toThrow(RuntimeException::class);
    Picking::pick($list->fresh(), $stop->uuid, 2);
    expect((int) $stop->fresh()->quantity_picked)->toBe(2)->and(fn () => Picking::complete($list->fresh()))->toThrow(RuntimeException::class);
});

test('fulfilment: a short stop lets go of what is missing, holds it elsewhere, adds a stop and opens a count', function () {
    $product = ($this->product)();
    $first   = ($this->stock)($product, 8, ($this->bin)('A-01'));
    $order   = ($this->order)([[$product, 8]]);
    $list    = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
    $other   = ($this->stock)($product, 6, ($this->bin)('A-02'));
    Picking::start($list);
    $stop = $list->fresh()->items->first();
    expect(Picking::shortPlan($list, $stop->uuid, 5)['rows'][0])->toMatchArray(['inventory_uuid' => $other->uuid, 'take' => 3]);
    Picking::short($list->fresh(), $stop->uuid, ['found' => 5, 'reason' => 'not_at_location', 'then' => 'replace', 'from' => $other->uuid]);

    $added = $list->fresh()->items->firstWhere('replaces_uuid', $stop->uuid);
    expect($stop->fresh())->status->toBe('short')->quantity_short->toEqual(3)->and((int) $added->quantity_requested)->toBe(3)->and((int) $other->fresh()->reserved_quantity)->toBe(3)->and(CycleCount::where('company_uuid', $this->company)->count())->toBe(1)
        ->and((int) InventoryReservation::where('sales_order_uuid', $order->uuid)->where('status', 'active')->sum('quantity'))->toBe(8)
        // the missing three wait for the count, so nobody else is sent for them
        ->and((int) $first->fresh()->available_quantity)->toBe(0)->and((int) $first->fresh()->quantity)->toBe(8);
    Picking::counted(CycleCount::where('company_uuid', $this->company)->first()->forceFill(['status' => 'completed']));
    expect((int) $first->fresh()->available_quantity)->toBe(3);
    expect(Picking::row($list->fresh()))->units->toBe(8)->short->toBe(3)->replaced->toBe(3);
});

test('fulfilment: damaged units go to quality control, and leaving short keeps the line open', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 4, ($this->bin)('A-01'));
    $order   = ($this->order)([[$product, 4]]);
    $list    = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
    Picking::start($list);
    $stop = $list->fresh()->items->first();
    Picking::short($list->fresh(), $stop->uuid, ['found' => 3, 'reason' => 'damaged', 'then' => 'leave']);
    Picking::complete($list->fresh());

    expect((int) Inventory::where('product_uuid', $product->uuid)->where('status', 'quarantined')->sum('quantity'))->toBe(1)->and((int) $row->fresh()->quantity)->toBe(3)->and(Picking::row($list->fresh())['state'])->toBe('short')
        ->and(data_get(SalesOrderItem::where('sales_order_uuid', $order->uuid)->first()->decision, 'kind'))->toBe('partial');
    $order = ($this->pack)($order->fresh());
    Shipping::ship($order, ['method' => 'pickup']);
    expect($order->fresh()->status)->toBe('partial')->and((int) SalesOrderItem::where('sales_order_uuid', $order->uuid)->value('quantity_fulfilled'))->toBe(3);
});

test('fulfilment: packing refuses a strange item, a carton off weight and units left over', function () {
    session(['user' => $this->user]);
    $product = ($this->product)(['barcode' => '333' . random_int(1000, 9999)]);
    $strange = ($this->product)(['barcode' => '444' . random_int(1000, 9999)]);
    ($this->stock)($product, 5, ($this->bin)('A-01'));
    $order = ($this->order)([[$product, 3]]);
    $made  = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
    $made->update(['tote' => 'T-14']);
    ($this->walk)($made);
    expect(Packing::find('T-14')?->uuid)->toBe($order->uuid)->and(Packing::waiting()->pluck('uuid')->all())->toContain($order->uuid);

    Packing::start($order);
    $scan = fn ($code) => Packing::scan($order->fresh(), $code)['result'];
    expect($scan($product->barcode))->toBe('packed')->and($scan($product->barcode))->toBe('packed')->and($scan($strange->barcode))->toBe('extra');
    $show = Packing::show($order->fresh());
    expect($show['packed'])->toBe(2)->and(array_column($show['issues'], 'kind'))->toContain('left', 'extra', 'open')->and(fn () => Packing::finish($order->fresh()))->toThrow(RuntimeException::class);
    Packing::setAside($order, $show['extras'][0]['id']);
    expect($scan($product->barcode))->toBe('packed')->and($scan($product->barcode))->toBe('full');
    $carton = $show['cartons'][0]['uuid'];
    expect(fn () => Packing::edit($order, $carton, ['weight' => 4, 'status' => 'closed']))->toThrow(RuntimeException::class);
    Packing::edit($order, $carton, ['weight' => 4]);
    $off = Packing::show($order->fresh())['cartons'][0];
    expect($off['is_off'])->toBeTrue()->and($off['likely'])->toMatchArray(['units' => 1]);
    Packing::edit($order, $carton, ['accept' => true]);
    Packing::edit($order, $carton, ['status' => 'closed']);
    Packing::finish($order);
    expect(Fulfilment::progress([$order->fresh()])[$order->uuid]['stage'])->toBe('packed')->and($made->fresh()->status)->toBe('packed');
});

test('fulfilment: units missing at packing go back to a picker with their hold, or ship without', function () {
    $product = ($this->product)();
    ($this->stock)($product, 5, ($this->bin)('A-01'));
    $order = ($this->order)([[$product, 4]]);
    ($this->walk)(PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first());
    Packing::start($order);
    $key = Packing::show($order->fresh())['lines'][0]['key'];
    Packing::short($order, $key, 1, 'back');
    $again = PickList::where('sales_order_uuid', $order->uuid)->where('status', 'pending')->first();
    expect($again->items)->toHaveCount(1)->and((int) $again->items[0]->quantity_requested)->toBe(1)->and((int) InventoryReservation::where('sales_order_uuid', $order->uuid)->where('status', 'active')->sum('quantity'))->toBe(4)->and(Packing::show($order->fresh())['picked'])->toBe(3);
    ($this->walk)($again);
    Packing::short($order, $key, 1, 'ship');
    expect((int) InventoryReservation::where('sales_order_uuid', $order->uuid)->where('status', 'active')->sum('quantity'))->toBe(3)->and(Packing::show($order->fresh())['picked'])->toBe(3);
});

test('fulfilment: shipping takes stock out of its holds with ledger rows, and can be undone', function () {
    [$order, $row] = ($this->packed)(5, 8);
    expect((int) $row->reserved_quantity)->toBe(5);
    $told = [];
    Extensions::add(Extensions::SHIPMENT_EVENTS, 'test', function ($shipment, $event) use (&$told) { $told[] = $event; });
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'carrier' => 'Test Post', 'service' => 'Next day', 'price' => 1240, 'tracking_number' => 'TP1']);

    $ledger = StockTransaction::where('inventory_uuid', $row->uuid)->where('transaction_type', 'fulfilled_reserved')->get();
    expect($shipment->status)->toBe('shipped')->and((int) $row->fresh()->quantity)->toBe(3)->and((int) $row->fresh()->reserved_quantity)->toBe(0)->and($ledger)->toHaveCount(1)->and((int) $ledger[0]->quantity)->toBe(-5)->and(data_get($ledger[0]->meta, 'shipment_uuid'))->toBe($shipment->uuid)
        ->and($order->fresh()->status)->toBe('fulfilled')->and(InventoryReservation::where('sales_order_uuid', $order->uuid)->value('status'))->toBe('fulfilled')->and(Shipping::tab($order->fresh())['ledger'][0])->toMatchArray(['units' => -5, 'after' => 3]);

    Shipping::undo($shipment);
    expect((int) $row->fresh()->quantity)->toBe(8)->and((int) $row->fresh()->reserved_quantity)->toBe(5)->and($order->fresh()->status)->toBe('processing')->and(Fulfilment::progress([$order->fresh()])[$order->uuid]['stage'])->toBe('packed')->and($told)->toBe(['shipped', 'undone']);
    Shipping::ship($order->fresh(), ['method' => 'pickup']);
    expect((int) $row->fresh()->quantity)->toBe(3);
    Extensions::forget(Extensions::SHIPMENT_EVENTS);
});

test('fulfilment: a shipment that cannot post writes nothing, says why, and posts from another row or with a correction', function () {
    [$order, $row, $product] = ($this->packed)(5, 5);
    $hold = InventoryReservation::where('sales_order_uuid', $order->uuid)->first();
    Holds::release($hold, 2, 'Somebody let go');
    $row->fresh()->deduct(2, 'adjusted', ['reference_number' => 'CC-1']);
    $other    = ($this->stock)($product, 4, ($this->bin)('Z-09'));
    $shipment = Shipping::ship($order, ['method' => 'pickup']);

    expect($shipment->status)->toBe('held')->and($shipment->posted_at)->toBeNull()->and((int) $row->fresh()->quantity)->toBe(3)->and($order->fresh()->status)->toBe('processing');
    // the order says so, and what to do about it
    $stage = \Fleetbase\Pallet\Support\SalesDocument::state()['stages'][$order->uuid];
    expect($stage)->toBe('stuck')->and(\Fleetbase\Pallet\Support\SalesDocument::next($order->fresh(), $stage, null)['do'])->toBe('settle');
    $gap = data_get($shipment->problem, 'gaps.0');
    expect($gap)->toMatchArray(['packed' => 5, 'there' => 3, 'gap' => 2])->and($gap['rows'][0]['inventory_uuid'])->toBe($other->uuid)->and(data_get($gap, 'cause.reference'))->toBe('CC-1');
    $shipment = Shipping::settle($shipment, ['then' => 'another', 'from' => [$gap['item'] => $other->uuid]]);
    expect($shipment->status)->toBe('shipped')->and((int) $row->fresh()->quantity)->toBe(0)->and((int) $other->fresh()->quantity)->toBe(2);

    Shipping::undo($shipment);
    expect((int) $row->fresh()->quantity)->toBe(3)->and((int) $other->fresh()->quantity)->toBe(4);
    $held     = Shipping::ship($order->fresh(), ['method' => 'pickup']);
    $shipment = Shipping::settle($held, ['then' => 'anyway']);
    expect($shipment->status)->toBe('shipped')->and((int) $row->fresh()->quantity)->toBe(0)->and((int) StockTransaction::where('inventory_uuid', $row->uuid)->where('transaction_type', 'adjusted')->where('quantity', '>', 0)->sum('quantity'))->toBe(2)->and(data_get($shipment->fresh()->meta, 'count.number'))->not->toBeNull();
});

test('fulfilment: picking, packing, shipping and approving each need their own permission', function () {
    [$order] = ($this->packed)();
    allow('pick sales-order');
    DB::table('users')->insert(['uuid' => $this->user, 'name' => 'Packer', 'type' => 'user']);
    DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $this->user, 'status' => 'active']);
    session(['user' => $this->user]);
    expect(fn () => Shipping::ship($order, ['method' => 'pickup']))->toThrow(RuntimeException::class, 'permission')->and(fn () => Waves::create(['warehouse_uuid' => $this->warehouse->uuid]))->toThrow(RuntimeException::class, 'permission');
    allow('ship sales-order', $this->user);
    $shipment = Shipping::ship($order, ['method' => 'pickup']);
    expect($shipment->status)->toBe('shipped')->and(fn () => SalesReturns::create($order->fresh(), []))->toThrow(RuntimeException::class, 'permission')->and(fn () => Shipping::settle(Shipment::where('uuid', $shipment->uuid)->first()->forceFill(['posted_at' => null]), ['then' => 'anyway']))->toThrow(RuntimeException::class, 'permission');
});

test('fulfilment: a return waits in the returns bay, is restocked or scrapped, and credits what was kept', function () {
    [$order, $row, $product] = ($this->packed)(6, 6);
    Shipping::ship($order, ['method' => 'pickup']);
    $bay = ($this->bin)('RET-1');
    Warehouses::saveSettings($this->warehouse->fresh(), 'rules', ['defaults' => ['returns' => $bay->uuid]]);
    $line = SalesReturns::form($order->fresh())['lines'][0];
    expect($line['can'])->toBe(6)->and(fn () => SalesReturns::create($order->fresh(), ['lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 7, 'reason' => 'faulty']]]))->toThrow(RuntimeException::class);
    $return = SalesReturns::create($order->fresh(), ['fee_percent' => 10, 'lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 4, 'reason' => 'not_needed', 'condition' => 'unopened']]]);
    expect($return->number)->toBe('RMA-0001')->and($return->status)->toBe('expected')->and(SalesReturns::form($order->fresh())['lines'][0]['can'])->toBe(2);

    $mine   = $return->lines->first();
    $return = SalesReturns::receive($return, ['lines' => [$mine->uuid => 3], 'missing' => [$mine->uuid => 'open']]);
    expect($return->status)->toBe('received')->and((int) Inventory::where('product_uuid', $product->uuid)->where('status', 'quarantined')->sum('quantity'))->toBe(3)->and((int) Inventory::where('product_uuid', $product->uuid)->where('status', 'active')->sum('available_quantity'))->toBe(0);

    $shelf   = ($this->bin)('A-77');
    $results = [['quantity' => 2, 'grade' => 'A', 'disposition' => 'restock', 'location_uuid' => $shelf->uuid], ['quantity' => 1, 'grade' => 'C', 'disposition' => 'scrap']];
    expect(SalesReturns::inspect($return->fresh(), ['lines' => [$mine->uuid => $results]], false)->status)->toBe('inspecting')->and(fn () => SalesReturns::inspect($return->fresh(), ['lines' => [$mine->uuid => [$results[0]]]], true))->toThrow(RuntimeException::class);
    $return = SalesReturns::inspect($return->fresh(), ['lines' => [$mine->uuid => $results]], true);
    expect($return->status)->toBe('to_credit')->and((int) Inventory::where('product_uuid', $product->uuid)->where('bin_location_uuid', $shelf->uuid)->value('available_quantity'))->toBe(2)->and((int) StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'written_off')->sum('quantity'))->toBe(-1)->and((int) Inventory::where('product_uuid', $product->uuid)->sum('quantity'))->toBe(2);

    $sum = SalesReturns::figures($return->fresh());
    expect($sum)->toMatchArray(['value' => 3000, 'fee' => 300, 'net' => 2700, 'tax' => 243, 'total' => 2943]);
    $return = SalesReturns::credit($return->fresh(), ['settle_as' => 'credit_note']);
    // one is still on its way, so the return stays open for it
    expect($return->credit_number)->toBe('CN-' . now()->format('Y') . '-0001')->and($return->status)->toBe('expected')->and(SalesReturns::tab($order->fresh()))->toMatchArray(['shipped' => 6, 'returned' => 3, 'open' => 1, 'restocked' => 2, 'scrapped' => 1, 'credited' => 2943.0]);
    Mail::assertNothingSent();
});

test('fulfilment: an extra of the same order is credited, another is not, and restocking goes back to where the product is', function () {
    [$order, , $product] = ($this->packed)(6, 8);
    Shipping::ship($order, ['method' => 'carrier', 'carrier' => 'Test']);
    $line   = SalesReturns::form($order->fresh())['lines'][0];
    $return = SalesReturns::create($order->fresh(), ['lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 1, 'reason' => 'faulty', 'condition' => 'opened']]]);
    $other  = ($this->product)();
    $mine   = $return->lines->first();
    $return = SalesReturns::receive($return, ['lines' => [$mine->uuid => 1], 'extras' => [['product_uuid' => $product->uuid, 'quantity' => 2, 'then' => 'add'], ['product_uuid' => $other->uuid, 'quantity' => 1, 'then' => 'add']]]);
    $lines  = $return->lines->keyBy(fn ($one) => $one->uuid === $mine->uuid ? 'mine' : ($one->is_extra ? 'other' : 'more'));
    expect($return->received_units)->toBe(4)->and((float) $lines['more']->unit_price)->toBe(1000.0)->and($lines['more']->sales_order_item_uuid)->toBe($line['item_uuid'])->and($lines['other']->unit_price)->toBeNull()
        ->and(SalesReturns::returnable($order->fresh())->sum('can'))->toBe(3)
        ->and(SalesReturns::targets($return->fresh())[$mine->uuid]['restock']['name'])->toBe(BinLocation::where('warehouse_uuid', $this->warehouse->uuid)->orderBy('id')->value('bin_number'));
});

test('fulfilment: today is the day at the warehouse, not at the server', function () {
    Illuminate\Support\Carbon::setTestNow('2026-12-17 18:30:00');
    $this->warehouse->forceFill(['timezone' => 'Asia/Singapore']);
    $there = Fulfilment::today($this->warehouse)->format('Y-m-d');
    $this->warehouse->forceFill(['timezone' => null]);
    $here = Fulfilment::today($this->warehouse, 'Asia/Singapore')->format('Y-m-d');
    $none = Fulfilment::today($this->warehouse, 'Nowhere/Else')->format('Y-m-d');
    Illuminate\Support\Carbon::setTestNow();
    expect([$there, $here, $none])->toBe(['2026-12-18', '2026-12-18', '2026-12-17']);
});

test('each Sales route asks for the permission it is about', function (string $method, string $path, ?string $permission) {
    expect(\Fleetbase\Pallet\Http\Middleware\RequirePermission::needed($method, $path))->toBe($permission);
})->with([
    ['GET', 'picking/lists/PL-1', 'view pick-list'],
    ['POST', 'picking/waves', 'create wave'],
    ['POST', 'picking/waves/preview', 'view wave'],
    ['POST', 'picking/waves/WV-1/release', 'update wave'],
    ['POST', 'picking/lists/PL-1/pick', 'pick sales-order'],
    ['POST', 'picking/lists/PL-1/hand-over', 'update pick-list'],
    ['POST', 'packing/SO-1/start', 'pack sales-order'],
    ['POST', 'shipments/order/SO-1', 'ship sales-order'],
    ['POST', 'sales-returns/RMA-1/receive', 'return sales-order'],
    ['POST', 'sales-orders/SO-1/reserve', 'allocate sales-order'],
    ['POST', 'sales-orders/SO-1/cancel-units', 'cancel sales-order'],
    ['POST', 'sales-orders/SO-1/approval', null],
    ['PUT', 'sales-orders/price-lists', 'update setting'],
    ['POST', 'sales-orders/draft', 'create sales-order'],
]);
