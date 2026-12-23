<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Cartons on their way to a customer, and whether they have left stock.
 *
 * `status`: waiting (handed over, stock leaves when the driver collects), held (it could not be posted), shipped,
 * delivered or cancelled. `method`: own_fleet, carrier or pickup. `post_at`: collection or now.
 *
 * @property ?string                     $uuid
 * @property ?string                     $public_id
 * @property ?string                     $number
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $customer_uuid
 * @property ?string                     $status
 * @property ?string                     $method
 * @property ?string                     $post_at
 * @property ?string                     $carrier
 * @property ?string                     $service
 * @property ?string                     $tracking_number
 * @property ?string                     $tracking_url
 * @property ?float                      $price
 * @property ?float                      $insured
 * @property ?string                     $currency
 * @property ?\Illuminate\Support\Carbon $ship_on
 * @property ?\Illuminate\Support\Carbon $expected_at
 * @property ?\Illuminate\Support\Carbon $window_start
 * @property ?\Illuminate\Support\Carbon $window_end
 * @property ?string                     $dock
 * @property ?string                     $fleetops_order_uuid
 * @property ?string                     $driver
 * @property ?int                        $units
 * @property ?string                     $created_by_uuid
 * @property ?\Illuminate\Support\Carbon $posted_at
 * @property ?string                     $posted_by_uuid
 * @property ?\Illuminate\Support\Carbon $delivered_at
 * @property ?array                      $problem
 * @property ?array                      $approval
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property ?string                     $carrier_key          the carrier an extension brought, when it booked this; null when the carrier was typed
 * @property ?string                     $carrier_account_uuid
 * @property ?string                     $carrier_kind         parcel or courier
 * @property ?string                     $carrier_reference    the carrier's own id of the booking
 * @property ?string                     $carrier_state        booking, booked or voided
 * @property ?string                     $carrier_status       where the carrier says it is: see Carriers\TrackingStatus
 * @property ?\Illuminate\Support\Carbon $carrier_status_at
 * @property ?\Illuminate\Support\Carbon $tracked_at
 * @property ?array                      $carrier_data
 */
class Shipment extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_shipments';

    protected $publicIdType = 'shipment';

    protected $fillable = ['company_uuid', 'number', 'sales_order_uuid', 'warehouse_uuid', 'customer_uuid', 'status', 'method', 'post_at', 'carrier', 'service', 'tracking_number', 'tracking_url', 'price', 'insured', 'currency', 'ship_on', 'expected_at', 'window_start', 'window_end', 'dock', 'fleetops_order_uuid', 'driver', 'units', 'created_by_uuid', 'posted_at', 'posted_by_uuid', 'delivered_at', 'problem', 'approval', 'meta', 'created_at', 'carrier_key', 'carrier_account_uuid', 'carrier_kind', 'carrier_reference', 'carrier_state', 'carrier_status', 'carrier_status_at', 'tracked_at', 'carrier_data'];

    protected $casts = ['price' => 'float', 'insured' => 'float', 'units' => 'integer', 'ship_on' => 'date', 'expected_at' => 'datetime', 'window_start' => 'datetime', 'window_end' => 'datetime', 'posted_at' => 'datetime', 'delivered_at' => 'datetime', 'problem' => Json::class, 'approval' => Json::class, 'meta' => Json::class, 'carrier_data' => Json::class, 'carrier_status_at' => 'datetime', 'tracked_at' => 'datetime'];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_uuid', 'uuid');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'shipment_uuid', 'uuid')->orderBy('number');
    }
}
