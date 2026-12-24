<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Pallet\Models\Warehouse;

/**
 * Tenant scoping for WarehouseZone listings.
 *
 * Before this class existed the model resolved no filter at all, so
 * HasApiModelBehavior::applyCustomFilters() added no company clause and the listing
 * returned every company's rows. Per-column filtering continues to go through the
 * generic filter machinery — only the company scope is declared here.
 */
class WarehouseZoneFilter extends PalletFilter
{
    /**
     * Scope zones to one warehouse.
     *
     * The warehouse detail panel lists that building's zones. Without this the
     * listing returned every zone the company owns across every site.
     */
    public function warehouse(?string $uuid)
    {
        $this->builder->where('warehouse_uuid', $this->uuidOf(Warehouse::class, $uuid));
    }

    /**
     * The zones list's computed views: temperature-controlled zones, zones holding more
     * than their capacity (from the stock in their locations), and zones with no
     * locations yet.
     */
    public function zoneView(?string $view)
    {
        $used = '(select coalesce(sum(i.quantity), 0) from pallet_inventories i join pallet_bin_locations b on b.uuid = i.bin_location_uuid where b.zone_uuid = pallet_warehouse_zones.uuid and i.deleted_at is null and b.deleted_at is null)';

        match ($view) {
            'temperature' => $this->builder->where('temperature_controlled', true),
            'over'        => $this->builder->where('capacity', '>', 0)->whereRaw("{$used} > pallet_warehouse_zones.capacity"),
            'empty'       => $this->builder->whereNotExists(fn ($query) => $query->selectRaw('1')->from('pallet_bin_locations')->whereColumn('pallet_bin_locations.zone_uuid', 'pallet_warehouse_zones.uuid')->whereNull('pallet_bin_locations.deleted_at')),
            default       => null,
        };
    }
}
