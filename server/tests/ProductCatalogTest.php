<?php

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Http\Controllers\ProductBulkController;
use Fleetbase\Pallet\Http\Controllers\ProductCategoryController;
use Fleetbase\Pallet\Http\Controllers\ProductController;
use Fleetbase\Pallet\Http\Controllers\ProductFlowController;
use Fleetbase\Pallet\Http\Controllers\ProductImportController;
use Fleetbase\Pallet\Http\Controllers\ProductSupplierController;
use Fleetbase\Pallet\Http\Controllers\StockAdjustmentController;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Barcode;
use Fleetbase\Pallet\Support\ProductImport;
use Fleetbase\Pallet\Support\ProductVariants;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/*
 * The product screens' server: bulk changes that can be undone, import and export, codes,
 * variants made from options, kits, tracking with stock, archive and delete, approvals.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6)]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket ' . Str::random(4), 'sku' => 'S-' . Str::random(8)]);
    $this->stock     = fn (Product $product, int $units, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'status' => 'active']);
});

function ask(array $input = []): Request
{
    $request = Request::create('/', 'POST', $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

function said($response): array
{
    return $response->getData(true);
}

test('a bulk price change previews, applies per product and is undone', function () {
    $priced = ($this->product)(['unit_price' => 1000, 'unit_cost' => 500]);
    $none   = ($this->product)();
    $change = ['ids' => [$priced->uuid, $none->uuid], 'changes' => ['price' => ['field' => 'unit_price', 'mode' => 'increase', 'unit' => 'percent', 'value' => 10]]];
    $bulk   = new ProductBulkController();

    $preview = said($bulk->update(ask($change + ['dry_run' => true])));
    expect($preview['summary'])->toBe(['changed' => 1, 'skipped' => 1, 'failed' => 0])
        ->and((float) $priced->fresh()->unit_price)->toBe(1000.0);

    $done = said($bulk->update(ask($change)));
    expect((float) $priced->fresh()->unit_price)->toBe(1100.0);

    $undone = said($bulk->undo($done['change_set']['id']));
    expect($undone['undone'])->toBe(1)->and((float) $priced->fresh()->unit_price)->toBe(1000.0);
});

test('undo leaves a product someone edited since', function () {
    $product = ($this->product)(['reorder_point' => 1]);
    $bulk    = new ProductBulkController();
    $done    = said($bulk->update(ask(['ids' => [$product->uuid], 'changes' => ['reorder_point' => 40, 'tags' => ['add' => ['steel']]]])));
    expect($product->fresh()->tags)->toBe(['steel']);

    $product->fresh()->forceFill(['reorder_point' => 55])->save();
    expect(said($bulk->undo($done['change_set']['id']))['kept'][0]['reason'])->toBe('it was edited since')
        ->and($product->fresh()->reorder_point)->toBe(55);
});

test('bulk delete answers per product instead of stopping at the first refusal', function () {
    $full  = ($this->product)();
    $empty = ($this->product)();
    ($this->stock)($full, 5);

    $result = said((new ProductBulkController())->end(ask(['ids' => [$full->uuid, $empty->uuid], 'action' => 'delete'])));
    expect($result['summary'])->toBe(['changed' => 1, 'skipped' => 0, 'failed' => 1])
        ->and(Product::find($full->uuid))->not->toBeNull()
        ->and(Product::find($empty->uuid))->toBeNull();

    said((new ProductBulkController())->undo($result['change_set']['id']));
    expect(Product::find($empty->uuid))->not->toBeNull();
});

test('a product on an open order cannot be deleted or archived', function () {
    $product = ($this->product)();
    $order   = SalesOrder::create(['company_uuid' => $this->company, 'status' => 'pending']);
    SalesOrderItem::create(['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'quantity' => 2]);

    expect(fn () => $product->delete())->toThrow(RuntimeException::class, '1 open sales order')
        ->and((new ProductFlowController())->archive($product->uuid)->getStatusCode())->toBe(422);
});

test('archiving releases a hold whose order ended, and restoring brings the status back', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 20);
    $order   = SalesOrder::create(['company_uuid' => $this->company, 'status' => 'pending']);
    $row->reserve(12);
    $hold = InventoryReservation::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'sales_order_uuid' => $order->uuid, 'quantity' => 12, 'status' => 'active', 'type' => 'hard']);
    SalesOrder::where('uuid', $order->uuid)->update(['status' => 'fulfilled']);

    $flow = new ProductFlowController();
    expect(said($flow->archive($product->uuid))['released'])->toBe(1)
        ->and($hold->fresh()->status)->toBe('released')
        ->and((int) $row->fresh()->reserved_quantity)->toBe(0);
    expect(said($flow->restore($product->uuid))['status'])->toBe('active');
});

test('counts and the list agree on every view', function () {
    ($this->product)(['unit_price' => 100, 'barcode' => '1']);
    $low = ($this->product)(['reorder_point' => 10]);
    ($this->stock)($low, 5);
    ($this->product)(['status' => 'archived']);

    $counts = said((new ProductController())->counts(ask()));
    expect($counts['total'])->toBe(2)->and($counts['archived'])->toBe(1)
        ->and($counts['groups']['low_stock'])->toBe(1)->and($counts['groups']['unbinned'])->toBe(1)
        ->and($counts['groups']['in_stock'])->toBe(1)->and($counts['groups']['no_price'])->toBe(1)->and($counts['groups']['no_barcode'])->toBe(1)
        ->and($counts['on_hand'])->toBe(5);
});

test('codes: check digits, what is taken and the next free ones', function () {
    expect(Barcode::problem('4710000000012')['suggestion'])->toBe('4710000000011')
        ->and(Barcode::problem('4710000000011'))->toBeNull()
        ->and(Barcode::problem('INTERNAL-9'))->toBeNull();

    ($this->product)(['sku' => 'SSB-1001', 'name' => 'Steel Bracket']);
    ($this->product)(['sku' => 'SSB-1002']);
    $answer = said((new ProductFlowController())->check(ask(['sku' => 'SSB-1001', 'barcode' => '4710000000012'])));
    expect($answer['sku']['available'])->toBeFalse()->and($answer['sku']['used_by']['name'])->toBe('Steel Bracket')->and($answer['sku']['suggestion'])->toBe('SSB-1003')
        ->and($answer['barcode']['problem'])->toContain('end in 1');

    [$first, $second] = Barcode::generate(2);
    expect(Barcode::problem($first))->toBeNull()->and($second)->not->toBe($first)->and(strlen($first))->toBe(13);
    expect(said((new ProductFlowController())->nextCodes(ask()))['sku'])->toBe('PRD-0001');
});

test('an import reviews every row, applies the good ones and can be undone', function () {
    $live = ($this->product)(['sku' => 'SSB-1001', 'name' => 'Steel Bracket', 'unit_price' => 300]);
    $csv  = "Product name,SKU,EAN,Category,Price,L x W x H,Colour\n"
        . "Steel Bracket,SSB-1001,,Brackets,S\$4.80,30 x 20 x 10,red\n"
        . "Corner Brace,CRN-1,4710000000011,Brackets,\"1,250.50\",,\n"
        . "Corner Brace 2,CRN-1,,,5,,\n"
        . "Bad Code,BAD-1,4710000000012,,five,,\n";
    $import  = new ProductImportController();
    $request = ask();
    $request->files->set('file', UploadedFile::fake()->createWithContent('supplier.csv', $csv));
    $session = said($import->upload($request));
    expect(collect($session['columns'])->pluck('field')->all())->toBe(['name', 'sku', 'barcode', 'category', 'unit_price', 'dimensions', null]);

    $review = said($import->review(ask(['options' => ['currency' => 'SGD']]), $session['id']));
    expect(collect($review['rows'])->pluck('action')->all())->toBe(['update', 'new', 'error', 'error'])
        ->and($review['rows'][2]['errors'][0]['message'])->toContain('row 3')
        ->and(collect($review['rows'][3]['errors'])->pluck('field')->all())->toBe(['barcode', 'unit_price']);

    $result = said($import->commit($session['id']));
    $made   = Product::where('company_uuid', $this->company)->where('sku', 'CRN-1')->first();
    expect($result['summary'])->toMatchArray(['created' => 1, 'changed' => 1, 'failed' => 2, 'categories' => 1])
        ->and((float) $made->unit_price)->toBe(125050.0)->and((float) $live->fresh()->unit_price)->toBe(480.0)
        ->and((float) $live->fresh()->length)->toBe(30.0)
        ->and(Category::where('uuid', $made->category_uuid)->value('for'))->toBe('pallet_product');

    said((new ProductBulkController())->undo($result['id']));
    expect((float) $live->fresh()->unit_price)->toBe(300.0)->and(Product::find($made->uuid))->toBeNull();
});

test('numbers are read however the sheet wrote them', function (string $raw, ?float $number) {
    expect(ProductImport::number($raw))->toBe($number);
})->with([['S$1,234.50', 1234.5], ['1.234,50', 1234.5], ['4,80', 4.8], ['1,250', 1250.0], ['USD 12', 12.0], ['2.5 kg', 2.5], ['five', null], ['4.8O', null]]);

test('the list exports with stock and prices in major units', function () {
    $product = ($this->product)(['name' => '=SUM(A1)', 'unit_price' => 480]);
    ($this->stock)($product, 7);
    $response = (new ProductImportController())->export(ask(['ids' => [$product->uuid], 'columns' => ['name', 'on_hand', 'unit_price'], 'stock' => 'warehouse']));
    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain('Name,"Unit price","On hand",Warehouse')->toContain("'=SUM(A1),4.8,7,SDC");

    $response = (new ProductImportController())->export(ask(['ids' => [$product->uuid], 'columns' => ['name', 'on_hand'], 'stock' => 'location', 'variants' => true]));
    ob_start();
    $response->sendContent();
    expect(ob_get_clean())->toContain('Warehouse,Location,Lot')->toContain('7,SDC,Unbinned,');
});

test('variants are generated with the stock the product held', function () {
    $product = ($this->product)(['sku' => 'KIT']);
    ($this->stock)($product, 30, ['lot_number' => 'L1']);
    $options = [['name' => 'Finish', 'values' => [['value' => 'Black'], ['value' => 'White']]]];
    $rows    = [['name' => 'Black', 'sku' => 'KIT-BLK', 'option_values' => ['Finish' => 'Black']], ['name' => 'White', 'sku' => 'KIT-WHT', 'option_values' => ['Finish' => 'White']]];

    $clash = ProductVariants::generate($product, $options, [$rows[0], ['sku' => 'KIT'] + $rows[1]], [], false);
    expect($clash['problems'][0]['message'])->toContain('is used by')->and($clash['created'])->toBe([]);

    $made = ProductVariants::generate($product, $options, $rows, ['mode' => 'split', 'split' => [10, 5]], false);
    expect($made['moved'])->toBe(15)
        ->and((int) Inventory::where('variant_uuid', $made['created'][0])->sum('quantity'))->toBe(10)
        ->and(Inventory::where('variant_uuid', $made['created'][0])->value('lot_number'))->toBe('L1')
        ->and((int) $product->inventories()->sum('quantity'))->toBe(30)
        ->and($product->fresh()->has_variants)->toBeTrue()
        ->and(StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'reassigned')->sum('quantity'))->toEqual(0);

    $kept = ProductVariants::remove($product->fresh(), $made['created'])['kept'];
    expect($kept)->toHaveCount(2);
});

test('a sheet of variant edits refuses a bad cell and can save the rest', function () {
    $product = ($this->product)();
    $one     = ProductVariant::create(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'name' => 'One', 'sku' => 'V-1']);
    $two     = ProductVariant::create(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'name' => 'Two', 'sku' => 'V-2']);
    $rows    = [['uuid' => $one->uuid, 'unit_price' => 500], ['uuid' => $two->uuid, 'unit_price' => 600, 'barcode' => '4710000000012']];

    expect(ProductVariants::edit($product, $rows, false, false)['saved'])->toBe(0);
    $saved = ProductVariants::edit($product, $rows, false, true);
    expect($saved['saved'])->toBe(2)->and((float) $two->fresh()->unit_price)->toBe(600.0)->and($two->fresh()->barcode)->toBeNull();
});

test('a kit is converted, built and taken apart with both sides in the ledger', function () {
    $kit   = ($this->product)(['name' => 'Bay kit']);
    $shelf = ($this->product)(['name' => 'Shelf']);
    $row   = ($this->stock)($shelf, 10);
    $flow  = new ProductFlowController();

    $result = said($flow->convertToKit(ask(['components' => [['component' => $shelf->uuid, 'quantity' => 3]]]), $kit->uuid));
    expect($result['buildable'])->toBe(3)->and($result['limited_by'])->toBe('Shelf')->and($kit->fresh()->is_kit)->toBeTrue();
    expect($flow->convertToKit(ask(['components' => [['component' => $kit->uuid, 'quantity' => 1]]]), $shelf->uuid)->getStatusCode())->toBe(422);

    $flow->assemble(ask(['quantity' => 2, 'warehouse' => $this->warehouse->uuid]), $kit->uuid);
    expect((int) $row->fresh()->quantity)->toBe(4)->and((int) $kit->inventories()->sum('quantity'))->toBe(2);
    expect($flow->assemble(ask(['quantity' => 2, 'warehouse' => $this->warehouse->uuid]), $kit->uuid)->getStatusCode())->toBe(422);

    $flow->disassemble(ask(['quantity' => 1, 'warehouse' => $this->warehouse->uuid]), $kit->uuid);
    expect((int) $row->fresh()->quantity)->toBe(7)->and((int) $kit->inventories()->sum('quantity'))->toBe(1);
});

test('turning lots on asks for a lot for every row without one', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 18);
    $flow    = new ProductFlowController();
    expect($flow->tracking(ask(['flag' => 'is_lot_tracked', 'value' => true]), $product->uuid)->getStatusCode())->toBe(422)
        ->and($product->fresh()->is_lot_tracked)->toBeFalsy();

    $flow->tracking(ask(['flag' => 'is_lot_tracked', 'value' => true, 'lots' => [$row->uuid => ['number' => 'L-9']]]), $product->uuid);
    expect($product->fresh()->is_lot_tracked)->toBeTruthy()->and($row->fresh()->lot_number)->toBe('L-9')
        ->and((int) Batch::where('product_uuid', $product->uuid)->value('quantity'))->toBe(18);
});

test('availability says enough, short, or where else it is', function () {
    $product = ($this->product)();
    $other   = Warehouse::create(['company_uuid' => $this->company, 'name' => 'KL', 'code' => 'K' . Str::random(6)]);
    ($this->stock)($product, 10);
    ($this->stock)($product, 30, ['warehouse_uuid' => $other->uuid]);
    $flow  = new ProductFlowController();
    $check = fn (int $quantity) => said($flow->availability(ask(['quantity' => $quantity, 'warehouse' => $this->warehouse->uuid]), $product->uuid));
    expect($check(8)['result'])->toBe('enough')->and($check(8)['allocation'][0]['take'])->toBe(8)
        ->and($check(25)['result'])->toBe('elsewhere')->and($check(25)['shortfall'])->toBe(15)
        ->and($check(90)['result'])->toBe('short');
});

test('a product is bought from several suppliers and the preferred one is its supplier', function () {
    $product = ($this->product)();
    $first   = Supplier::create(['company_uuid' => $this->company, 'name' => 'Pacific Steel']);
    $second  = Supplier::create(['company_uuid' => $this->company, 'name' => 'Harbour']);
    $product->forceFill(['supplier_uuid' => $first->uuid])->save();
    $terms = new ProductSupplierController();
    expect(said($terms->index($product->uuid))['suppliers'][0])->toMatchArray(['name' => 'Pacific Steel', 'is_preferred' => true]);

    $rows = said($terms->store(ask(['supplier' => $second->uuid, 'supplier_sku' => 'HB-1', 'lead_time_days' => 5]), $product->uuid))['suppliers'];
    expect($rows)->toHaveCount(2);
    $terms->update(ask(['is_preferred' => true]), $product->uuid, $rows[1]['id']);
    expect($product->fresh()->supplier_uuid)->toBe($second->uuid);
    $terms->destroy($product->uuid, $rows[1]['id']);
    expect($product->fresh()->supplier_uuid)->toBe($first->uuid);
});

test('a duplicate takes what was asked for and never stock or the barcode', function () {
    $product = ($this->product)(['sku' => 'SSB-1', 'barcode' => 'B1', 'unit_price' => 500, 'reorder_point' => 4]);
    ($this->stock)($product, 5);
    ProductVariant::create(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'name' => 'Black', 'sku' => 'SSB-1-BLK']);
    $made = said((new ProductFlowController())->duplicate(ask(['name' => 'Copy', 'sku' => 'SSB-2', 'copy' => ['pricing', 'variants']]), $product->uuid));
    $copy = Product::find($made['uuid']);
    expect($copy->status)->toBe('draft')->and((float) $copy->unit_price)->toBe(500.0)->and($copy->barcode)->toBeNull()->and((int) $copy->reorder_point)->toBe(0)
        ->and($copy->total_stock)->toBe(0)->and($copy->variants->pluck('sku')->all())->toBe(['SSB-2-BLK']);
});

test('categories nest three deep, and deleting one says where what is in it goes', function () {
    $tree = new ProductCategoryController();
    $root = said($tree->store(ask(['name' => 'Shelving', 'sku_prefix' => 'SHV'])))['category'];
    $mid  = said($tree->store(ask(['name' => 'Brackets', 'parent_uuid' => $root['uuid']])))['category'];
    $leaf = said($tree->store(ask(['name' => 'Corner', 'parent_uuid' => $mid['uuid']])))['category'];
    expect($root['sku_prefix'])->toBe('SHV')
        ->and($tree->store(ask(['name' => 'Too deep', 'parent_uuid' => $leaf['uuid']]))->getStatusCode())->toBe(422)
        ->and($tree->move(ask(['parent_uuid' => $leaf['uuid']]), $root['uuid'])->getStatusCode())->toBe(422);

    $product = ($this->product)(['category_uuid' => $mid['uuid']]);
    $preview = said($tree->remove(ask(['products_to' => $root['uuid'], 'dry_run' => true]), $mid['uuid']));
    expect($preview['products'])->toBe(1)->and($preview['children_to'])->toBe('Shelving');
    $tree->remove(ask(['products_to' => $root['uuid']]), $mid['uuid']);
    expect($product->fresh()->category_uuid)->toBe($root['uuid'])->and(Category::where('uuid', $leaf['uuid'])->value('parent_uuid'))->toBe($root['uuid']);
});

test('an adjustment over the limit waits, posts on approval, and is reversed by its opposite', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 100);
    $posts   = new StockAdjustmentController();
    $posts->createRecord(ask(['stock_adjustment' => ['product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'type' => 'remove', 'quantity' => 60, 'reason_code' => 'Damaged', 'note' => 'Forklift']]));
    $asked = StockAdjustment::where('product_uuid', $product->uuid)->first();
    expect($asked->status)->toBe('pending')->and((int) $row->fresh()->quantity)->toBe(100);

    $posts->approve($asked->uuid);
    expect($asked->fresh()->status)->toBe('posted')->and((int) $row->fresh()->quantity)->toBe(40);

    $posts->reverse($asked->uuid);
    expect((int) $row->fresh()->quantity)->toBe(100)
        ->and($posts->reverse($asked->uuid)->getStatusCode())->toBe(422);

    $posts->createRecord(ask(['stock_adjustment' => ['product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'type' => 'remove', 'quantity' => 70]]));
    $second = StockAdjustment::where('product_uuid', $product->uuid)->where('status', 'pending')->first();
    $posts->reject(ask(['reason' => 'Count again']), $second->uuid);
    expect($second->fresh()->status)->toBe('rejected')->and((int) $row->fresh()->quantity)->toBe(100);
});
