<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Support\StorefrontLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Linking a product to Storefront: find or create, map variants, choose what stays in step.
 */
class ProductStorefrontController extends PalletResourceController
{
    public $resource = 'product';

    /** GET products/{id}/storefront */
    public function show(string $id)
    {
        return $this->answer(fn () => StorefrontLink::state($this->product($id)), false);
    }

    /** GET products/{id}/storefront/search?store=&query= */
    public function candidates(Request $request, string $id)
    {
        return $this->answer(fn () => ['products' => StorefrontLink::search($this->product($id), $request->input('store'), $request->input('query')), 'stores' => StorefrontLink::stores()]);
    }

    /** GET products/{id}/storefront/choices?store=: the categories and catalogs a new product can go in. */
    public function choices(Request $request, string $id)
    {
        return $this->answer(function () use ($request, $id) {
            $this->product($id);
            $catalogs = StorefrontLink::table('catalogs')->where('company_uuid', session('company'))->where('store_uuid', $request->input('store'))->whereNull('deleted_at')->orderBy('name')->get(['uuid', 'name', 'status']);
            $groups   = Category::where('for', 'storefront_catalog')->whereIn('owner_uuid', $catalogs->pluck('uuid'))->orderBy('order')->get(['uuid', 'name', 'owner_uuid'])->groupBy('owner_uuid');

            return [
                'categories' => Category::where('for', 'storefront_product')->where('company_uuid', session('company'))->where('owner_uuid', $request->input('store'))->orderBy('name')->get(['uuid', 'name'])->map->only(['uuid', 'name']),
                'catalogs'   => $catalogs->map(fn ($catalog) => ['uuid' => $catalog->uuid, 'name' => $catalog->name, 'status' => $catalog->status, 'categories' => $groups->get($catalog->uuid, collect())->map->only(['uuid', 'name'])->values()]),
            ];
        });
    }

    /** POST products/{id}/storefront/create */
    public function createProduct(Request $request, string $id)
    {
        return $this->answer(fn () => StorefrontLink::create($this->product($id), $request->all()));
    }

    /**
     * POST products/{id}/storefront/link { storefront_product, rules, move }. When another product
     * holds the link the answer is 409 with that product; `move` takes the link from it.
     */
    public function link(Request $request, string $id)
    {
        return $this->answer(function () use ($request, $id) {
            $product = $this->product($id);
            $target  = StorefrontLink::table('products')->where('company_uuid', session('company'))->whereNull('deleted_at')->where(fn ($query) => $query->where('uuid', $request->input('storefront_product'))->orWhere('public_id', $request->input('storefront_product')))->first(['uuid', 'name']);
            if (!$target) {
                throw new \RuntimeException('That Storefront product no longer exists.');
            }
            $holder = Product::where('company_uuid', session('company'))->where('storefront_product_uuid', $target->uuid)->where('uuid', '!=', $product->uuid)->first();
            if ($holder && !$request->boolean('move')) {
                return response()->json(['errors' => ['This Storefront product is already linked to another Pallet product.'], 'conflict' => StorefrontLink::holder($holder)], 409);
            }

            DB::transaction(function () use ($product, $holder, $target, $request) {
                if ($holder) {
                    StorefrontLink::holds($holder)->each(fn ($hold) => $hold->release());
                    $holder->variants()->update(['storefront_variant_uuid' => null]);
                    $holder->forceFill(['storefront_product_uuid' => null])->save();
                    StorefrontLink::log($holder, 'unlinked', "The link to {$target->name} moved to {$product->name}.");
                }
                if ($product->storefront_product_uuid !== $target->uuid) {
                    $product->variants()->update(['storefront_variant_uuid' => null]);
                }
                $product->forceFill(['storefront_product_uuid' => $target->uuid])->save();
                StorefrontLink::rules($product, (array) $request->input('rules', []));
                StorefrontLink::log($product, 'linked', "Linked to {$target->name}.");
            });

            return StorefrontLink::state($product->fresh());
        });
    }

    public function unlink(string $id)
    {
        return $this->answer(function () use ($id) {
            $product = $this->product($id);
            DB::transaction(function () use ($product) {
                $product->variants()->update(['storefront_variant_uuid' => null]);
                $product->forceFill(['storefront_product_uuid' => null])->save();
                StorefrontLink::log($product, 'unlinked', 'Unlinked from Storefront.');
            });

            return StorefrontLink::state($product->fresh());
        });
    }

