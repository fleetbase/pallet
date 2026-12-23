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
 * A delivery taken in against a purchase order. A draft keeps what the receiver has scanned in `draft`; posting turns it into receipt lines.
 *
 * `status`: draft, posted or reversed.
 *
 * @property string                      $uuid
 * @property string                      $public_id
 * @property ?string                     $purchase_order_uuid
 * @property ?string                     $supplier_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $number
 * @property ?string                     $status
 * @property ?string                     $delivery_note
 * @property ?string                     $dock_uuid
 * @property ?\Illuminate\Support\Carbon $arrived_at
 * @property bool                        $put_away_later
 * @property ?array                      $draft
 * @property int                         $line_count
 * @property int                         $units
 * @property int                         $accepted
 * @property int                         $quarantined
 * @property int                         $damaged
 * @property ?float                      $value
 * @property ?string                     $currency
 * @property ?string                     $started_by_uuid
 * @property ?\Illuminate\Support\Carbon $started_at
 * @property ?string                     $posted_by_uuid
 * @property ?\Illuminate\Support\Carbon $posted_at
 * @property ?string                     $reversed_by_uuid
 * @property ?\Illuminate\Support\Carbon $reversed_at
 * @property ?string                     $reverse_reason
 * @property ?array                      $meta
 */
class Receipt extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_receipts';

    protected $publicIdType = 'receipt';

    protected $fillable = ['company_uuid', 'purchase_order_uuid', 'supplier_uuid', 'warehouse_uuid', 'number', 'status', 'delivery_note', 'dock_uuid', 'arrived_at', 'put_away_later', 'draft', 'line_count', 'units', 'accepted', 'quarantined', 'damaged', 'value', 'currency', 'started_by_uuid', 'started_at', 'posted_by_uuid', 'posted_at', 'reversed_by_uuid', 'reversed_at', 'reverse_reason', 'meta', 'created_at'];

    protected $casts = ['arrived_at' => 'datetime', 'put_away_later' => 'boolean', 'draft' => Json::class, 'line_count' => 'integer', 'units' => 'integer', 'accepted' => 'integer', 'quarantined' => 'integer', 'damaged' => 'integer', 'value' => 'float', 'started_at' => 'datetime', 'posted_at' => 'datetime', 'reversed_at' => 'datetime', 'meta' => Json::class];

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class, 'receipt_uuid', 'uuid')->orderBy('id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }
}
