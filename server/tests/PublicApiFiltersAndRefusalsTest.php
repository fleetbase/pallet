<?php

use Fleetbase\Pallet\Http\Controllers\Api\v1\BatchController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\BinLocationController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\InventoryController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\ProductController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\ProductVariantController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\PurchaseOrderController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\SalesOrderController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\StockAdjustmentController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\StockTransferController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\WarehouseController;
use Fleetbase\Pallet\Http\Controllers\Api\v1\WarehouseZoneController;
use Fleetbase\Pallet\Http\Requests\CreateSalesOrderRequest;
use Fleetbase\Pallet\Http\Requests\CreateStockAdjustmentRequest;
use Fleetbase\Pallet\Http\Requests\CreateWarehouseRequest;
use Fleetbase\Pallet\Http\Requests\UpdateSalesOrderRequest;
use Fleetbase\Pallet\Http\Requests\UpdateWarehouseRequest;
use Fleetbase\Pallet\Http\Resources\v1\DeletedResource;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Illuminate\Support\Str;

/** One of everything a listing can be filtered by, in a company of its own unless one is given. */
function publicApiSite(?string $company = null): object
{
    $company ??= (string) Str::uuid();
    asCompany($company);
    $own = ['company_uuid' => $company];

    $supplier  = Supplier::create($own + ['name' => 'Supplier ' . uniqid()]);
    $warehouse = Warehouse::create($own + ['name' => 'DC', 'code' => 'PF-' . uniqid()]);
    $zone      = WarehouseZone::create($own + ['name' => 'Zone', 'code' => 'Z-' . uniqid(), 'warehouse_uuid' => $warehouse->uuid]);
    $bin       = BinLocation::create($own + ['bin_number' => 'B-' . uniqid(), 'warehouse_uuid' => $warehouse->uuid, 'zone_uuid' => $zone->uuid]);
    $product   = Product::create($own + ['name' => 'Product', 'sku' => 'PF-' . uniqid(), 'supplier_uuid' => $supplier->uuid]);
    $variant   = ProductVariant::create($own + ['name' => 'Large', 'product_uuid' => $product->uuid]);

    return (object) compact('company', 'supplier', 'warehouse', 'zone', 'bin', 'product', 'variant');
}

function publicApiStock(object $site, array $attributes = []): Inventory
{
    return Inventory::create($attributes + [
        'company_uuid'      => $site->company,
        'product_uuid'      => $site->product->uuid,
        'variant_uuid'      => $site->variant->uuid,
        'supplier_uuid'     => $site->supplier->uuid,
        'warehouse_uuid'    => $site->warehouse->uuid,
        'zone_uuid'         => $site->zone->uuid,
        'bin_location_uuid' => $site->bin->uuid,
        'quantity'          => 5,
        'status'            => 'active',
    ]);
}

function publicApiList(string $controller, array $filters): Illuminate\Support\Collection
{
    $request = publicApiRequest('listing', 'GET', $filters, $controller);

    return (new $controller())->query($request)->collection->map->public_id->sort()->values();
}

test('a refused delete answers 422 with the reason and keeps the record', function (string $part, string $controller, string $reason) {
    $site = publicApiSite();
    publicApiStock($site);
    $record = $site->{$part};

    $response = (new $controller())->delete($record->public_id, publicApiRequest('records/' . $record->public_id, 'DELETE'));

    expect($response->getStatusCode())->toBe(422)
        ->and(array_keys($response->getData(true)))->toBe(['error'])
        ->and($response->getData(true)['error'])->toContain($reason)
        ->and($record::where('uuid', $record->uuid)->exists())->toBeTrue();
})->with([
    'product'      => ['product', ProductController::class, 'still holds 5 units of stock'],
    'warehouse'    => ['warehouse', WarehouseController::class, '5 units are held here'],
    'bin location' => ['bin', BinLocationController::class, 'still holds stock'],
]);

test('a database error during a delete is not reported as a refusal', function () {
    $site = publicApiSite();
    Product::deleting(fn () => Illuminate\Support\Facades\DB::select('select * from no_such_table'));

    try {
        expect(fn () => (new ProductController())->delete($site->product->public_id, publicApiRequest('products', 'DELETE')))
            ->toThrow(Illuminate\Database\QueryException::class);
    } finally {
        Product::flushEventListeners();
        Product::clearBootedModels();
    }
});

