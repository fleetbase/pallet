<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of the approval of a purchase order, or of a revision of it.
 *
 * `status`: queued until the steps before it are through, waiting, then approved, rejected,
 * withdrawn or expired. `candidates` are the people who may decide it; `approver_uuid` is the
 * one who was asked.
 *
 * @property string                          $uuid
 * @property string                          $purchase_order_uuid
 * @property int                             $revision
 * @property int                             $step
 * @property ?string                         $rule
 * @property ?string                         $who
 * @property ?array                          $candidates
 * @property ?string                         $approver_uuid
 * @property ?string                         $requested_by_uuid
 * @property ?string                         $message
 * @property string                          $status
 * @property ?string                         $decided_by_uuid
 * @property ?\Illuminate\Support\Carbon     $decided_at
 * @property ?string                         $reason
 * @property ?string                         $comment
 * @property bool                            $keeps_earlier
 * @property ?string                         $token
 * @property ?\Illuminate\Support\Carbon     $asked_at
 * @property ?\Illuminate\Support\Carbon     $expires_at
 */
class PurchaseApproval extends Model
{
    use HasUuid;

    protected $table = 'pallet_purchase_approvals';

    protected $fillable = [
        'company_uuid', 'purchase_order_uuid', 'revision', 'step', 'rule', 'who', 'candidates', 'approver_uuid', 'requested_by_uuid', 'message', 'status',
        'decided_by_uuid', 'decided_at', 'reason', 'comment', 'keeps_earlier', 'token', 'asked_at', 'expires_at',
    ];

    protected $casts = ['candidates' => Json::class, 'decided_at' => 'datetime', 'asked_at' => 'datetime', 'expires_at' => 'datetime', 'keeps_earlier' => 'boolean', 'revision' => 'integer', 'step' => 'integer'];

    protected $hidden = ['token'];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }
}
