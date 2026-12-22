<?php

namespace Fleetbase\Pallet\Http\Resources\Internal\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

/**
 * A JsonResource forwards every unknown property to the model it wraps, through
 * __get. Naming that model here is what lets static analysis follow the forward;
 * without it every $this->column read is an undefined property.
 *
 * @mixin \Fleetbase\Pallet\Models\WarehouseZone
 */
class WarehouseZone extends FleetbaseResource
{
    public function toArray($request)
    {
        return [
            'id'                     => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'uuid'                   => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'              => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid'           => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'warehouse_uuid'         => $this->warehouse_uuid,
            'warehouse'              => $this->whenLoaded('warehouse', fn () => new Warehouse($this->warehouse)),
            'name'                   => $this->name,
            'code'                   => $this->code,
            'type'                   => $this->type,
            'status'                 => $this->status,
            'temperature_controlled' => $this->temperature_controlled,
            'temperature_range'      => $this->temperature_range,
            'capacity'               => $this->capacity,
            'current_utilization'    => $this->current_utilization,
            'utilization_percentage' => $this->utilization_percentage,
            'locations_count'        => $this->when(isset($this->bin_locations_count), fn () => (int) $this->bin_locations_count),
            'used'                   => $this->when(isset($this->used), fn () => (int) $this->used),
            'meta'                   => $this->meta ?? [],
            'updated_at'             => $this->updated_at,
            'created_at'             => $this->created_at,
        ];
    }
}
