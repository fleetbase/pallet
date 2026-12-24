<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\Utils;
use Fleetbase\Support\Http;

class InventoryFilter extends PalletFilter
{
    /**
     * The Low Stock and Expired Stock screens run over the summarized listing, so
     * they filter on the aggregate aliases from Inventory::scopeSummarizeByProduct.
     *
     * Low stock previously read `total_quantity < minimum_quantity`, which
     * disagreed with the dashboard KPI it is reached from — that counts
     * `min_quantity > 0 AND available_quantity <= min_quantity` and describes
     * itself as "At or below minimum". Anything sitting exactly at its reorder
     * point was counted on the dashboard and then missing from this screen, and
     * reserved stock was ignored entirely. The `minimum_quantity > 0` guard
     * matters once the comparison is inclusive: without it every product with no
     * reorder point set and no stock would report as low.
     */
    public function view(?string $view): void
    {
        // The two worklists filter on the summary's totals, which only the console's
        // summarised listing selects. Anywhere else the rows are the stock records
        // themselves, and the same question is asked of each row.
        if (in_array($view, ['low_stock', 'expired_stock']) && !$this->isSummarised()) {
            static::applyRowView($this->builder, $view === 'low_stock' ? 'low' : 'expired');

            if (!$this->request->filled('sort')) {
                $view === 'low_stock'
                    ? $this->builder->orderByRaw('(pallet_inventories.min_quantity - pallet_inventories.available_quantity) DESC')
                    : $this->builder->orderBy('pallet_inventories.expiry_date_at');
            }

            return;
        }

        if ($view === 'low_stock') {
            $this->builder->havingRaw('minimum_quantity > 0 AND total_available_quantity <= minimum_quantity');

            // Deepest shortfall first. Both screens are worklists, so the default
            // order is the order someone would work them in — sorting them by
            // created_at, as the client used to, buried the worst case on page 3.
            // A client-supplied sort still wins: this only runs when none is given.
            if (!request()->filled('sort')) {
                $this->builder->orderByRaw('(minimum_quantity - total_available_quantity) DESC');
            }
        }

        // Row-level views for the stock list, which reads `by_warehouse=1` rows (one per
        // product, warehouse and lot) rather than the per-product summary above.
        static::applyRowView($this->builder, $view);

        if ($view === 'expired_stock') {
            // Bound parameter rather than NOW(), which SQLite does not provide.
            $this->builder->havingRaw('latest_expiry_date_at IS NOT NULL AND latest_expiry_date_at <= ?', [now()]);

            // Longest expired first — FEFO applies to the clean-up too.
            if (!request()->filled('sort')) {
                $this->builder->orderBy('latest_expiry_date_at', 'asc');
            }
        }
    }

    /** Whether the listing is the console's per-product summary; see InventoryController::queryRecord(). */
    protected function isSummarised(): bool
    {
        return Http::isInternalRequest($this->request) && !$this->request->boolean('by_warehouse');
    }

    /**
     * `product`, `warehouse` and `variant` were all listed in Inventory's $filterParams
     * with no method here to act on them, so each was accepted and silently ignored —
     * the same fail-open the supplier, dock, zone and bin listings had. A product's
     * per-warehouse stock breakdown asking for one product would have been handed every
     * inventory row the company owns and shown it as that product's.
     */
    /**
     * Derived stock states, shared by the list filter and the counts endpoint so a tab's
     * count always matches what clicking it lists. "Low" uses the same rule as the
     * dashboard's Low Stock KPI: a minimum is set and available is at or below it.
     */
    public static function applyRowView($builder, ?string $view): void
    {
        switch ($view) {
            case 'low':
                $builder->where('pallet_inventories.min_quantity', '>', 0)->whereColumn('pallet_inventories.available_quantity', '<=', 'pallet_inventories.min_quantity');
                break;
            case 'out':
                $builder->where('pallet_inventories.available_quantity', '<=', 0);
                break;
            case 'expiring':
                $builder->whereNotNull('pallet_inventories.expiry_date_at')->whereBetween('pallet_inventories.expiry_date_at', [now(), now()->addDays(30)]);
                break;
            case 'expired':
                $builder->whereNotNull('pallet_inventories.expiry_date_at')->where('pallet_inventories.expiry_date_at', '<=', now());
                break;
            case 'quarantined':
                $builder->where(fn ($query) => $query->where('pallet_inventories.quarantined', '>', 0)->orWhere('pallet_inventories.status', 'quarantined'));
                break;
            case 'unbinned':
                $builder->whereNull('pallet_inventories.bin_location_uuid')->where('pallet_inventories.quantity', '>', 0);
                break;
        }
    }

    public function product(?string $productUuid)
    {
        $this->builder->where('pallet_inventories.product_uuid', $this->uuidOf(Product::class, $productUuid));
    }

    public function warehouse(?string $warehouseUuid)
    {
        $this->builder->where('pallet_inventories.warehouse_uuid', $this->uuidOf(Warehouse::class, $warehouseUuid));
    }

    /** Stock rows in one location, for the location panel's Stock here. */
    public function binLocation(?string $binLocationUuid)
    {
        $this->builder->where('pallet_inventories.bin_location_uuid', $this->uuidOf(BinLocation::class, $binLocationUuid));
    }

    public function variant(?string $variantUuid)
    {
        $this->builder->where('pallet_inventories.variant_uuid', $this->uuidOf(ProductVariant::class, $variantUuid));
    }

    public function zone(?string $zone)
    {
        $this->builder->where('pallet_inventories.zone_uuid', $this->uuidOf(WarehouseZone::class, $zone));
    }

    public function supplier(?string $supplier)
    {
        $this->builder->where('pallet_inventories.supplier_uuid', $this->uuidOf(Supplier::class, $supplier));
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
