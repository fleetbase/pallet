<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Units of one stock row on a return to a supplier.
 *
 * @property string  $uuid
 * @property ?string $supplier_return_uuid
 * @property ?string $receipt_line_uuid
 * @property ?string $purchase_order_item_uuid
 * @property ?string $discrepancy_uuid
 * @property ?string $product_uuid
 * @property ?string $variant_uuid
 * @property ?string $inventory_uuid
 * @property ?string $from_inventory_uuid
 * @property ?string $from_location
 * @property ?string $lot_number
 * @property ?string $reason
 * @property int     $quantity
 * @property ?float  $unit_cost
 * @property ?string $movement
 * @property ?array  $meta
 */
class SupplierReturnLine extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_supplier_return_lines';

    protected $fillable = ['company_uuid', 'supplier_return_uuid', 'receipt_line_uuid', 'purchase_order_item_uuid', 'discrepancy_uuid', 'product_uuid', 'variant_uuid', 'inventory_uuid', 'from_inventory_uuid', 'from_location', 'lot_number', 'reason', 'quantity', 'unit_cost', 'movement', 'meta', 'created_at'];

    protected $casts = ['quantity' => 'integer', 'unit_cost' => 'float', 'meta' => Json::class];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }
}
