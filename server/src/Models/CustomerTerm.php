<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * What is agreed with a customer whenever they buy. Money is in minor units.
 */
class CustomerTerm extends Model
{
    use HasUuid;

    protected $table = 'pallet_customer_terms';

    protected $fillable = ['company_uuid', 'customer_uuid', 'price_list', 'credit_limit', 'currency', 'min_shelf_days', 'allow_partial', 'delivery_method'];

    protected $casts = ['credit_limit' => 'float', 'min_shelf_days' => 'integer', 'allow_partial' => 'boolean'];
}
