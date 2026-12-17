<?php

use Fleetbase\Pallet\Http\Controllers\ProductFlowController;
use Fleetbase\Pallet\Http\Controllers\ProductKitComponentController;
use Fleetbase\Pallet\Http\Controllers\ProductSupplierController;
use Fleetbase\Pallet\Http\Controllers\ProductVariantController;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Kits;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\ProductVariants;
use Fleetbase\Storefront\Support\Pallet\ProductLink as StorefrontLink;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What the product document's tabs rest on: one ledger grouped one way, options that can
 * change under variants that exist, kits built to a variant, supplier rules, link rules.
 */
beforeEach(function () {
    // Core's comments table is not part of the test schema.
    if (!Schema::hasTable('comments')) {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type'] as $column) {
                $table->string($column)->nullable();
            }
            $table->text('content')->nullable();
            $table->json('tags')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6)]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket ' . Str::random(4), 'sku' => 'S-' . Str::random(8)]);
    $this->stock     = fn (Product $product, int $units, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'status' => 'active']);
    $this->ask       = function (array $input = []) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    $this->variants = function (Product $product) {
        $options = [['name' => 'Finish', 'values' => [['value' => 'Zinc', 'code' => 'ZN'], ['value' => 'Black', 'code' => 'BK']]]];
        $rows    = [['name' => 'Zinc', 'sku' => $product->sku . '-ZN', 'option_values' => ['Finish' => 'Zinc']], ['name' => 'Black', 'sku' => $product->sku . '-BK', 'option_values' => ['Finish' => 'Black']]];

        return ProductVariants::generate($product, $options, $rows, [], false)['created'];
    };
});

test('movements and the timeline put a ledger row in the same group', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 20);
    $row->reserve(4);
    $row->fresh()->deduct(3, 'transferred', ['reference_number' => 'TR-1']);
    $row->fresh()->add(2, 'adjusted', ['reason' => 'Found', 'adjustment_type' => 'add']);
    $flow = new ProductFlowController();

    $ledger = $flow->movements(($this->ask)(), $product->uuid)->getData(true);
    expect($ledger['counts'])->toBe(['receipts' => 1, 'fulfilment' => 0, 'transfers' => 1, 'adjustments' => 1, 'holds' => 1])
        ->and($ledger['all'])->toBe(4);
    $transfers = $flow->movements(($this->ask)(['type' => 'transfers']), $product->uuid)->getData(true)['movements'];
    expect($transfers)->toHaveCount(1)->and($transfers[0])->toMatchArray(['reference' => 'TR-1', 'quantity' => -3, 'group' => 'transfers']);

    $flow->comment(($this->ask)(['content' => 'Relabel KL']), $product->uuid);
    $all = $flow->activity(($this->ask)(), $product->uuid)->getData(true);
    expect($all['groups'])->toMatchArray(['receipts' => 1, 'transfers' => 1, 'holds' => 1, 'comments' => 1])
        ->and($all['all'])->toBe(ProductTimeline::count($product));
    expect($flow->activity(($this->ask)(['query' => 'relabel']), $product->uuid)->getData(true)['events'])->toHaveCount(1)
        ->and($flow->activity(($this->ask)(['groups' => 'holds,transfers']), $product->uuid)->getData(true)['total'])->toBe(2);
});

test('options are renamed under their variants, and a value in stock cannot be taken away', function () {
    $product        = ($this->product)(['sku' => 'OPT-' . Str::random(5)]);
    [$zinc, $black] = ($this->variants)($product);
    ($this->stock)($product, 5, ['variant_uuid' => $black]);

    ProductVariants::saveOptions($product->fresh(), [['name' => 'Coating', 'was' => 'Finish', 'values' => [['value' => 'Galvanised', 'was' => 'Zinc'], ['value' => 'Black', 'was' => 'Black']]], ['name' => 'Length', 'values' => [['value' => '300 mm']]]], false);
    expect(ProductVariant::find($zinc)->option_values)->toEqual(['Coating' => 'Galvanised', 'Length' => '300 mm'])
        ->and(ProductVariant::find($zinc)->name)->toBe('Galvanised · 300 mm');

    $without = [['name' => 'Coating', 'was' => 'Coating', 'values' => [['value' => 'Galvanised', 'was' => 'Galvanised']]], ['name' => 'Length', 'was' => 'Length', 'values' => [['value' => '300 mm', 'was' => '300 mm']]]];
    expect(ProductVariants::saveOptions($product->fresh(), $without, true)['blocked'])->toContain('holds 5 units');
    expect((new ProductVariantController())->saveOptions(($this->ask)(['options' => $without]), $product->uuid)->getStatusCode())->toBe(422)
        ->and(ProductVariant::where('product_uuid', $product->uuid)->count())->toBe(2);
});

