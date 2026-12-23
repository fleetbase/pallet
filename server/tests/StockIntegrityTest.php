<?php

use Fleetbase\Pallet\Http\Controllers\InventoryController;
use Fleetbase\Pallet\Http\Controllers\SalesOrderController;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\StockTransferItem;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/*
 * Stock that ships, moves or is deleted must leave every figure about it true: the
 * order's holds, the lot that travelled, and the ledger row that names the stock.
 */
function integrityFixture(): array
{
    $company = (string) Str::uuid();
    session(['company' => $company]);
    $warehouse = Warehouse::create(['company_uuid' => $company, 'name' => 'A', 'code' => 'A-' . uniqid()]);
    $product   = Product::create(['company_uuid' => $company, 'name' => 'Bracket', 'sku' => 'B-' . uniqid()]);
    $row       = fn (int $quantity, array $more = []) => Inventory::create(array_merge(['company_uuid' => $company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $warehouse->uuid, 'quantity' => $quantity, 'status' => 'active'], $more));
    $order     = function (int $quantity) use ($company, $warehouse, $product) {
        $order = SalesOrder::create(['company_uuid' => $company, 'warehouse_uuid' => $warehouse->uuid, 'status' => 'pending']);
        $item  = SalesOrderItem::create(['company_uuid' => $company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'quantity' => $quantity, 'quantity_fulfilled' => 0, 'status' => 'pending']);

        return [$order, $item];
    };
    $hold = function (SalesOrder $order, Inventory $row, int $quantity) use ($company, $product, $warehouse) {
        $row->reserve($quantity);

        return InventoryReservation::create(['company_uuid' => $company, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $warehouse->uuid, 'sales_order_uuid' => $order->uuid, 'quantity' => $quantity, 'type' => 'hard']);
    };

    return compact('company', 'warehouse', 'product', 'row', 'order', 'hold');
}

function shipLine(SalesOrder $order, SalesOrderItem $item, int $quantity)
{
    return (new SalesOrderController())->fulfill(Request::create('/', 'POST', ['items' => [['uuid' => $item->uuid, 'quantity_fulfilled' => $quantity]]]), $order->uuid);
}

test('shipping an order uses up its hold', function () {
    $f              = integrityFixture();
    $row            = $f['row'](20);
    [$order, $item] = $f['order'](12);
    $hold           = $f['hold']($order, $row, 12);

    shipLine($order, $item, 12);

    expect($hold->fresh()->status)->toBe('fulfilled')
        ->and((int) $row->fresh()->reserved_quantity)->toBe(0)
        ->and((int) $row->fresh()->quantity)->toBe(8);
});

test('a part shipment keeps the rest held, and the order ending releases it', function () {
    $f              = integrityFixture();
    $row            = $f['row'](20);
    [$order, $item] = $f['order'](12);
    $hold           = $f['hold']($order, $row, 12);

    shipLine($order, $item, 5);
    expect((int) $hold->fresh()->quantity)->toBe(7)
        ->and((int) $row->fresh()->reserved_quantity)->toBe(7);

    (new SalesOrderController())->closeShort(Request::create('/', 'POST'), $order->uuid);
    expect($hold->fresh()->status)->toBe('released')
        ->and((int) $row->fresh()->reserved_quantity)->toBe(0)
        ->and((int) $row->fresh()->available_quantity)->toBe(15);
});

test('an order never ships stock another order holds, and a refusal moves nothing', function () {
    $f              = integrityFixture();
    $row            = $f['row'](10);
    [$first]        = $f['order'](8);
    $hold           = $f['hold']($first, $row, 8);
    [$order, $item] = $f['order'](5);

    $response = shipLine($order, $item, 5);

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['insufficient_stock'][0]['available'])->toBe(2)
        ->and((int) $row->fresh()->quantity)->toBe(10)
        ->and($hold->fresh()->status)->toBe('active');
});

test('a line ships from as many rows as it takes, earliest expiry first', function () {
    $f              = integrityFixture();
    $late           = $f['row'](6, ['expiry_date_at' => now()->addYear()]);
    $soon           = $f['row'](4, ['expiry_date_at' => now()->addMonth()]);
    [$order, $item] = $f['order'](7);

    shipLine($order, $item, 7);

    expect((int) $soon->fresh()->quantity)->toBe(0)
        ->and((int) $late->fresh()->quantity)->toBe(3)
        ->and($order->fresh()->status)->toBe('fulfilled');
});

