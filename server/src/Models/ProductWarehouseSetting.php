<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasUuid;

/**
 * A product's reorder point, order quantity and maximum in one warehouse. A value left
 * empty falls back to the product's own.
 *
 * @property string $product_uuid
 * @property string $warehouse_uuid
 * @property ?int   $reorder_point
 * @property ?int   $reorder_quantity
 * @property ?int   $min_quantity
 * @property ?int   $max_quantity
 */
class ProductWarehouseSetting extends Model
{
    use HasUuid;
    use HasApiModelBehavior;

    /** @var string */
    protected $table = 'pallet_product_warehouse_settings';

    /** @var string */
    protected $payloadKey = 'product_warehouse_setting';

    /** @var array<int, string> */
    protected $fillable = [
        'company_uuid',
        'product_uuid',
        'warehouse_uuid',
        'reorder_point',
        'reorder_quantity',
        'min_quantity',
        'max_quantity',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'reorder_point'    => 'integer',
        'reorder_quantity' => 'integer',
        'min_quantity'     => 'integer',
        'max_quantity'     => 'integer',
    ];
}