test('generating more variants gives the ones there the new option and refuses a combination twice', function () {
    $product = ($this->product)(['sku' => 'GEN-' . Str::random(5)]);
    [$zinc]  = ($this->variants)($product);
    $options = [['name' => 'Length', 'values' => [['value' => '300 mm'], ['value' => '400 mm']]], ['name' => 'Finish', 'values' => [['value' => 'Zinc'], ['value' => 'Black']]]];
    $made    = ProductVariants::generate($product->fresh(), $options, [['name' => '400 mm · Zinc', 'option_values' => ['Length' => '400 mm', 'Finish' => 'Zinc']]], [], false);
    expect($made['created'])->toHaveCount(1)->and(ProductVariant::find($zinc)->option_values)->toEqual(['Length' => '300 mm', 'Finish' => 'Zinc']);

    $again = ProductVariants::generate($product->fresh(), $options, [['name' => 'Again', 'option_values' => ['Finish' => 'Zinc', 'Length' => '400 mm']]], [], true);
    expect($again['problems'][0]['message'])->toBe('This combination already exists.');
});

test('a kit is built to one of its variants, and never from a kit that holds it deeper down', function () {
    $kit   = ($this->product)(['name' => 'Bay', 'sku' => 'BAY-' . Str::random(5)]);
    $part  = ($this->product)(['name' => 'Panel']);
    $inner = ($this->product)(['name' => 'Frame']);
    ($this->stock)($part, 10);
    [$zinc, $black] = ($this->variants)($kit);
    $rows           = new ProductKitComponentController();
    $rows->store(($this->ask)(['component' => $part->uuid, 'quantity' => 2]), $kit->uuid);

    expect(Kits::assemble($kit->fresh(), 3, $this->warehouse->uuid, $black))->toBe(3)
        ->and((int) Inventory::where('variant_uuid', $black)->sum('quantity'))->toBe(3)
        ->and((int) Inventory::where('product_uuid', $part->uuid)->sum('quantity'))->toBe(4);
    expect(fn () => Kits::disassemble($kit->fresh(), 1, $this->warehouse->uuid, $zinc))->toThrow(RuntimeException::class);

    $rows->store(($this->ask)(['component' => $kit->uuid, 'quantity' => 1]), $inner->uuid);
    expect($rows->store(($this->ask)(['component' => $inner->uuid, 'quantity' => 1]), $kit->uuid)->getStatusCode())->toBe(422)
        ->and($rows->store(($this->ask)(['component' => $inner->uuid, 'quantity' => 1]), $part->uuid)->getStatusCode())->toBe(422);
});

test('a receipt updates what a supplier charges unless the product says not to', function () {
    $product  = ($this->product)();
    $supplier = Supplier::create(['company_uuid' => $this->company, 'name' => 'Pacific Steel']);
    $terms    = new ProductSupplierController();
    $terms->store(($this->ask)(['supplier' => $supplier->uuid, 'unit_cost' => 2800]), $product->uuid);

    ProductSupplier::costReceived($product->fresh(), $supplier->uuid, 2650);
    $now = $terms->index($product->uuid)->getData(true);
    expect((float) $now['suppliers'][0]['unit_cost'])->toBe(2650.0)->and($now['rules'])->toBe(['use_preferred' => true, 'update_cost' => true, 'warn_below_minimum' => true]);

    $terms->rules(($this->ask)(['update_cost' => false]), $product->uuid);
    ProductSupplier::costReceived($product->fresh(), $supplier->uuid, 9900);
    expect((float) $terms->index($product->uuid)->getData(true)['suppliers'][0]['unit_cost'])->toBe(2650.0);
});

test('what shoppers can buy counts the warehouses chosen, less the buffer', function () {
    $product = ($this->product)();
    $other   = Warehouse::create(['company_uuid' => $this->company, 'name' => 'KL', 'code' => 'K' . Str::random(6)]);
    ($this->stock)($product, 76);
    ($this->stock)($product, 18, ['warehouse_uuid' => $other->uuid]);

    expect(StorefrontLink::sellable($product, StorefrontLink::current($product)))->toBe(94);
    StorefrontLink::rules($product, ['warehouses' => [$this->warehouse->uuid], 'buffer' => 6]);
    expect(StorefrontLink::sellable($product, StorefrontLink::current($product->fresh())))->toBe(70);
})->skip(fn () => !class_exists(StorefrontLink::class), 'Storefront is not installed.');
