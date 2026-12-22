<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One look at units held in quality control: what was checked, what failed, and what was
 * decided. `status` is inspecting until it is posted.
 */
class LotInspection extends Model
{
    use HasUuid;
    use HasPublicId;

    protected $table        = 'pallet_lot_inspections';
    protected $publicIdType = 'inspection';

    protected $fillable = [
        'company_uuid', 'created_by_uuid', 'inventory_uuid', 'batch_uuid', 'product_uuid', 'status', 'checks', 'quantity', 'sample', 'failed',
        'decision', 'released', 'rejected', 'release_to_uuid', 'reject_to', 'note', 'posted_by_uuid', 'posted_at', 'meta',
    ];

    protected $casts = ['checks' => Json::class, 'meta' => Json::class, 'posted_at' => 'datetime', 'quantity' => 'integer', 'sample' => 'integer', 'failed' => 'integer', 'released' => 'integer', 'rejected' => 'integer'];

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'inventory_uuid', 'uuid')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid')->withTrashed();
    }
}
