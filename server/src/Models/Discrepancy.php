<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something about a delivery that was not as ordered, and what was decided about it.
 *
 * `status`: open, awaiting_bill, returning, returned, closed or info.
 *
 * @property string                      $uuid
 * @property string                      $public_id
 * @property ?string                     $purchase_order_uuid
 * @property ?string                     $purchase_order_item_uuid
 * @property ?string                     $supplier_uuid
 * @property ?string                     $receipt_uuid
 * @property ?string                     $receipt_line_uuid
 * @property ?string                     $inventory_uuid
 * @property ?string                     $supplier_return_uuid
 * @property ?string                     $product_uuid
 * @property int                         $number
 * @property ?string                     $type
 * @property int                         $quantity
 * @property ?float                      $value
 * @property ?string                     $currency
 * @property ?string                     $resolution
 * @property ?string                     $status
 * @property ?string                     $reason
 * @property ?string                     $note
 * @property ?string                     $created_by_uuid
 * @property ?string                     $resolved_by_uuid
 * @property ?\Illuminate\Support\Carbon $resolved_at
 * @property ?array                      $meta
 */
class Discrepancy extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_discrepancies';

    protected $publicIdType = 'discrepancy';

    protected $fillable = ['company_uuid', 'purchase_order_uuid', 'purchase_order_item_uuid', 'supplier_uuid', 'receipt_uuid', 'receipt_line_uuid', 'inventory_uuid', 'supplier_return_uuid', 'product_uuid', 'number', 'type', 'quantity', 'value', 'currency', 'resolution', 'status', 'reason', 'note', 'created_by_uuid', 'resolved_by_uuid', 'resolved_at', 'meta', 'created_at'];

    protected $casts = ['number' => 'integer', 'quantity' => 'integer', 'value' => 'float', 'resolved_at' => 'datetime', 'meta' => Json::class];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }
}
