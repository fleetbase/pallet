<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * An order kept to start others from.
 */
class SalesTemplate extends Model
{
    use HasUuid;

    protected $table = 'pallet_sales_templates';

    protected $fillable = ['company_uuid', 'name', 'data', 'created_by_uuid'];

    protected $casts = ['data' => Json::class];
}