    /** PUT products/{id}/storefront/rules */
    public function rules(Request $request, string $id)
    {
        return $this->answer(function () use ($request, $id) {
            $product = $this->product($id);
            StorefrontLink::rules($product, $request->all());

            return StorefrontLink::state($product->fresh());
        });
    }

    /** POST products/{id}/storefront/sync */
    public function sync(string $id)
    {
        return $this->answer(fn () => StorefrontLink::sync($this->product($id)));
    }

    /** GET products/{id}/storefront/variants: each variant with what it maps to and the best guess. */
    public function variants(string $id)
    {
        return $this->answer(function () use ($id) {
            $product = $this->product($id);
            $options = $product->storefront_product_uuid ? StorefrontLink::options($product->storefront_product_uuid) : [];
            $plain   = fn ($text) => preg_replace('/[^a-z0-9]+/', '', strtolower((string) $text));
            $rows    = $product->variants()->orderBy('created_at')->get()->map(function ($variant) use ($options, $plain) {
                $words = collect((array) $variant->option_values)->values()->push($variant->name)->map($plain)->filter();
                $guess = collect($options)->first(fn ($option) => $words->contains($plain($option['name'])));

                return ['uuid' => $variant->uuid, 'name' => $variant->name, 'sku' => $variant->sku, 'available' => (int) $variant->inventories()->sum('available_quantity'), 'mapped' => $variant->storefront_variant_uuid, 'suggested' => $guess['uuid'] ?? null];
            });
            $used = $rows->pluck('mapped')->filter();

            return ['variants' => $rows, 'options' => $options, 'unmatched' => collect($options)->reject(fn ($option) => $used->contains($option['uuid']) || $rows->pluck('suggested')->contains($option['uuid']))->values()];
        });
    }

    /** PUT products/{id}/storefront/variants { map: { variant: option | null | "create" } } */
    public function mapVariants(Request $request, string $id)
    {
        return $this->answer(function () use ($request, $id) {
            $product = $this->product($id);
            $map     = (array) $request->input('map', []);
            $chosen  = array_filter($map, fn ($option) => $option && $option !== 'create');
            if (count($chosen) !== count(array_unique($chosen))) {
                throw new \RuntimeException('Two variants are mapped to the same Storefront choice.');
            }
            if (in_array('create', $map, true) && !$product->storefront_product_uuid) {
                throw new \RuntimeException('Link the product first.');
            }
            DB::transaction(function () use ($product, $map, $chosen) {
                if ($chosen && ProductVariant::whereIn('storefront_variant_uuid', $chosen)->where('product_uuid', '!=', $product->uuid)->exists()) {
                    throw new \RuntimeException('One of those choices is linked to another product.');
                }
                $product->variants()->whereIn('uuid', array_keys($map))->update(['storefront_variant_uuid' => null]);
                foreach ($product->variants()->whereIn('uuid', array_keys($map))->get() as $variant) {
                    $option = $map[$variant->uuid];
                    if ($option === 'create') {
                        $option = $this->createOption($product, $variant);
                    }
                    if ($option) {
                        $variant->forceFill(['storefront_variant_uuid' => $option])->save();
                    }
                }
                StorefrontLink::log($product, 'mapped', count(array_filter($map)) . ' of ' . count($map) . ' variants mapped.');
            });

            return StorefrontLink::state($product->fresh());
        });
    }

    protected function createOption(Product $product, ProductVariant $variant): string
    {
        $group  = 'Fleetbase\Storefront\Models\ProductVariant';
        $option = 'Fleetbase\Storefront\Models\ProductVariantOption';
        $parent = $group::where('product_uuid', $product->storefront_product_uuid)->orderBy('id')->first() ?? $group::create(['product_uuid' => $product->storefront_product_uuid, 'name' => 'Variant', 'is_required' => true, 'is_multiselect' => false, 'min' => 1, 'max' => 1]);

        return $option::create(['product_variant_uuid' => $parent->uuid, 'name' => $variant->name, 'additional_cost' => max(0, (int) round((float) $variant->unit_price - (float) $product->unit_price))])->uuid;
    }

    protected function answer(\Closure $action, bool $needsStorefront = true)
    {
        if ($needsStorefront && !StorefrontLink::installed()) {
            return response()->error('Storefront is not installed.', 422);
        }
        try {
            $result = $action();
        } catch (\RuntimeException $e) {
            if ($e instanceof \Illuminate\Database\QueryException) {
                throw $e;
            }

            return response()->error($e->getMessage(), 422);
        }

        return $result instanceof \Symfony\Component\HttpFoundation\Response ? $result : response()->json($result);
    }

    protected function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
