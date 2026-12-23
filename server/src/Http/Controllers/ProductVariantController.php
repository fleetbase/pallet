<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\ProductVariant as ProductVariantResource;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Support\ProductVariants;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProductVariantController extends PalletResourceController
{
    public $resource = 'product-variant';

    public function index(string $product)
    {
        $product = Product::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $product)->orWhere('public_id', $product))
            ->firstOrFail();

        return ProductVariantResource::collection($product->variants()->orderBy('created_at')->get());
    }

    public function store(Request $request, string $product)
    {
        $product = Product::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $product)->orWhere('public_id', $product))
            ->firstOrFail();

        $input = $request->input('product_variant', $request->all());
        if ($this->skuExists(data_get($input, 'sku'))) {
            return response()->error('The SKU is already in use by another Pallet product or variant.', 422);
        }

        $variant = ProductVariant::create(array_merge($input, [
            'uuid'            => Str::uuid(),
            'company_uuid'    => session('company'),
            'created_by_uuid' => session('user'),
            'product_uuid'    => $product->uuid,
            'status'          => data_get($input, 'status', 'active'),
        ]));

        return new ProductVariantResource($variant->load('product'));
    }

    public function update(Request $request, string $product, string $variant)
    {
        $product = Product::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $product)->orWhere('public_id', $product))
            ->firstOrFail();

        $variant = ProductVariant::where('product_uuid', $product->uuid)
            ->where(fn ($query) => $query->where('uuid', $variant)->orWhere('public_id', $variant))
            ->firstOrFail();

        $input = $request->input('product_variant', $request->all());
        if ($this->skuExists(data_get($input, 'sku'), $variant->uuid)) {
            return response()->error('The SKU is already in use by another Pallet product or variant.', 422);
        }

        $variant->fill($input);
        $variant->save();

        return new ProductVariantResource($variant->load('product'));
    }

    public function destroy(string $product, string $variant)
    {
        $product = Product::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $product)->orWhere('public_id', $product))
            ->firstOrFail();

        $variant = ProductVariant::where('product_uuid', $product->uuid)
            ->where(fn ($query) => $query->where('uuid', $variant)->orWhere('public_id', $variant))
            ->firstOrFail();

        $variant->delete();

        return response()->json(['status' => 'ok', 'message' => 'Product variant deleted.']);
    }

    /** GET products/{id}/options: what its variants vary by, and the stock that is on none of them. */
    public function options(string $product)
    {
        $product = $this->product($product);

        return response()->json([
            'sku'        => $product->sku,
            'options'    => ProductVariants::options($product->load('variants')),
            'unassigned' => (int) $product->inventories()->whereNull('variant_uuid')->sum('quantity'),
            'held'       => (int) $product->inventories()->whereNull('variant_uuid')->sum('reserved_quantity'),
            'limit'      => ProductVariants::LIMIT,
            // Products whose options a new one can start from, the ones used most recently first.
            'others'     => Product::without(['category', 'supplier', 'files', 'photo'])->with('variants')->where('company_uuid', session('company'))->where('has_variants', true)->where('uuid', '!=', $product->uuid)->orderByDesc('updated_at')->limit(6)->get()->map(fn ($other) => ['id' => $other->public_id, 'name' => $other->name, 'options' => ProductVariants::options($other)])->filter(fn ($other) => $other['options'])->values(),
            'catalog'    => ['products' => Product::where('company_uuid', session('company'))->count(), 'variants' => ProductVariant::where('company_uuid', session('company'))->count()],
        ]);
    }

    /** PUT products/{id}/options { options: [{ name, was, display, values: [{ value, was, code }] }], dry_run } */
    public function saveOptions(Request $request, string $product)
    {
        return $this->answer(fn () => ProductVariants::saveOptions($this->product($product), (array) $request->input('options', []), $request->boolean('dry_run')));
    }

    /** POST products/{id}/variants/generate { options, rows, stock, unit_price, dry_run } */
    public function generate(Request $request, string $product)
    {
        $product = $this->product($product);
        if (!$request->input('rows')) {
            return response()->error('Choose at least one combination.', 422);
        }

        return $this->answer(function () use ($request, $product) {
            $result = ProductVariants::generate($product, (array) $request->input('options', []), array_values((array) $request->input('rows')), (array) $request->input('stock', []), $request->boolean('dry_run'));
            if ($result['created'] && is_numeric($request->input('unit_price'))) {
                $product->forceFill(['unit_price' => $request->input('unit_price')])->save();
            }

            return $result;
        });
    }

    /** PATCH products/{id}/variants { rows, dry_run, skip_invalid } */
    public function bulk(Request $request, string $product)
    {
        return $this->answer(fn () => ProductVariants::edit($this->product($product), (array) $request->input('rows', []), $request->boolean('dry_run'), $request->boolean('skip_invalid')));
    }

    /** POST products/{id}/variants/reassign { moves: [{ variant, quantity }], warehouse } */
    public function reassign(Request $request, string $product)
    {
        $moves = collect((array) $request->input('moves', []))->filter(fn ($move) => (int) data_get($move, 'quantity') > 0)->mapWithKeys(fn ($move) => [$move['variant'] => (int) $move['quantity']])->all();
        if (!$moves) {
            return response()->error('Enter how many units go to a variant.', 422);
        }

        return $this->answer(fn () => ['moved' => ProductVariants::reassign($this->product($product), $moves, $request->input('warehouse'))]);
    }

    /** POST products/{id}/variants/undo { ids } */
    public function undo(Request $request, string $product)
    {
        return $this->answer(fn () => ProductVariants::remove($this->product($product), (array) $request->input('ids', [])));
    }

    protected function answer(\Closure $action)
    {
        try {
            return response()->json($action());
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
    }

    protected function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    protected function skuExists(?string $sku, ?string $exceptVariantUuid = null): bool
    {
        if (!$sku) {
            return false;
        }

        $variantQuery = ProductVariant::where('company_uuid', session('company'))->where('sku', $sku);
        if ($exceptVariantUuid) {
            $variantQuery->where('uuid', '!=', $exceptVariantUuid);
        }

        return Product::where('company_uuid', session('company'))->where('sku', $sku)->exists() || $variantQuery->exists();
    }
}