test('a delete confirmation names the object as the record itself does', function (string $model, string $object) {
    $record            = new $model();
    $record->public_id = 'record_1';

    expect(resourceArray(new DeletedResource($record), publicApiRequest('records', 'DELETE'))['object'])->toBe($object);
})->with([
    [Product::class, 'product'],
    [ProductVariant::class, 'product_variant'],
    [Warehouse::class, 'warehouse'],
    [WarehouseZone::class, 'warehouse_zone'],
    [BinLocation::class, 'bin_location'],
    [Supplier::class, 'supplier'],
    [PurchaseOrder::class, 'purchase_order'],
    [SalesOrder::class, 'sales_order'],
    [StockTransfer::class, 'stock_transfer'],
]);

test('creating an adjustment returns that adjustment, not the newest one', function () {
    $site    = publicApiSite();
    $product = Product::create(['company_uuid' => $site->company, 'name' => 'Counted', 'sku' => 'PF-' . uniqid()]);

    // another adjustment dated ahead of the one being made: "latest" would return it
    $other = StockAdjustment::create(['company_uuid' => $site->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $site->warehouse->uuid, 'type' => 'add', 'quantity' => 1]);
    StockAdjustment::where('uuid', $other->uuid)->update(['created_at' => now()->addMinute()]);

    $request = publicApiRequest('stock-adjustments', 'POST', ['type' => 'add', 'quantity' => 7, 'product' => $product->public_id, 'warehouse' => $site->warehouse->public_id]);
    $body    = resourceArray((new StockAdjustmentController())->create(CreateStockAdjustmentRequest::createFrom($request)), $request);

    expect($body['id'])->not->toBe($other->public_id)
        ->and($body['quantity'])->toBe(7)
        ->and($body['product'])->toBe($product->public_id)
        ->and($body['warehouse'])->toBe($site->warehouse->public_id)
        ->and($body['inventory'])->not->toBeNull();
});

test('listings filter by the public id of a related record', function (string $controller, Closure $make, array $filters) {
    $company = (string) Str::uuid();
    $site    = publicApiSite($company);
    $other   = publicApiSite($company);
    $wanted  = $make($site);
    $make($other);

    foreach ($filters as $filter => $part) {
        $related = $site->{$part};

        expect(publicApiList($controller, [$filter => $related->public_id])->all())->toBe([$wanted->public_id], "{$filter} by public id")
            ->and(publicApiList($controller, [$filter => $related->uuid])->all())->toBe([$wanted->public_id], "{$filter} by uuid")
            ->and(publicApiList($controller, [$filter => 'no_such_record'])->all())->toBe([], "{$filter} by an unknown id");
    }

    // an id belonging to somebody else finds nothing of ours
    $theirs = publicApiSite();
    asCompany($company);
    foreach ($filters as $filter => $part) {
        expect(publicApiList($controller, [$filter => $theirs->{$part}->public_id])->all())->toBe([]);
    }
})->with([
    'products'          => [ProductController::class, fn ($site) => $site->product, ['supplier' => 'supplier']],
    'product variants'  => [ProductVariantController::class, fn ($site) => $site->variant, ['product' => 'product']],
    'warehouse zones'   => [WarehouseZoneController::class, fn ($site) => $site->zone, ['warehouse' => 'warehouse']],
    'bin locations'     => [BinLocationController::class, fn ($site) => $site->bin, ['warehouse' => 'warehouse', 'zone' => 'zone']],
    'inventory'         => [InventoryController::class, fn ($site) => publicApiStock($site), ['product' => 'product', 'variant' => 'variant', 'supplier' => 'supplier', 'warehouse' => 'warehouse', 'zone' => 'zone', 'bin_location' => 'bin']],
    'batches'           => [BatchController::class, fn ($site) => Batch::create(['company_uuid' => $site->company, 'batch_number' => uniqid(), 'product_uuid' => $site->product->uuid, 'variant_uuid' => $site->variant->uuid]), ['product' => 'product', 'variant' => 'variant']],
    'purchase orders'   => [PurchaseOrderController::class, fn ($site) => PurchaseOrder::create(['company_uuid' => $site->company, 'status' => 'pending', 'supplier_uuid' => $site->supplier->uuid, 'warehouse_uuid' => $site->warehouse->uuid]), ['supplier' => 'supplier', 'warehouse' => 'warehouse']],
    'sales orders'      => [SalesOrderController::class, fn ($site) => SalesOrder::create(['company_uuid' => $site->company, 'status' => 'pending', 'supplier_uuid' => $site->supplier->uuid, 'warehouse_uuid' => $site->warehouse->uuid]), ['supplier' => 'supplier', 'warehouse' => 'warehouse']],
    'stock transfers'   => [StockTransferController::class, fn ($site) => StockTransfer::create(['company_uuid' => $site->company, 'status' => 'pending', 'from_warehouse_uuid' => $site->warehouse->uuid]), ['warehouse' => 'warehouse']],
    'stock adjustments' => [StockAdjustmentController::class, fn ($site) => StockAdjustment::create(['company_uuid' => $site->company, 'type' => 'add', 'quantity' => 1, 'product_uuid' => $site->product->uuid, 'variant_uuid' => $site->variant->uuid, 'warehouse_uuid' => $site->warehouse->uuid]), ['product' => 'product', 'variant' => 'variant', 'warehouse' => 'warehouse']],
]);

