<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\Product;

/**
 * Tenant scoping for ProductVariant listings.
 *
 * Before this class existed the model resolved no filter at all, so
 * HasApiModelBehavior::applyCustomFilters() added no company clause and the listing
 * returned every company's rows. Per-column filtering continues to go through the
 * generic filter machinery — only the company scope is declared here.
 */
class ProductVariantFilter extends PalletFilter
{
    /** The variants of one product. */
    public function product(?string $product)
    {
        $this->builder->where('product_uuid', $this->uuidOf(Product::class, $product));
    }
}
