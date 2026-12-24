<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Utils;
use Illuminate\Database\Eloquent\Builder;

class ProductFilter extends PalletFilter
{
    /** Pallet's own filters, then those other extensions added. */
    public function apply(Builder $builder): Builder
    {
        parent::apply($builder);
        foreach (Extensions::all(Extensions::PRODUCT_FILTERS) as $name => $filter) {
            if ($this->request->filled($name)) {
                $filter($this->builder, $this->request->input($name));
            }
        }

        return $this->builder;
    }

    /**
     * Name, SKU, barcode, internal ID or description. The builder has no search()
     * macro here, so every product search answered 500 and every product picker
     * showed "No results found".
     */
    public function query(?string $query)
    {
        $term = trim((string) $query);
        if ($term === '') {
            return;
        }
        $this->builder->where(function ($where) use ($term) {
            foreach (['name', 'sku', 'barcode', 'internal_id', 'description'] as $column) {
                $where->orWhere("pallet_products.{$column}", 'like', "%{$term}%");
            }
        });
    }

    public function name(?string $name)
    {
        $this->builder->searchWhere('name', $name);
    }

    public function internalId(?string $internalId)
    {
        $this->builder->searchWhere('internal_id', $internalId);
    }

    public function publicId(?string $publicId)
    {
        $this->builder->searchWhere('public_id', $publicId);
    }

    public function sku(?string $sku)
    {
        $this->builder->searchWhere('sku', $sku);
    }

    public function price(?string $price)
    {
        $this->builder->searchWhere('unit_price', $price);
    }

    public function salePrice(?string $salePrice)
    {
        $this->builder->searchWhere('sale_price', $salePrice);
    }

    public function declaredValue(?string $declaredValue)
    {
        $this->builder->searchWhere('declared_value', $declaredValue);
    }

    public function length(?string $length)
    {
        $this->builder->searchWhere('length', $length);
    }

    public function width(?string $width)
    {
        $this->builder->searchWhere('width', $width);
    }

    public function height(?string $height)
    {
        $this->builder->searchWhere('height', $height);
    }

    public function weight(?string $weight)
    {
        $this->builder->searchWhere('weight', $weight);
    }

    /**
     * Scope products to one supplier.
     *
     * `supplier` was already declared in the model's $filterParams, but no method
     * existed to act on it, so the parameter was accepted and silently ignored — the
     * listing came back unfiltered and looked like the supplier stocked everything.
     */
    public function supplier(?string $supplierUuid)
    {
        $this->builder->where('supplier_uuid', $this->uuidOf(Supplier::class, $supplierUuid));
    }

    public function category(?string $categoryUuid)
    {
        if ($categoryUuid === 'none') {
            $this->builder->whereNull('pallet_products.category_uuid');

            return;
        }

        // a category lists what is in its subcategories too
        $ids = \Fleetbase\Pallet\Http\Controllers\ProductCategoryController::withDescendants((string) $categoryUuid);
        $this->builder->whereIn('pallet_products.category_uuid', $ids ?: [$categoryUuid]);
    }

    /** Set once the request asks for a status of its own, archived included. */
    protected bool $statusChosen = false;

    public function status($status)
    {
        $this->statusChosen = true;
        $this->builder->whereIn('pallet_products.status', is_array($status) ? $status : explode(',', (string) $status));
    }

    /** The list's view tabs: the same conditions products/counts counts them with. */
    public function view(?string $view)
    {
        if ($view === 'archived') {
            $this->status('archived');
        } elseif ($view && $view !== 'all') {
            $this->group($view);
        }
    }

