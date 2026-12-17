<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Support\Utils;

class ProductFilter extends PalletFilter
{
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
        $this->builder->where('supplier_uuid', $supplierUuid);
    }

    public function category(?string $categoryUuid)
    {
        if ($categoryUuid === 'none') {
            $this->builder->whereNull('pallet_products.category_uuid');

            return;
        }

        $this->builder->where('pallet_products.category_uuid', $categoryUuid);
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
            case 'no_reorder_point':
                $this->builder->whereNull('pallet_products.reorder_point');
                break;
            case 'no_image':
                $this->builder->whereNull('pallet_products.photo_uuid');
                break;
            case 'unlinked':
                $this->builder->whereNull('pallet_products.storefront_product_uuid');
                break;
            case 'linked':
                $this->builder->whereNotNull('pallet_products.storefront_product_uuid');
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

    public static function availableSql(): string
    {
        return '(select coalesce(sum(i.available_quantity), 0) from pallet_inventories i where i.product_uuid = pallet_products.uuid and i.deleted_at is null and (pallet_products.has_variants = 1 or i.variant_uuid is null))';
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