test('a transfer takes the lot it names and lands it on the same lot', function () {
    $f = integrityFixture();
    $f['row'](10, ['lot_number' => 'L-1']);
    $named = $f['row'](10, ['lot_number' => 'L-2']);
    $to    = Warehouse::create(['company_uuid' => $f['company'], 'name' => 'B', 'code' => 'B-' . uniqid()]);
    $move  = StockTransfer::create(['company_uuid' => $f['company'], 'from_warehouse_uuid' => $f['warehouse']->uuid, 'to_warehouse_uuid' => $to->uuid, 'status' => 'approved']);
    StockTransferItem::create(['company_uuid' => $f['company'], 'stock_transfer_uuid' => $move->uuid, 'product_uuid' => $f['product']->uuid, 'quantity' => 4, 'lot_number' => 'L-2']);

    $move->fresh()->ship();
    $move->fresh()->receive();

    expect((int) $named->fresh()->quantity)->toBe(6)
        ->and(Inventory::where('warehouse_uuid', $to->uuid)->get()->map(fn ($row) => [$row->lot_number, (int) $row->quantity])->all())->toBe([['L-2', 4]]);
});

test('a transfer across lots keeps each lot, and cancelling puts units back where they were', function () {
    $f    = integrityFixture();
    $one  = $f['row'](3, ['lot_number' => 'L-1', 'expiry_date_at' => now()->addMonth()]);
    $two  = $f['row'](5, ['lot_number' => 'L-2', 'expiry_date_at' => now()->addYear()]);
    $to   = Warehouse::create(['company_uuid' => $f['company'], 'name' => 'B', 'code' => 'B-' . uniqid()]);
    $make = function () use ($f, $to) {
        $move = StockTransfer::create(['company_uuid' => $f['company'], 'from_warehouse_uuid' => $f['warehouse']->uuid, 'to_warehouse_uuid' => $to->uuid, 'status' => 'approved']);
        StockTransferItem::create(['company_uuid' => $f['company'], 'stock_transfer_uuid' => $move->uuid, 'product_uuid' => $f['product']->uuid, 'quantity' => 5]);

        return $move;
    };

    $cancelled = $make();
    $cancelled->fresh()->ship();
    $cancelled->fresh()->cancel();
    expect((int) $one->fresh()->quantity)->toBe(3)->and((int) $two->fresh()->quantity)->toBe(5);

    $move = $make();
    $move->fresh()->ship();
    $item = $move->items()->first();
    $move->fresh()->receive([$item->uuid => 4]);

    expect(Inventory::where('warehouse_uuid', $to->uuid)->orderBy('lot_number')->get()->map(fn ($row) => [$row->lot_number, (int) $row->quantity])->all())
        ->toBe([['L-1', 3], ['L-2', 1]])
        ->and((int) data_get($move->fresh()->meta, 'missing'))->toBe(1);
});

test('a stock row with units on it cannot be deleted, and the ledger still names a deleted one', function () {
    $f   = integrityFixture();
    $row = $f['row'](2);

    expect(fn () => $row->delete())->toThrow(RuntimeException::class);

    $row->deduct(2, 'adjusted');
    $row->delete();

    expect(StockTransaction::where('inventory_uuid', $row->uuid)->first()->inventory?->uuid)->toBe($row->uuid);
});

test('only a lot-tracked product or a typed number gives new stock a lot', function () {
    $f   = integrityFixture();
    $add = fn (array $more = []) => (new InventoryController())->createRecord(Request::create('/', 'POST', ['inventory' => array_merge(['product_uuid' => $f['product']->uuid, 'warehouse_uuid' => $f['warehouse']->uuid, 'quantity' => 1], $more)]));

    $add();
    expect(Inventory::where('product_uuid', $f['product']->uuid)->first()->batch_uuid)->toBeNull();

    $add(['batch' => ['batch_number' => 'L-9']]);
    expect(Inventory::where('product_uuid', $f['product']->uuid)->whereNotNull('batch_uuid')->first()->batch->batch_number)->toBe('L-9');
});
