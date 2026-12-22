<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Somebody who works at a warehouse, and as what. */
class WarehouseMember extends Model
{
    use HasUuid;
    use SoftDeletes;

    /** @var string */
    protected $table = 'pallet_warehouse_members';

    /** @var array<int, string> */
    protected $fillable = ['company_uuid', 'warehouse_uuid', 'user_uuid', 'role', 'zones', 'shift', 'device'];

    /** @var array<string, string> */
    protected $casts = ['zones' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uuid', 'uuid');
    }
}