    public function withArchived($value)
    {
        $this->statusChosen = $this->statusChosen || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Archived products leave every list and picker that does not ask for them. */
    public function queryForInternal()
    {
        parent::queryForInternal();
        if (!$this->statusChosen) {
            $this->builder->where(fn ($query) => $query->whereNull('pallet_products.status')->orWhere('pallet_products.status', '!=', 'archived'));
        }
    }

    public function warehouse(?string $warehouse)
    {
        $this->builder->whereRaw('exists (select 1 from pallet_inventories i join pallet_warehouses w on w.uuid = i.warehouse_uuid where i.product_uuid = pallet_products.uuid and i.deleted_at is null and i.quantity > 0 and (w.uuid = ? or w.public_id = ?))', [$warehouse, $warehouse]);
    }

    public function tag($tag)
    {
        foreach (is_array($tag) ? $tag : explode(',', (string) $tag) as $one) {
            $this->builder->whereJsonContains('pallet_products.tags', trim($one));
        }
    }

    public function tracking(?string $tracking)
    {
        $column = ['lot' => 'is_lot_tracked', 'serial' => 'is_serialized', 'perishable' => 'is_perishable', 'qc' => 'requires_quality_check'][$tracking] ?? null;
        if ($column) {
            $this->builder->where("pallet_products.{$column}", true);
        } elseif ($tracking === 'standard') {
            $this->builder->where(fn ($query) => $query->where('pallet_products.is_lot_tracked', false)->where('pallet_products.is_serialized', false));
        }
    }

    public function priceMin($value)
    {
        $this->builder->where('pallet_products.unit_price', '>=', (float) $value);
    }

    public function priceMax($value)
    {
        $this->builder->where('pallet_products.unit_price', '<=', (float) $value);
    }

    public function costMin($value)
    {
        $this->builder->where('pallet_products.unit_cost', '>=', (float) $value);
    }

    public function costMax($value)
    {
        $this->builder->where('pallet_products.unit_cost', '<=', (float) $value);
    }

    public function barcode(?string $barcode)
    {
        $this->builder->searchWhere('barcode', $barcode);
    }

    public function kit($value)
    {
        $this->builder->where('pallet_products.is_kit', filter_var($value, FILTER_VALIDATE_BOOLEAN));
    }

    /** What a kit can be made of: not the product itself, nor a kit that already contains it. */
    public function componentFor(?string $product)
    {
        if (!$product) {
            return;
        }
        $outer = [$product];
        for ($depth = 0, $next = $outer; $next && $depth < 10; $depth++) {
            $next  = ProductKitComponent::whereIn('component_product_uuid', $next)->whereNotIn('kit_product_uuid', $outer)->pluck('kit_product_uuid')->all();
            $outer = array_merge($outer, $next);
        }
        $this->builder->whereNotIn('pallet_products.uuid', $outer);
    }

    public function variants($value)
    {
        $this->builder->where('pallet_products.has_variants', filter_var($value, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * The catalog rail's smart groups. Stock groups read the same sums the product
     * resource reports (inventory rows without a variant unless the product has variants),
     * across all warehouses: the catalog is company-wide master data.
     */
    public function group(?string $group)
    {
        $available = static::availableSql();

        switch ($group) {
            case 'low_stock':
                $this->builder->whereNotNull('pallet_products.reorder_point')
                    ->whereRaw("{$available} > 0")
                    ->whereRaw("{$available} <= pallet_products.reorder_point");
                break;
            case 'out_of_stock':
                $this->builder->whereRaw("{$available} <= 0");
                break;
            case 'in_stock':
                $this->builder->whereRaw("{$available} > 0");
                break;
            case 'unbinned':
                $this->builder->whereRaw(static::unbinnedSql() . ' > 0');
                break;
            case 'no_price':
                $this->builder->where(fn ($query) => $query->whereNull('pallet_products.unit_price')->orWhere('pallet_products.unit_price', '<=', 0));
                break;
            case 'no_barcode':
                $this->builder->where(fn ($query) => $query->whereNull('pallet_products.barcode')->orWhere('pallet_products.barcode', ''));
                break;
            case 'with_variants':
                $this->builder->where('pallet_products.has_variants', true);
                break;
            case 'tracked':
                $this->builder->where(fn ($query) => $query->where('pallet_products.is_lot_tracked', true)->orWhere('pallet_products.is_serialized', true));
                break;
            case 'no_reorder_point':
                $this->builder->whereNull('pallet_products.reorder_point');
                break;
            case 'no_image':
                $this->builder->whereNull('pallet_products.photo_uuid');
                break;
            case 'kits':
                $this->builder->where('pallet_products.is_kit', true);
                break;
            case 'lot_tracked':
                $this->builder->where('pallet_products.is_lot_tracked', true);
                break;
            case 'serialised':
                $this->builder->where('pallet_products.is_serialized', true);
                break;
            default:
                // a group of another extension
                if ($added = Extensions::get(Extensions::PRODUCT_GROUPS, $group)) {
                    $added($this->builder);
                }
        }
    }

    /**
     * `category=none` lists the products no category claims, which the rail shows as
     * Uncategorised; any other value is a category uuid.
     */
    public function uncategorised($value)
    {
        if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            $this->builder->whereNull('pallet_products.category_uuid');
        }
    }

    /** The same sum for a products table under another alias, e.g. in a join. */
    public static function availableSqlFor(string $alias): string
    {
        return "(select coalesce(sum(i.available_quantity), 0) from pallet_inventories i where i.product_uuid = {$alias}.uuid and i.deleted_at is null and ({$alias}.has_variants = 1 or i.variant_uuid is null))";
    }

    /** Units on hand that are in no location. */
    public static function unbinnedSql(): string
    {
        return '(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.product_uuid = pallet_products.uuid and i.deleted_at is null and i.bin_location_uuid is null)';
    }

    public static function availableSql(): string
    {
        return '(select coalesce(sum(i.available_quantity), 0) from pallet_inventories i where i.product_uuid = pallet_products.uuid and i.deleted_at is null and (pallet_products.has_variants = 1 or i.variant_uuid is null))';
    }

    public function createdFrom($date)
    {
        $this->builder->where('pallet_products.created_at', '>=', $date);
    }

    public function createdTo($date)
    {
        $this->builder->whereDate('pallet_products.created_at', '<=', $date);
    }

    public function updatedFrom($date)
    {
        $this->builder->where('pallet_products.updated_at', '>=', $date);
    }

    public function updatedTo($date)
    {
        $this->builder->whereDate('pallet_products.updated_at', '<=', $date);
    }

    public function createdAt($createdAt)
    {
        $createdAt = Utils::dateRange($createdAt);

        if (is_array($createdAt)) {
            $this->builder->whereBetween('created_at', $createdAt);
        } else {
            $this->builder->whereDate('created_at', $createdAt);
        }
    }

    public function updatedAt($updatedAt)
    {
        $updatedAt = Utils::dateRange($updatedAt);

        if (is_array($updatedAt)) {
            $this->builder->whereBetween('updated_at', $updatedAt);
        } else {
            $this->builder->whereDate('updated_at', $updatedAt);
        }
    }
}
