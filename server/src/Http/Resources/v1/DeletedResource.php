<?php

namespace Fleetbase\Pallet\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Illuminate\Support\Str;

/**
 * Confirmation body returned when a consumable-API delete succeeds.
 *
 * Wraps whichever model was just deleted rather than one fixed type, so the two
 * fields it reads are declared here instead of coming from a @mixin.
 *
 * @property ?string                     $public_id
 * @property ?\Illuminate\Support\Carbon $deleted_at
 */
class DeletedResource extends FleetbaseResource
{
    public function toArray($request)
    {
        return [
            'id'      => $this->public_id,
            'object'  => $this->getObjectType(),
            'deleted' => true,
            'time'    => $this->deleted_at,
        ];
    }

    /** The same `object` the record itself is returned with: warehouse_zone, not warehousezone. */
    public function getObjectType(): string
    {
        return Str::snake(class_basename($this->resource));
    }
}
