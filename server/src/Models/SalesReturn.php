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
 * Goods a customer sends back.
 *
 * `status`: expected, received, inspecting, to_credit, closed or cancelled. `method`: drop_off, fleetops or carrier.
 * `settle_as`: credit_note, refund or replace.
 *
 * @property ?string                     $uuid
 * @property ?string                     $public_id
 * @property ?string                     $number
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $customer_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $status
 * @property ?string                     $method
 * @property ?\Illuminate\Support\Carbon $window_start
 * @property ?\Illuminate\Support\Carbon $window_end
 * @property ?string                     $fleetops_order_uuid
 * @property ?string                     $settle_as
 * @property ?float                      $fee_percent
 * @property ?int                        $units
 * @property ?int                        $received_units
 * @property ?string                     $currency
 * @property ?string                     $created_by_uuid
 * @property ?\Illuminate\Support\Carbon $received_at
 * @property ?string                     $received_by_uuid
 * @property ?string                     $received_dock
 * @property ?\Illuminate\Support\Carbon $inspected_at
 * @property ?string                     $inspected_by_uuid
 * @property ?string                     $note
 * @property ?string                     $credit_number
 * @property ?float                      $credit_net
 * @property ?float                      $credit_tax
 * @property ?float                      $credit_total
 * @property ?\Illuminate\Support\Carbon $credited_at
 * @property ?string                     $credited_by_uuid
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class SalesReturn extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_sales_returns';

    protected $publicIdType = 'sales_return';

    protected $fillable = ['company_uuid', 'number', 'sales_order_uuid', 'customer_uuid', 'warehouse_uuid', 'status', 'method', 'window_start', 'window_end', 'fleetops_order_uuid', 'settle_as', 'fee_percent', 'units', 'received_units', 'currency', 'created_by_uuid', 'received_at', 'received_by_uuid', 'received_dock', 'inspected_at', 'inspected_by_uuid', 'note', 'credit_number', 'credit_net', 'credit_tax', 'credit_total', 'credited_at', 'credited_by_uuid', 'meta', 'created_at'];

    protected $casts = ['fee_percent' => 'float', 'units' => 'integer', 'received_units' => 'integer', 'credit_net' => 'float', 'credit_tax' => 'float', 'credit_total' => 'float', 'window_start' => 'datetime', 'window_end' => 'datetime', 'received_at' => 'datetime', 'inspected_at' => 'datetime', 'credited_at' => 'datetime', 'meta' => Json::class];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_uuid', 'uuid');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesReturnLine::class, 'sales_return_uuid', 'uuid')->orderBy('id');
    }
}
