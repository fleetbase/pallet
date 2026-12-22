<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What one landed cost put on one order line. `rows` names the stock rows whose unit cost it raised, and by how much.
 *
 * @property string  $uuid
 * @property ?string $landed_cost_uuid
 * @property ?string $purchase_order_item_uuid
 * @property ?string $product_uuid
 * @property ?string $variant_uuid
 * @property int     $units
 * @property int     $in_stock
 * @property ?float  $amount
 * @property ?float  $to_stock
 * @property ?float  $to_used
 * @property ?array  $stock_rows
 */
class LandedAllocation extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_landed_allocations';

    protected $fillable = ['company_uuid', 'landed_cost_uuid', 'purchase_order_item_uuid', 'product_uuid', 'variant_uuid', 'units', 'in_stock', 'amount', 'to_stock', 'to_used', 'stock_rows', 'created_at'];

    protected $casts = ['units' => 'integer', 'in_stock' => 'integer', 'amount' => 'float', 'to_stock' => 'float', 'to_used' => 'float', 'stock_rows' => Json::class];
}
