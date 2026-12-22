<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Packing one order: at which station, what turned up that does not belong, how its slip prints.
 * `status`: open or finished.
 *
 * @property ?string                     $uuid
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $status
 * @property ?string                     $station
 * @property ?string                     $started_by_uuid
 * @property ?string                     $finished_by_uuid
 * @property ?\Illuminate\Support\Carbon $finished_at
 * @property ?array                      $extras
 * @property bool                        $hide_prices
 * @property ?\Illuminate\Support\Carbon $slip_printed_at
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class Packing extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_packings';

    protected $fillable = ['company_uuid', 'sales_order_uuid', 'warehouse_uuid', 'status', 'station', 'started_by_uuid', 'finished_by_uuid', 'finished_at', 'extras', 'hide_prices', 'slip_printed_at', 'meta', 'created_at'];

    protected $casts = ['extras' => Json::class, 'meta' => Json::class, 'hide_prices' => 'boolean', 'finished_at' => 'datetime', 'slip_printed_at' => 'datetime'];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_uuid', 'uuid');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }
}