test('the low and expired stock views list stock records', function () {
    $site  = publicApiSite();
    $short = publicApiStock($site, ['quantity' => 1, 'min_quantity' => 9]);
    $low   = publicApiStock($site, ['quantity' => 5, 'min_quantity' => 5]);
    $old   = publicApiStock($site, ['quantity' => 50, 'min_quantity' => 5, 'expiry_date_at' => now()->subDay()]);
    publicApiStock($site, ['quantity' => 0, 'min_quantity' => 0]);

    $list = fn (string $view) => (new InventoryController())->query(publicApiRequest('inventory', 'GET', ['view' => $view], InventoryController::class))->collection->map->public_id->all();

    // furthest below its minimum first
    expect($list('low_stock'))->toBe([$short->public_id, $low->public_id])
        ->and($list('expired_stock'))->toBe([$old->public_id]);
});

test('is_active on a new warehouse sets whether it is in service', function (array $input, bool $active, string $status) {
    asCompany((string) Str::uuid());

    $request = publicApiRequest('warehouses', 'POST', $input + ['name' => 'Flagged DC']);
    $body    = resourceArray((new WarehouseController())->create(CreateWarehouseRequest::createFrom($request)), $request);

    expect($body['is_active'])->toBe($active)->and($body['status'])->toBe($status);
})->with([
    'not sent'     => [[], true, 'active'],
    'false'        => [['is_active' => false], false, 'inactive'],
    'true'         => [['is_active' => true], true, 'active'],
    'both, agreed' => [['is_active' => false, 'status' => 'closed'], false, 'closed'],
]);

test('is_active on a warehouse update moves its status', function () {
    $site   = publicApiSite();
    $update = function (array $input) use ($site) {
        $request = publicApiRequest('warehouses/' . $site->warehouse->public_id, 'PUT', $input);

        return (new WarehouseController())->update($site->warehouse->public_id, UpdateWarehouseRequest::createFrom($request));
    };
    $state = fn () => Warehouse::where('uuid', $site->warehouse->uuid)->first()->only(['status', 'is_active']);

    $update(['is_active' => false]);
    expect($state())->toBe(['status' => 'inactive', 'is_active' => false]);

    $update(['is_active' => true]);
    expect($state())->toBe(['status' => 'active', 'is_active' => true]);

    // why it is out of service is not lost to a flag that already agrees
    $update(['status' => 'under-maintenance']);
    $update(['is_active' => false]);
    expect($state())->toBe(['status' => 'under-maintenance', 'is_active' => false]);

    $refused = $update(['is_active' => true, 'status' => 'closed']);
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true)['error'])->toContain('contradict')
        ->and($state())->toBe(['status' => 'under-maintenance', 'is_active' => false]);
});

test('a sales order keeps the order date it is given', function () {
    asCompany((string) Str::uuid());
    $create = function (array $input) {
        $request = publicApiRequest('sales-orders', 'POST', $input);

        return SalesOrder::where('public_id', resourceArray((new SalesOrderController())->create(CreateSalesOrderRequest::createFrom($request)), $request)['id'])->first();
    };

    $order = $create(['order_date_at' => '2026-01-15T09:30:00Z']);
    expect($order->order_date_at->toDateTimeString())->toBe('2026-01-15 09:30:00')
        // stored the way the column takes it, not as the ISO text that was sent
        ->and($order->getRawOriginal('order_date_at'))->toBe('2026-01-15 09:30:00')
        ->and($create([])->order_date_at->isToday())->toBeTrue()
        ->and($create(['order_date_at' => null])->order_date_at->isToday())->toBeTrue();

    $request = publicApiRequest('sales-orders/' . $order->public_id, 'PUT', ['order_date_at' => '2026-02-01']);
    (new SalesOrderController())->update($order->public_id, UpdateSalesOrderRequest::createFrom($request));
    expect($order->fresh()->order_date_at->toDateString())->toBe('2026-02-01');
});
