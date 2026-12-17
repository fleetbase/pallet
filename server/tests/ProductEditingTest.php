<?php

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Http\Controllers\ProductBulkController;
use Fleetbase\Pallet\Http\Controllers\ProductCategoryController;
use Fleetbase\Pallet\Http\Controllers\ProductEditController;
use Fleetbase\Pallet\Http\Controllers\ProductFlowController;
use Fleetbase\Pallet\Http\Controllers\ProductImportController;
use Fleetbase\Pallet\Http\Controllers\StockAdjustmentController;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\ProductFields;
use Fleetbase\Pallet\Support\ProductImport;
use Fleetbase\Pallet\Support\StockAdjustments;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/*
 * Editing one product and the flows that act on it: stock rows made by an adjustment,
 * damaged units and their reversal, the company's own fields, tracking that blocks what
 * has no lot, imports with category paths, and deleting a category with what is under it.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6)]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket ' . Str::random(4), 'sku' => 'S-' . Str::random(8)]);
    $this->stock     = fn (Product $product, int $units, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'status' => 'active']);
    $this->request   = function (array $input = []) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    $this->body = fn ($response) => $response->getData(true);
});

test('product editing: damage is booked on the row and its reversal takes it off again', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 20);

    $adjustment = StockAdjustments::make(['inventory_uuid' => $row->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid], 'damage', 6, $product);
    expect($row->refresh()->quantity)->toBe(14)->and($row->damaged)->toBe(6);

    StockAdjustments::reverse($adjustment);
    expect($row->refresh()->quantity)->toBe(20)->and($row->damaged)->toBe(0);
});

test('product editing: an adjustment makes a new row with its lot, adds to it the next time, and counts it to zero', function () {
    $product = ($this->product)(['is_lot_tracked' => true]);
    $data    = ['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'new_row' => ['lot_number' => 'L-1']];

    StockAdjustments::make($data, 'add', 10, $product);
    StockAdjustments::make($data, 'add', 5, $product);
    $row = Inventory::where('product_uuid', $product->uuid)->sole();
    expect($row->quantity)->toBe(15)->and($row->lot_number)->toBe('L-1')->and((int) Batch::where('product_uuid', $product->uuid)->value('quantity'))->toBe(15);

    StockAdjustments::make(['inventory_uuid' => $row->uuid] + $data, 'correction', 0, $product);
    expect($row->refresh()->quantity)->toBe(0)->and((int) Batch::where('product_uuid', $product->uuid)->value('quantity'))->toBe(0)
        ->and((int) StockTransaction::where('product_uuid', $product->uuid)->sum('quantity'))->toBe(0);
});

test('product editing: a new row is refused where the product may not be stocked, and without the lot it must have', function () {
    $product = ($this->product)(['stocked_in' => [(string) Str::uuid()]]);
    $post    = fn (Product $product) => (new StockAdjustmentController())->createRecord(($this->request)(['stock_adjustment' => ['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'type' => 'add', 'quantity' => 3, 'reason' => 'Found', 'new_row' => ['lot_number' => '', 'bin_location_uuid' => null]]]));

    expect($post($product)->getStatusCode())->toBe(422)->and($post(($this->product)(['is_lot_tracked' => true]))->getStatusCode())->toBe(422)
        ->and(StockAdjustment::where('company_uuid', $this->company)->count())->toBe(0);
});

test('product editing: turning lots on can block rows without one until they get it', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 18);
    $flow    = new ProductFlowController();

    expect($flow->tracking(($this->request)(['flag' => 'is_lot_tracked', 'value' => true]), $product->uuid)->getStatusCode())->toBe(422);
    $flow->tracking(($this->request)(['flag' => 'is_lot_tracked', 'value' => true, 'rest' => 'block']), $product->uuid);
    expect($row->refresh()->status)->toBe('quarantined')->and($product->refresh()->is_lot_tracked)->toBeTrue();

    $row->lot_number = 'KL-1';
    $row->save();
    expect($row->refresh()->status)->toBe('active')->and(data_get($row->meta, 'needs'))->toBeNull();
});

test('product editing: a company field keeps a value per product and goes with a copy', function () {
    $field   = ProductFields::add('Material grade', 'select', ['SS304', 'SS400'], false);
    $product = ($this->product)();
    ProductFields::save($product, [$field->uuid => 'SS400', (string) Str::uuid() => 'nobody']);
    expect(ProductFields::values($product->fresh()))->toBe([$field->uuid => 'SS400']);

    $copy = ($this->body)((new ProductFlowController())->duplicate(($this->request)(['name' => 'Copy', 'sku' => 'C-' . Str::random(8), 'copy' => ['custom']]), $product->uuid));
    expect(ProductFields::values(Product::where('uuid', $copy['uuid'])->sole()))->toBe([$field->uuid => 'SS400']);

    ProductFields::save($product, [$field->uuid => '']);
    expect(ProductFields::values($product->fresh()))->toBe([]);
    expect(($this->body)((new ProductEditController())->removeField($field->uuid))['fields'])->toBe([]);
});

test('product editing: an import makes nested categories, takes company fields and is undone whole', function () {
    $field   = ProductFields::add('HS code', 'text', [], false);
    $sku     = 'I-' . Str::random(8);
    $file    = UploadedFile::fake()->createWithContent('p.csv', "Name,SKU,Category,HS code\nDeck,{$sku},Shelving › Decks,7308.90\n,I-none,Shelving,\n");
    $import  = new ProductImportController();
    $session = ($this->body)($import->upload(($this->request)()->duplicate(null, null, null, null, ['file' => $file])));
    $review  = ($this->body)($import->review(($this->request)(['mapping' => collect($session['columns'])->pluck('field')->all()]), $session['id']));
    expect($review['counts'])->toMatchArray(['new' => 1, 'error' => 1])->and($review['categories'])->toBe(['Shelving › Decks']);

    $done    = ($this->body)($import->commit($session['id']));
    $product = Product::where('sku', $sku)->sole();
    expect($done['summary'])->toMatchArray(['created' => 1, 'failed' => 1, 'categories' => 2])
        ->and($product->category->name)->toBe('Decks')
        ->and(ProductFields::values($product))->toBe([$field->uuid => '7308.90']);

    (new ProductBulkController())->undo($done['id']);
    expect(Product::where('sku', $sku)->exists())->toBeFalse()->and(Category::where('company_uuid', $this->company)->where('for', 'pallet_product')->count())->toBe(0);
});

test('product editing: undoing an import keeps a new product somebody has worked on since', function () {
    $import  = new ProductImportController();
    $skus    = ['U1-' . Str::random(8), 'U2-' . Str::random(8)];
    $file    = UploadedFile::fake()->createWithContent('u.csv', "Name,SKU\nUntouched,{$skus[0]}\nWorked on,{$skus[1]}\n");
    $session = ($this->body)($import->upload(($this->request)()->duplicate(null, null, null, null, ['file' => $file])));
    $import->review(($this->request)(['mapping' => ['name', 'sku']]), $session['id']);
    $done = ($this->body)($import->commit($session['id']));

    Product::where('sku', $skus[1])->update(['description' => 'Checked by hand', 'updated_at' => now()->addMinute()]);
    $undone = ($this->body)((new ProductBulkController())->undo($done['id']));

    expect($undone['kept'])->toHaveCount(1)
        ->and(Product::where('sku', $skus[0])->exists())->toBeFalse()
        ->and(Product::where('sku', $skus[1])->exists())->toBeTrue();
});

test('product editing: only updating skips new products, and an unknown category can stop a row', function () {
    $known   = ($this->product)(['name' => 'Known']);
    $session = fn (array $options) => new Fleetbase\Pallet\Models\ChangeSet(['rows' => [['New thing', 'N-1', 'Nowhere'], ['Renamed', $known->sku, '']], 'meta' => ['mapping' => ['name', 'sku', 'category'], 'options' => $options]]);

    expect(collect(ProductImport::review($session(['mode' => 'update_only'])))->pluck('action')->all())->toBe(['skip', 'update'])
        ->and(collect(ProductImport::review($session(['mode' => 'update', 'unknown_categories' => 'error'])))->pluck('action')->all())->toBe(['error', 'update']);
});

test('product editing: deleting a category can take its subcategories, and leaves no product behind', function () {
    $category = fn (string $name, ?string $parent = null) => Category::create(['company_uuid' => $this->company, 'name' => $name, 'for' => 'pallet_product', 'parent_uuid' => $parent]);
    $top      = $category('Shelving');
    $under    = $category('Brackets', $top->uuid);
    $other    = $category('Other');
    $product  = ($this->product)(['category_uuid' => $under->uuid]);

    $preview = ($this->body)((new ProductCategoryController())->remove(($this->request)(['children_to' => 'delete', 'products_to' => $other->uuid, 'dry_run' => true]), $top->uuid));
    expect($preview)->toMatchArray(['products' => 0, 'under' => 1, 'deleted' => 2]);
    (new ProductCategoryController())->remove(($this->request)(['children_to' => 'delete', 'products_to' => $other->uuid]), $top->uuid);
    expect($product->refresh()->category_uuid)->toBe($other->uuid)->and(Category::whereIn('uuid', [$top->uuid, $under->uuid])->count())->toBe(0);
});
