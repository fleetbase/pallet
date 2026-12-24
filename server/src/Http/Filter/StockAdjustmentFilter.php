<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Warehouse;

/**
 * Tenant scoping for StockAdjustment listings.
 *
 * Before this class existed the model resolved no filter at all, so
 * HasApiModelBehavior::applyCustomFilters() added no company clause and the listing
 * returned every company's rows. Per-column filtering continues to go through the
 * generic filter machinery — only the company scope is declared here.
 */
class StockAdjustmentFilter extends PalletFilter
{
    /**
     * Scope adjustments to one inventory record.
     *
     * The inventory detail panel needs to show the adjustments made against the record
     * it is displaying. Without this the only way to filter was client-side over every
     * adjustment the company has ever made.
     */
    public function inventory(?string $inventoryUuid)
    {
        $this->builder->where('inventory_uuid', $this->uuidOf(Inventory::class, $inventoryUuid));
    }

    /**
     * The adjustments list's views. Orphaned adjustments point at a stock row or a
     * product that no longer exists, so they are kept apart from live corrections.
     */
    public function adjustmentView(?string $view)
    {
        $orphaned = '(not exists (select 1 from pallet_inventories i where i.uuid = pallet_stock_adjustment.inventory_uuid and i.deleted_at is null) '
            . 'or not exists (select 1 from pallet_products p where p.uuid = pallet_stock_adjustment.product_uuid and p.deleted_at is null))';

        match ($view) {
            'additions' => $this->builder->where('quantity', '>', 0)->whereRaw("not {$orphaned}"),
            'removals'  => $this->builder->where('quantity', '<', 0)->whereRaw("not {$orphaned}"),
            'counts'    => $this->builder->where('reason', 'like', 'Cycle count%'),
            'orphaned'  => $this->builder->whereRaw($orphaned),
            default     => null,
        };
    }

    public function warehouse(?string $warehouseUuid)
    {
        $this->builder->where('warehouse_uuid', $this->uuidOf(Warehouse::class, $warehouseUuid));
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
