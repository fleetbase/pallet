<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * A purchase order as it was saved: the whole order in `snapshot`, and what it changed
 * against the one before in `diff`.
 *
 * `status`: saved, awaiting, approved, sent, confirmed, or rejected when it was taken back.
 *
 * @property string                      $uuid
 * @property string                      $purchase_order_uuid
 * @property int                         $revision
 * @property string                      $status
 * @property ?array                      $snapshot
 * @property ?array                      $diff
 * @property ?string                     $note
 * @property ?string                     $total
 * @property ?string                     $previous_total
 * @property ?array                      $send
 * @property ?string                     $created_by_uuid
 * @property ?string                     $approved_by_uuid
 * @property ?\Illuminate\Support\Carbon $approved_at
 * @property ?\Illuminate\Support\Carbon $sent_at
 * @property ?\Illuminate\Support\Carbon $confirmed_at
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class PurchaseRevision extends Model
{
    use HasUuid;

    protected $table = 'pallet_purchase_revisions';

    protected $fillable = ['company_uuid', 'purchase_order_uuid', 'revision', 'status', 'snapshot', 'diff', 'note', 'total', 'previous_total', 'send', 'created_by_uuid', 'approved_by_uuid', 'approved_at', 'sent_at', 'confirmed_at', 'created_at'];

    protected $casts = ['snapshot' => Json::class, 'diff' => Json::class, 'send' => Json::class, 'approved_at' => 'datetime', 'sent_at' => 'datetime', 'confirmed_at' => 'datetime', 'revision' => 'integer'];
}
