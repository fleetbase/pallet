<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One line of a return: what was sent, what came back, and what inspection decided in `results`.
 *
 * @property ?string                     $uuid
 * @property ?string                     $sales_return_uuid
 * @property ?string                     $sales_order_item_uuid
 * @property ?string                     $product_uuid
 * @property ?string                     $variant_uuid
 * @property ?string                     $lot_number
 * @property ?string                     $batch_uuid
 * @property ?int                        $shipped
 * @property ?int                        $expected
 * @property ?int                        $received
 * @property ?int                        $closed_short
 * @property ?string                     $reason
 * @property ?string                     $condition
 * @property bool                        $is_extra
 * @property ?array                      $results
 * @property ?string                     $inventory_uuid
 * @property ?float                      $unit_price
 * @property ?float                      $unit_cost
 * @property ?float                      $fee
 * @property ?float                      $credit
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class SalesReturnLine extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_sales_return_lines';

    protected $fillable = ['company_uuid', 'sales_return_uuid', 'sales_order_item_uuid', 'product_uuid', 'variant_uuid', 'lot_number', 'batch_uuid', 'shipped', 'expected', 'received', 'closed_short', 'reason', 'condition', 'is_extra', 'results', 'inventory_uuid', 'unit_price', 'unit_cost', 'fee', 'credit', 'meta', 'created_at'];

    protected $casts = ['shipped' => 'integer', 'expected' => 'integer', 'received' => 'integer', 'closed_short' => 'integer', 'is_extra' => 'boolean', 'results' => Json::class, 'unit_price' => 'float', 'unit_cost' => 'float', 'fee' => 'float', 'credit' => 'float', 'meta' => Json::class];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_uuid', 'uuid');
    }
}
