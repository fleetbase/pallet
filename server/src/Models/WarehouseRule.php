<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One step of a warehouse’s put-away order: when it applies, where it sends stock and how a location is chosen there. */
class WarehouseRule extends Model
{
    use HasUuid;
    use SoftDeletes;

    /** @var string */
    protected $table = 'pallet_warehouse_rules';

    /** @var array<int, string> */
    protected $fillable = ['company_uuid', 'warehouse_uuid', 'position', 'when_type', 'when_value', 'target_type', 'target_value', 'choose_by', 'is_on'];

    /** @var array<string, string> */
    protected $casts = ['is_on' => 'boolean', 'position' => 'integer'];
}
