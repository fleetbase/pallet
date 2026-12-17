<?php

use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductTimeline;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    Extensions::forget();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company]);
    Product::create(['company_uuid' => $this->company, 'name' => 'Bracket', 'sku' => 'EXT-' . Str::random(6)]);
    $this->plate = Product::create(['company_uuid' => $this->company, 'name' => 'Plate', 'sku' => 'EXT-' . Str::random(6)]);
});

afterEach(function () {
    Extensions::forget();
    // the next file makes its own, whole
    if (!empty($this->madeComments)) {
        Schema::drop('comments');
    }
});

test('another extension adds a group and a filter to the product list', function () {
    Extensions::add(Extensions::PRODUCT_GROUPS, 'plates', fn ($products) => $products->where('pallet_products.name', 'Plate'));
    Extensions::add(Extensions::PRODUCT_FILTERS, 'shop', fn ($products, $value) => $products->where('pallet_products.name', $value));

    $query = Product::query()->where('company_uuid', $this->company);
    (new ProductFilter(Request::create('/')))->on($query)->group('plates');
    expect($query->pluck('name')->all())->toBe(['Plate']);

    $request = Request::create('/', 'GET', ['shop' => 'Bracket']);
    $request->setLaravelSession(session()->driver());
    expect((new ProductFilter($request))->apply(Product::query())->where('company_uuid', $this->company)->pluck('name')->all())->toBe(['Bracket']);
});

test('what another extension did is in the timeline, and one that fails is left out', function () {
    Extensions::add(Extensions::PRODUCT_TIMELINE, 'shop', fn ($product) => [['kind' => 'shop', 'group' => 'shop', 'id' => 'shop-1', 'message' => "Listed {$product->name}", 'by' => null, 'at' => '2026-12-01 10:00:00']]);
    Extensions::add(Extensions::PRODUCT_TIMELINE, 'broken', fn () => throw new RuntimeException('Not now.'));

    // Core's comments table is not part of the test schema.
    if (!Schema::hasTable('comments')) {
        Schema::create('comments', function ($table) {
            $table->increments('id');
            foreach (['uuid', 'public_id', 'subject_uuid', 'author_uuid', 'content'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        });
        $this->madeComments = true;
    }
    $events = ProductTimeline::events($this->plate);
    expect($events->firstWhere('kind', 'shop')['message'])->toBe('Listed Plate')->and($events->where('kind', 'shop'))->toHaveCount(1);
});

test('settings and meta keys of another extension sit beside Pallet’s own', function () {
    expect(PalletSettings::defaults())->not->toHaveKey('storefront')->not->toHaveKey('shop');
    Extensions::add(Extensions::SETTINGS, 'shop', ['push' => true]);
    Extensions::add(Extensions::PRODUCT_META, 'shop', ['shop', 'shop_log']);

    expect(PalletSettings::defaults()['shop'])->toBe(['push' => true])->and(Extensions::collect(Extensions::PRODUCT_META)->all())->toBe(['shop', 'shop_log']);
});

test('another extension says what relies on a warehouse, and one that fails is left out', function () {
    $house = Fleetbase\Pallet\Models\Warehouse::create(['company_uuid' => $this->company, 'name' => 'Depot', 'code' => 'D' . Str::random(6), 'status' => 'active']);
    Extensions::add(Extensions::WAREHOUSE_FACTS, 'shop', fn ($warehouse) => [['name' => 'Shop', 'text' => "Ships from {$warehouse->name}"]]);
    Extensions::add(Extensions::WAREHOUSE_FACTS, 'broken', fn () => throw new RuntimeException('Not now.'));

    expect(Fleetbase\Pallet\Support\Warehouses::links($house)['facts'])->toBe([['name' => 'Shop', 'text' => 'Ships from Depot']]);
});
