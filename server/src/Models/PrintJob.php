<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/** What was sent to a printer, so it can be printed again. */
class PrintJob extends Model
{
    use HasUuid;
    use SoftDeletes;

    /** @var string */
    protected $table = 'pallet_print_jobs';

    /** @var array<int, string> */
    protected $fillable = ['company_uuid', 'created_by_uuid', 'warehouse_uuid', 'kind', 'title', 'labels', 'status', 'request'];

    /** @var array<string, string> */
    protected $casts = ['request' => 'array', 'labels' => 'integer'];
}
