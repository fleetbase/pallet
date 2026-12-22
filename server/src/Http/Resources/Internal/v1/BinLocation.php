<?php

namespace Fleetbase\Pallet\Http\Resources\Internal\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

/**
 * A JsonResource forwards every unknown property to the model it wraps, through
 * __get. Naming that model here is what lets static analysis follow the forward;
 * without it every $this->column read is an undefined property.
 *
 * @mixin \Fleetbase\Pallet\Models\BinLocation
 */
class BinLocation extends FleetbaseResource
{
    public function toArray($request)
    {
        return [
            'id'                    => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'uuid'                  => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'             => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid'          => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'warehouse_uuid'        => $this->warehouse_uuid,
            'zone_uuid'             => $this->zone_uuid,
            'aisle_uuid'            => $this->aisle_uuid,
            'rack_uuid'             => $this->rack_uuid,
            'section_uuid'          => $this->section_uuid,
            'warehouse'             => $this->whenLoaded('warehouse', fn () => new Warehouse($this->warehouse)),
            'zone'                  => $this->whenLoaded('zone', fn () => new WarehouseZone($this->zone)),
            'bin_number'            => $this->bin_number,
            'aisle_code'            => $this->aisle_code,
            'rack_code'             => $this->rack_code,
            'level_code'            => $this->level_code,
            'stock_quantity'        => $this->when(isset($this->stock_quantity), fn () => (int) $this->stock_quantity),
            'stock_rows'            => $this->when(isset($this->stock_rows), fn () => (int) $this->stock_rows),
            'barcode'               => $this->barcode,
            'type'                  => $this->type,
            'status'                => $this->status,
            'capacity'              => $this->capacity,
            'current_volume'        => $this->current_volume,
            'available_capacity'    => $this->available_capacity,
            'utilization_percentage'=> $this->utilization_percentage,
            'dimensions'            => $this->dimensions ?? [],
            'is_pickable'           => $this->is_pickable,
            'is_replenishable'      => $this->is_replenishable,
            'priority'              => $this->priority,
            'meta'                  => $this->meta ?? [],
            'updated_at'            => $this->updated_at,
            'created_at'            => $this->created_at,
        ];
    }
}
