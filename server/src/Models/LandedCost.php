<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A bill for bringing an order in (freight, duty), spread over the units that arrived.
 *
 * `status`: posted or reversed.
 *
 * @property string                      $uuid
 * @property string                      $public_id
 * @property ?string                     $purchase_order_uuid
 * @property ?string                     $type
 * @property ?string                     $billed_by
 * @property ?string                     $billed_by_uuid
 * @property ?string                     $invoice
 * @property ?float                      $amount
 * @property ?string                     $tax_name
 * @property ?float                      $tax_rate
 * @property ?string                     $currency
 * @property ?string                     $allocate_by
 * @property ?string                     $status
 * @property ?float                      $to_stock
 * @property ?float                      $to_used
 * @property ?string                     $posted_by_uuid
 * @property ?\Illuminate\Support\Carbon $posted_at
 * @property ?string                     $reversed_by_uuid
 * @property ?\Illuminate\Support\Carbon $reversed_at
 * @property ?array                      $meta
 */
class LandedCost extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_landed_costs';

    protected $publicIdType = 'landed_cost';

    protected $fillable = ['company_uuid', 'purchase_order_uuid', 'type', 'billed_by', 'billed_by_uuid', 'invoice', 'amount', 'tax_name', 'tax_rate', 'currency', 'allocate_by', 'status', 'to_stock', 'to_used', 'posted_by_uuid', 'posted_at', 'reversed_by_uuid', 'reversed_at', 'meta', 'created_at'];

    protected $casts = ['amount' => 'float', 'tax_rate' => 'float', 'to_stock' => 'float', 'to_used' => 'float', 'posted_at' => 'datetime', 'reversed_at' => 'datetime', 'meta' => Json::class];

    public function allocations(): HasMany
    {
        return $this->hasMany(LandedAllocation::class, 'landed_cost_uuid', 'uuid')->orderBy('id');
    }
}
