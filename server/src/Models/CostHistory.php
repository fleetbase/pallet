<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One change of a product’s average cost: a receipt, a landed cost, or one of them taken back.
 *
 * @property string  $uuid
 * @property ?string $product_uuid
 * @property ?string $variant_uuid
 * @property ?string $purchase_order_uuid
 * @property ?string $source_type
 * @property ?string $source_uuid
 * @property ?string $label
 * @property ?int    $quantity
 * @property ?float  $unit_cost
 * @property ?int    $on_hand
 * @property ?float  $average_before
 * @property ?float  $average_after
 * @property ?string $currency
 * @property ?string $created_by_uuid
 */
class CostHistory extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_cost_history';

    protected $fillable = ['company_uuid', 'product_uuid', 'variant_uuid', 'purchase_order_uuid', 'source_type', 'source_uuid', 'label', 'quantity', 'unit_cost', 'on_hand', 'average_before', 'average_after', 'currency', 'created_by_uuid', 'created_at'];

    protected $casts = ['quantity' => 'integer', 'unit_cost' => 'float', 'on_hand' => 'integer', 'average_before' => 'float', 'average_after' => 'float'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }
}
