<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One movement a receipt wrote: units of one product, lot or serial into one stock row. `unit_cost` is in the currency stock is valued in.
 *
 * `state`: available, quarantine or damaged.
 *
 * @property string                      $uuid
 * @property ?string                     $receipt_uuid
 * @property ?string                     $purchase_order_uuid
 * @property ?string                     $purchase_order_item_uuid
 * @property ?string                     $product_uuid
 * @property ?string                     $variant_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $inventory_uuid
 * @property ?string                     $batch_uuid
 * @property ?string                     $bin_location_uuid
 * @property ?string                     $lot_number
 * @property ?string                     $serial_number
 * @property ?\Illuminate\Support\Carbon $expiry_date_at
 * @property int                         $quantity
 * @property int                         $returned
 * @property ?string                     $state
 * @property ?float                      $unit_cost
 * @property ?array                      $meta
 */
class ReceiptLine extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_receipt_lines';

    protected $fillable = ['company_uuid', 'receipt_uuid', 'purchase_order_uuid', 'purchase_order_item_uuid', 'product_uuid', 'variant_uuid', 'warehouse_uuid', 'inventory_uuid', 'batch_uuid', 'bin_location_uuid', 'lot_number', 'serial_number', 'expiry_date_at', 'quantity', 'returned', 'state', 'unit_cost', 'meta', 'created_at'];

    protected $casts = ['expiry_date_at' => 'date', 'quantity' => 'integer', 'returned' => 'integer', 'unit_cost' => 'float', 'meta' => Json::class];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class, 'receipt_uuid', 'uuid');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(BinLocation::class, 'bin_location_uuid', 'uuid');
    }
}
