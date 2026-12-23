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
 * A carton of an order. `status`: open or closed. Sizes are in centimetres and weights in kilograms.
 *
 * @property ?string                     $uuid
 * @property ?string                     $public_id
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $packing_uuid
 * @property ?string                     $shipment_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?int                        $number
 * @property ?string                     $status
 * @property ?string                     $box
 * @property ?float                      $length
 * @property ?float                      $width
 * @property ?float                      $height
 * @property ?float                      $weight
 * @property ?float                      $expected_weight
 * @property ?string                     $accepted_by_uuid
 * @property ?\Illuminate\Support\Carbon $closed_at
 * @property ?string                     $closed_by_uuid
 * @property ?\Illuminate\Support\Carbon $label_printed_at
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class Package extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_packages';

    protected $publicIdType = 'package';

    protected $fillable = ['company_uuid', 'sales_order_uuid', 'packing_uuid', 'shipment_uuid', 'warehouse_uuid', 'number', 'status', 'box', 'length', 'width', 'height', 'weight', 'expected_weight', 'accepted_by_uuid', 'closed_at', 'closed_by_uuid', 'label_printed_at', 'meta', 'created_at'];

    protected $casts = ['number' => 'integer', 'length' => 'float', 'width' => 'float', 'height' => 'float', 'weight' => 'float', 'expected_weight' => 'float', 'closed_at' => 'datetime', 'label_printed_at' => 'datetime', 'meta' => Json::class];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_uuid', 'uuid');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_uuid', 'uuid');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'package_uuid', 'uuid')->orderBy('id');
    }
}
