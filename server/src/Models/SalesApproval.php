<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * Somebody with more say has to agree first: `kind` is reserve (units over a person's limit) or
 * credit (an order over the customer's limit). `status`: waiting, approved, rejected or withdrawn.
 */
class SalesApproval extends Model
{
    use HasUuid;

    protected $table = 'pallet_sales_approvals';

    protected $fillable = ['company_uuid', 'sales_order_uuid', 'kind', 'units', 'amount', 'payload', 'status', 'why', 'reason', 'requested_by_uuid', 'decided_by_uuid', 'decided_at'];

    protected $casts = ['payload' => Json::class, 'units' => 'integer', 'amount' => 'float', 'decided_at' => 'datetime'];
}
