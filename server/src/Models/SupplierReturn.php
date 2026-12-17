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
 * Units going back to a supplier and the credit expected for them.
 *
 * `status`: draft, awaiting_pickup, shipped, credited or cancelled. `settle_as`: credit_note, refund or replacement.
 *
 * @property string                      $uuid
 * @property string                      $public_id
 * @property ?string                     $supplier_uuid
 * @property ?string                     $purchase_order_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $number
 * @property ?string                     $status
 * @property ?string                     $rma_number
 * @property ?string                     $ship_by
 * @property ?\Illuminate\Support\Carbon $pickup_at
 * @property ?string                     $driver
 * @property ?string                     $settle_as
 * @property int                         $units
 * @property ?float                      $value
 * @property ?float                      $tax
 * @property ?string                     $tax_name
 * @property ?string                     $currency
 * @property ?float                      $credit_amount
 * @property ?string                     $credit_reference
 * @property ?\Illuminate\Support\Carbon $credited_at
 * @property ?string                     $created_by_uuid
 * @property ?\Illuminate\Support\Carbon $shipped_at
 * @property ?string                     $shipped_by_uuid
 * @property ?array                      $meta
 */
class SupplierReturn extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_supplier_returns';

    protected $publicIdType = 'supplier_return';

    protected $fillable = ['company_uuid', 'supplier_uuid', 'purchase_order_uuid', 'warehouse_uuid', 'number', 'status', 'rma_number', 'ship_by', 'pickup_at', 'driver', 'settle_as', 'units', 'value', 'tax', 'tax_name', 'currency', 'credit_amount', 'credit_reference', 'credited_at', 'created_by_uuid', 'shipped_at', 'shipped_by_uuid', 'meta', 'created_at'];

    protected $casts = ['pickup_at' => 'date', 'units' => 'integer', 'value' => 'float', 'tax' => 'float', 'credit_amount' => 'float', 'credited_at' => 'datetime', 'shipped_at' => 'datetime', 'meta' => Json::class];

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierReturnLine::class, 'supplier_return_uuid', 'uuid')->orderBy('id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }
}
