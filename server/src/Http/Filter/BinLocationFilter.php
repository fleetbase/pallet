<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;

/**
 * Tenant scoping for BinLocation listings.
 *
 * Before this class existed the model resolved no filter at all, so
 * HasApiModelBehavior::applyCustomFilters() added no company clause and the listing
 * returned every company's rows. Per-column filtering continues to go through the
 * generic filter machinery — only the company scope is declared here.
 */
class BinLocationFilter extends PalletFilter
{
    /**
     * Scope bins to one warehouse.
     *
     * Bins belong to a building before they belong to anything else.
     */
    public function warehouse(?string $uuid)
    {
        $this->builder->where('warehouse_uuid', $this->uuidOf(Warehouse::class, $uuid));
    }

    /**
     * Scope bins to one zone.
     *
     * Drilling from a zone to its bins. SCREENS.md section C's must-never for
     * facilities is showing a warehouse's bins as a flat 4,000-row list, so bins are
     * always reached through their zone rather than listed whole.
     */
    public function zone(?string $uuid)
    {
        $this->builder->where('zone_uuid', $this->uuidOf(WarehouseZone::class, $uuid));
    }

    /**
     * The locations list's computed views: incomplete (active but in no zone), empty
     * (no stock), and over capacity (more units than the location holds).
     */
    public function locationView(?string $view)
    {
        $stock = '(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.bin_location_uuid = pallet_bin_locations.uuid and i.deleted_at is null)';

        match ($view) {
            'incomplete' => $this->builder->whereNull('zone_uuid')->where('status', '!=', 'inactive'),
            'empty'      => $this->builder->whereRaw("{$stock} = 0"),
            'over'       => $this->builder->where('capacity', '>', 0)->whereRaw("{$stock} > pallet_bin_locations.capacity"),
            default      => null,
        };
    }
}
