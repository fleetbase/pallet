<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Wave rules somebody kept to use again.
 *
 * @property ?string                     $uuid
 * @property ?string                     $name
 * @property ?array                      $rules
 * @property ?array                      $options
 * @property ?string                     $created_by_uuid
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class WaveTemplate extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'pallet_wave_templates';

    protected $fillable = ['company_uuid', 'name', 'rules', 'options', 'created_by_uuid', 'created_at'];

    protected $casts = ['rules' => Json::class, 'options' => Json::class];
}
