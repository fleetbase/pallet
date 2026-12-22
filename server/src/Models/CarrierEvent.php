<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something a carrier said happened to a booking, asked for or told. `status` is one of Carriers\TrackingStatus.
 *
 * @property ?string                     $uuid
 * @property ?string                     $shipment_uuid
 * @property ?string                     $sales_return_uuid
 * @property ?string                     $status
 * @property ?string                     $code
 * @property ?string                     $description
 * @property ?string                     $location
 * @property ?string                     $tracking_number
 * @property ?\Illuminate\Support\Carbon $occurred_at
 * @property ?string                     $source
 * @property ?string                     $fingerprint
 */
class CarrierEvent extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_carrier_events';

    protected $fillable = ['company_uuid', 'shipment_uuid', 'sales_return_uuid', 'carrier', 'status', 'code', 'description', 'location', 'tracking_number', 'occurred_at', 'source', 'fingerprint'];

    protected $casts = ['occurred_at' => 'datetime'];
}
