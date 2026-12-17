<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The Pallet side of a Storefront link: finding the product to link, making one, what the
 * link syncs and what it did. Storefront is another extension with its own database, so
 * everything here first asks whether it is installed.
 */
class StorefrontLink
{
    public const RULES = ['push_price' => false, 'push_images' => false, 'push_name' => false, 'hide_when_out' => false, 'push_availability' => true, 'warehouses' => [], 'buffer' => 0];
    public const LOG   = 50;

    public static function installed(): bool
    {
        try {
            return class_exists('Fleetbase\Storefront\Models\Product') && Schema::connection(static::name())->hasTable('products');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function table(string $table)
    {
        return DB::connection(static::name())->table($table);
    }

    public static function stores(): Collection
    {
        return static::table('stores')->where('company_uuid', session('company'))->whereNull('deleted_at')->orderBy('name')->get(['uuid', 'public_id', 'name', 'currency']);
    }

    /**
     * Products of a store to choose from: same SKU first, then by name, each with how it
     * matched and which Pallet product holds it already.
     */
    public static function search(Product $product, ?string $store, ?string $query): array
    {
        $base  = fn () => static::table('products')->where('company_uuid', session('company'))->whereNull('deleted_at')->when($store, fn ($where) => $where->where('store_uuid', $store));
        $cols  = ['uuid', 'public_id', 'name', 'sku', 'price', 'sale_price', 'currency', 'store_uuid', 'status', 'is_available', 'primary_image_uuid'];
        $term  = trim((string) $query);
        $found = collect();
        if ($term !== '') {
            $like  = '%' . addcslashes($term, '%_\\') . '%';
            $found = $base()->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('public_id', $term))->limit(25)->get($cols);
        } else {
            $found = $product->sku ? $base()->where('sku', $product->sku)->limit(5)->get($cols) : $found;
            $words = collect(preg_split('/\s+/', $product->name))->filter(fn ($word) => mb_strlen($word) > 2)->take(5);
            if ($words->isNotEmpty()) {
                $found = $found->concat($base()->where(fn ($where) => $words->each(fn ($word) => $where->orWhere('name', 'like', '%' . addcslashes($word, '%_\\') . '%')))->limit(20)->get($cols))->unique('uuid');
            }
        }
        $links  = Product::where('company_uuid', session('company'))->whereIn('storefront_product_uuid', $found->pluck('uuid'))->get()->keyBy('storefront_product_uuid');
        $stores = static::stores()->keyBy('uuid');

        return $found->map(function ($row) use ($product, $links, $stores) {
            $holder = $links->get($row->uuid);
            $sku    = $product->sku && strcasecmp((string) $row->sku, $product->sku) === 0;

            return ['uuid' => $row->uuid, 'id' => $row->public_id, 'name' => $row->name, 'sku' => $row->sku, 'price' => $row->price !== null ? (float) $row->price : null, 'currency' => $row->currency, 'status' => $row->status, 'store' => $stores->get($row->store_uuid)?->name, 'store_uuid' => $row->store_uuid, 'match' => $sku ? 'sku' : 'name', 'linked_to' => $holder && $holder->uuid !== $product->uuid ? static::holder($holder) : null];
        })->sortBy(fn ($row) => [$row['linked_to'] ? 1 : 0, $row['match'] === 'sku' ? 0 : 1, $row['name']])->values()->all();
    }

    /** Who holds a link, and the Storefront holds that moving it would release. */
    public static function holder(Product $product): array
    {
        $holds = static::holds($product);

        return ['id' => $product->public_id, 'uuid' => $product->uuid, 'name' => $product->name, 'sku' => $product->sku, 'holds' => $holds->count(), 'held_units' => (int) $holds->sum('quantity')];
    }

    /** Create the Storefront product from this one and link them, or neither. */
    public static function create(Product $product, array $input): array
    {
        $store = static::stores()->first(fn ($row) => in_array(data_get($input, 'store'), [$row->uuid, $row->public_id], true));
        if (!$store) {
            throw new \RuntimeException('Choose a store.');
        }
        if ($product->storefront_product_uuid) {
            throw new \RuntimeException('This product is already linked to Storefront.');
        }
        $price = data_get($input, 'price', $product->unit_price);
        if (!is_numeric($price) || (float) $price <= 0) {
            throw new \RuntimeException('Storefront needs a price. Enter one to continue.');
        }

        $connection = DB::connection(static::name());
        $connection->beginTransaction();
        try {
            $class = 'Fleetbase\Storefront\Models\Product';
            $made  = $class::create([
                'company_uuid'       => session('company'),
                'created_by_uuid'    => session('user'),
                'store_uuid'         => $store->uuid,
                'category_uuid'      => data_get($input, 'category_uuid'),
                'primary_image_uuid' => data_get($input, 'images', true) ? $product->photo_uuid : null,
                'name'               => data_get($input, 'name') ?: $product->name,
                'description'        => $product->description,
                'sku'                => data_get($input, 'sku') ?: $product->sku,
                'price'              => (int) round((float) $price),
                'sale_price'         => (int) round((float) $product->sale_price),
                'is_on_sale'         => (float) $product->sale_price > 0,
                'currency'           => $product->currency ?: $store->currency,
                'is_available'       => true,
                'track_inventory'    => true,
                'status'             => data_get($input, 'publish') ? 'published' : 'draft',
                'tags'               => (array) $product->tags,
            ]);
            foreach ((array) data_get($input, 'catalog_categories', []) as $category) {
                static::table('catalog_category_products')->insert(['uuid' => (string) Str::uuid(), 'catalog_category_uuid' => $category, 'product_uuid' => $made->uuid, 'is_available' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::transaction(function () use ($product, $made, $price, $input) {
                if ((float) $product->unit_price <= 0) {
                    $product->unit_price = (float) $price;
                }
                $product->storefront_product_uuid = $made->uuid;
                $product->save();
                static::rules($product, (array) data_get($input, 'rules', []));
                static::log($product, 'created', "Created {$made->name} in Storefront and linked it.");
            });
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return static::state($product->fresh());
    }

    /** Set which fields the link keeps in step. */
    public static function rules(Product $product, array $rules): array
    {
        $now  = array_merge(self::RULES, (array) data_get($product->meta, 'storefront.rules', []));
        $next = array_merge($now, array_intersect_key($rules, self::RULES));
        foreach (self::RULES as $key => $default) {
            $next[$key] = is_bool($default) ? filter_var($next[$key], FILTER_VALIDATE_BOOLEAN) : (is_int($default) ? max(0, (int) $next[$key]) : array_values((array) $next[$key]));
        }
        static::write($product, 'rules', $next);

        return $next;
    }

    /** Push what the rules say to Storefront now, and write down what changed. */
    public static function sync(Product $product): array
    {
        $row = static::linked($product);
        if (!$row) {
            throw new \RuntimeException('The Storefront product no longer exists. Unlink it and choose another.');
        }
        $rules   = static::rules($product, []);
        $free    = static::sellable($product, $rules);
        $updates = [];
        if ($rules['push_price'] && (float) $product->unit_price > 0) {
            $updates += ['price' => (int) round((float) $product->unit_price), 'sale_price' => (int) round((float) $product->sale_price)];
        }
        if ($rules['push_name']) {
            $updates += ['name' => $product->name, 'description' => $product->description];
        }
        if ($rules['push_images'] && $product->photo_uuid) {
            $updates += ['primary_image_uuid' => $product->photo_uuid];
        }
        if ($rules['push_availability'] || $rules['hide_when_out']) {
            $updates += ['is_available' => !$rules['hide_when_out'] || $free > 0 ? 1 : 0];
        }
        $changed = collect($updates)->filter(fn ($value, $key) => (string) $row->{$key} !== (string) $value);
        if ($changed->isNotEmpty()) {
            static::table('products')->where('uuid', $row->uuid)->update($changed->all() + ['updated_at' => now()]);
        }
        $words = ['price' => 'price', 'sale_price' => 'sale price', 'name' => 'name', 'description' => 'description', 'primary_image_uuid' => 'image', 'is_available' => 'availability'];
        static::log($product, 'synced', $changed->isEmpty() ? "Everything was already in step ({$free} available)." : 'Updated ' . $changed->keys()->map(fn ($key) => $words[$key])->implode(', ') . " ({$free} available).");

        return static::state($product->fresh());
    }

    /** What the Storefront tab shows. */
    public static function state(Product $product): array
    {
        if (!static::installed()) {
            return ['installed' => false, 'linked' => false];
        }
        $row   = static::linked($product);
        $rules = array_merge(self::RULES, (array) data_get($product->meta, 'storefront.rules', []));
        $state = ['installed' => true, 'linked' => (bool) $product->storefront_product_uuid, 'missing' => $product->storefront_product_uuid && !$row, 'rules' => $rules, 'log' => array_reverse((array) data_get($product->meta, 'storefront.log', [])), 'available' => static::sellable($product, $rules), 'stores' => static::stores()];
        if (!$row) {
            return $state;
        }
        $store    = static::table('stores')->where('uuid', $row->store_uuid)->first(['uuid', 'public_id', 'name']);

        return $state + ['product' => ['uuid' => $row->uuid, 'id' => $row->public_id, 'name' => $row->name, 'sku' => $row->sku, 'price' => $row->price !== null ? (float) $row->price : null, 'currency' => $row->currency, 'status' => $row->status, 'is_available' => (bool) $row->is_available, 'updated_at' => $row->updated_at], 'store' => $store, 'catalogs' => static::catalogs($row->uuid), 'options' => static::options($row->uuid), 'holds' => static::holds($product)->count()];
    }

    /** The choices a shopper makes on the Storefront product, which is what a variant maps to. */
    public static function options(string $storefrontProduct): array
    {
        return static::table('product_variant_options as o')->join('product_variants as v', 'v.uuid', '=', 'o.product_variant_uuid')->where('v.product_uuid', $storefrontProduct)->whereNull('v.deleted_at')->whereNull('o.deleted_at')->orderBy('v.id')->orderBy('o.id')
            ->get(['o.uuid', 'o.name', 'v.name as variant', 'o.additional_cost'])->map(fn ($row) => ['uuid' => $row->uuid, 'name' => $row->name, 'variant' => $row->variant, 'label' => trim("{$row->variant} · {$row->name}", ' ·'), 'additional_cost' => (float) $row->additional_cost])->all();
    }

    /** Units shoppers can buy: what the counted warehouses have free, less the buffer. */
    public static function sellable(Product $product, array $rules): int
    {
        $free = (int) Inventory::where('product_uuid', $product->uuid)->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'))->when($rules['warehouses'], fn ($query, $warehouses) => $query->whereIn('warehouse_uuid', $warehouses))->sum('available_quantity');

        return max(0, $free - (int) $rules['buffer']);
    }

    /** Active holds that came from Storefront checkouts. */
    public static function holds(Product $product): Collection
    {
        return InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->get()->filter(fn ($hold) => data_get($hold->meta, 'source') === 'storefront' || data_get($hold->meta, 'storefront_product_uuid') || data_get($hold->meta, 'storefront_context_uuid'))->values();
    }

    public static function log(Product $product, string $event, string $message): void
    {
        $log   = (array) data_get($product->meta, 'storefront.log', []);
        $log[] = ['event' => $event, 'message' => $message, 'at' => now()->toIso8601String(), 'by' => DB::table('users')->where('uuid', session('user'))->value('name')];
        static::write($product, 'log', array_slice($log, -self::LOG));
    }

    protected static function write(Product $product, string $key, array $value): void
    {
        $meta                      = (array) $product->meta;
        $meta['storefront']        = (array) ($meta['storefront'] ?? []);
        $meta['storefront'][$key]  = $value;
        $product->forceFill(['meta' => $meta])->saveQuietly();
    }

    protected static function linked(Product $product): ?object
    {
        return $product->storefront_product_uuid ? static::table('products')->where('uuid', $product->storefront_product_uuid)->whereNull('deleted_at')->first() : null;
    }

    protected static function catalogs(string $product): array
    {
        $rows       = static::table('catalog_category_products')->where('product_uuid', $product)->whereNull('deleted_at')->get(['catalog_category_uuid', 'is_available']);
        $categories = Category::whereIn('uuid', $rows->pluck('catalog_category_uuid'))->get(['uuid', 'name', 'owner_uuid'])->keyBy('uuid');
        $catalogs   = static::table('catalogs')->whereIn('uuid', $categories->pluck('owner_uuid'))->whereNull('deleted_at')->get(['uuid', 'name', 'status'])->keyBy('uuid');

        return $rows->map(function ($row) use ($categories, $catalogs) {
            $category = $categories->get($row->catalog_category_uuid);
            $catalog  = $catalogs->get($category?->owner_uuid);

            return $catalog ? ['name' => $catalog->name, 'category' => $category->name, 'status' => $catalog->status, 'is_available' => (bool) $row->is_available] : null;
        })->filter()->values()->all();
    }

    protected static function name(): string
    {
        return config('storefront.connection.db', 'storefront');
    }
}
