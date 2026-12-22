<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A truck’s booked time at a dock. */
class DockAppointment extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    /** @var string */
    protected $table = 'pallet_dock_appointments';

    /** @var string */
    protected $publicIdType = 'dock_appointment';

    /** @var array<int, string> */
    protected $fillable = ['company_uuid', 'created_by_uuid', 'warehouse_uuid', 'dock_uuid', 'direction', 'subject_type', 'subject_uuid', 'subject_number', 'party', 'pallets', 'starts_at', 'ends_at', 'arrived_at', 'departed_at', 'status', 'notes'];

    /** @var array<string, string> */
    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'arrived_at' => 'datetime', 'departed_at' => 'datetime', 'pallets' => 'integer'];

    public function dock(): BelongsTo
    {
        return $this->belongsTo(WarehouseDock::class, 'dock_uuid', 'uuid');
    }
}
