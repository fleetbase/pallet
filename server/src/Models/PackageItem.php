<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Units of one picked line in a carton, with the stock row and the hold they leave from.
 *
 * @property ?string                     $uuid
 * @property ?string                     $package_uuid
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $sales_order_item_uuid
 * @property ?string                     $pick_list_item_uuid
 * @property ?string                     $reservation_uuid
 * @property ?string                     $inventory_uuid
 * @property ?string                     $product_uuid
 * @property ?string                     $variant_uuid
 * @property ?string                     $lot_number
 * @property ?int                        $quantity
 * @property ?string                     $movement
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class PackageItem extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_package_items';

    protected $fillable = ['company_uuid', 'package_uuid', 'sales_order_uuid', 'sales_order_item_uuid', 'pick_list_item_uuid', 'reservation_uuid', 'inventory_uuid', 'product_uuid', 'variant_uuid', 'lot_number', 'quantity', 'movement', 'meta', 'created_at'];

    protected $casts = ['quantity' => 'integer', 'meta' => Json::class];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_uuid', 'uuid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
    }

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'inventory_uuid', 'uuid');
    }
}
