<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;

/**
 * Tenant scoping for Batch listings.
 *
 * Before this class existed the model resolved no filter at all, so
 * HasApiModelBehavior::applyCustomFilters() added no company clause and the listing
 * returned every company's rows. Per-column filtering continues to go through the
 * generic filter machinery — only the company scope is declared here.
 */
class BatchFilter extends PalletFilter
{
    /**
     * The lots list's views: expiring within 30 days, expired, quarantined (any of its
     * stock rows held back), and lots with no expiry date.
     */
    public function batchView(?string $view)
    {
        match ($view) {
            'expiring'    => $this->builder->whereNotNull('expiry_date_at')->whereBetween('expiry_date_at', [now(), now()->addDays(30)]),
            'expired'     => $this->builder->whereNotNull('expiry_date_at')->where('expiry_date_at', '<=', now()),
            'quarantined' => $this->builder->whereExists(fn ($query) => $query->selectRaw('1')->from('pallet_inventories')->whereColumn('pallet_inventories.batch_uuid', 'pallet_batches.uuid')->where('pallet_inventories.status', 'quarantined')->whereNull('pallet_inventories.deleted_at')),
            'no_expiry'   => $this->builder->whereNull('expiry_date_at'),
            default       => null,
        };
    }

    public function product(?string $product)
    {
        $this->builder->where('product_uuid', $this->uuidOf(Product::class, $product));
    }

    public function variant(?string $variant)
    {
        $this->builder->where('variant_uuid', $this->uuidOf(ProductVariant::class, $variant));
    }
}
