<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                        $id
 * @property string                      $uuid
 * @property ?string                     $public_id
 * @property ?string                     $company_uuid
 * @property ?string                     $product_uuid
 * @property ?string                     $variant_uuid
 * @property ?string                     $inventory_uuid
 * @property ?string                     $warehouse_uuid
 * @property ?string                     $order_uuid
 * @property ?string                     $sales_order_uuid
 * @property ?string                     $pick_list_uuid
 * @property ?int                        $quantity
 * @property ?\Illuminate\Support\Carbon $reserved_at
 * @property ?\Illuminate\Support\Carbon $expires_at
 * @property ?\Illuminate\Support\Carbon $released_at
 * @property ?string                     $status
 * @property ?string                     $type
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property ?\Illuminate\Support\Carbon $updated_at
 * @property ?\Illuminate\Support\Carbon $deleted_at
 * @property Inventory|null              $inventory
 * @property PickList|null               $pickList
 * @property Product|null                $product
 * @property SalesOrder|null             $salesOrder
 * @property ProductVariant|null         $variant
 * @property Warehouse|null              $warehouse
 * @property mixed                       $is_expired
 * @property mixed                       $is_active
 * @property ?string                     $release_reason
 */
class InventoryReservation extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use TracksApiCredential;
    use HasOperationalAuditTrail;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'pallet_inventory_reservations';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'inventory_reservation';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'reservation';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'number',
        'created_by_uuid',
        'batch_uuid',
        'stock_transfer_uuid',
        'customer_uuid',
        'customer_type',
        'held_for',
        'note',
        'release_reason',
        'released_by_uuid',
        'allocated_at',
        'company_uuid',
        'product_uuid',
        'variant_uuid',
        'inventory_uuid',
        'warehouse_uuid',
        'order_uuid',
        'sales_order_uuid',
        'sales_order_item_uuid',
        'pick_list_uuid',
        'quantity',
        'reserved_at',
        'expires_at',
        'released_at',
        'status',
        'type',
        'meta',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta'        => Json::class,
        'quantity'    => 'integer',
        'reserved_at' => 'datetime',
        'expires_at'  => 'datetime',
        'released_at' => 'datetime',
        'allocated_at'=> 'datetime',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = ['is_expired', 'is_active'];

    /**
     * Relationships to eager load.
     *
     * @var array<int, string>
     */
    protected $with = ['product', 'variant', 'warehouse', 'salesOrder'];

    /**
     * Searchable columns.
     *
     * @var array
     */
    protected $searchableColumns = ['status', 'type'];

    /**
     * Get the product.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
    }

    /**
     * Get the inventory record.
     */
    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'inventory_uuid', 'uuid');
    }

    /**
     * Get the warehouse.
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    /**
     * Get the sales order.
     *
     * `withOnly([])` discards SalesOrder's own $with, which is
     * ['customer', 'warehouse', 'items.product', 'items.variant', 'items.warehouse',
     * 'items.inventory']. Because this relation sits in this model's $with, every
     * reservation query was hydrating an entire order — its customer, its warehouse,
     * all of its line items and four relations per item — for each row of the
     * reservations list, and the resource then emitted none of it.
     *
     * A reservation only ever needs the order's identity, so nothing below the order
     * is loaded. Anything that needs the line items should load them explicitly.
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_uuid', 'uuid')->withOnly([]);
    }

    /**
     * Get the pick list.
     */
    public function pickList(): BelongsTo
    {
        return $this->belongsTo(PickList::class, 'pick_list_uuid', 'uuid');
    }

    /**
     * Check if reservation is expired.
     *
     * @return bool
     */
    public function getIsExpiredAttribute()
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    /**
     * Check if reservation is active.
     *
     * @return bool
     */
    public function getIsActiveAttribute()
    {
        return $this->status === 'active' && !$this->is_expired;
    }

    /**
     * Release the reservation.
     *
     * @return bool
     */
    public function release()
    {
        if ($this->status !== 'active') {
            return false;
        }

        try {
            Holds::release($this, null, $this->release_reason);
        } catch (\RuntimeException $e) {
            if ($e instanceof \Illuminate\Database\QueryException) {
                throw $e;
            }

            return false;
        }
        $this->refresh();

        return true;
    }

    /**
     * Fulfill the reservation.
     *
     * @return bool
     */
    public function fulfill()
    {
        if ($this->status !== 'active') {
            return false;
        }

        $result = DB::transaction(function () {
            // re-check under lock: a concurrent release/fulfill may already have
            // transitioned this reservation, and committing twice deducts twice
            $locked = static::whereKey($this->getKey())->lockForUpdate()->first();

            if (!$locked || $locked->status !== 'active') {
                return false;
            }

            if ($locked->inventory_uuid) {
                $inventory = $locked->inventory()->lockForUpdate()->first();

                if (!$inventory || !$inventory->commitReserved($locked->quantity)) {
                    return false;
                }
            }

            $locked->status = 'fulfilled';

            return $locked->save();
        });

        if ($result) {
            $this->refresh();
        }

        return $result;
    }

    /**
     * Use up units of the hold that were just shipped. The stock row is already changed
     * by the caller: a hold used in full is fulfilled, one used in part keeps the rest.
     */
    public function consume(int $quantity): bool
    {
        if ($quantity >= (int) $this->quantity) {
            $this->status = 'fulfilled';
        } else {
            $this->quantity = (int) $this->quantity - $quantity;
        }

        return $this->save();
    }

    /**
     * Scope to get active reservations.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (!$model->reserved_at) {
                $model->reserved_at = now();
            }
            if (!$model->status) {
                $model->status = 'active';
            }
            if (!$model->type) {
                $model->type = 'soft'; // soft or hard reservation
            }
            if (!$model->number) {
                $model->number = Holds::nextNumber($model->company_uuid ?? session('company'));
            }
            // the company's hold expiry, when one is set, for holds that name none
            if (!$model->expires_at && !data_get($model->meta, 'never_expires')) {
                $hours = (int) \Fleetbase\Pallet\Support\PalletSettings::get('reservations.hold_expiry_hours', null, $model->company_uuid ?? session('company'));
                if ($hours > 0) {
                    $model->expires_at = now()->addHours($hours);
                }
            }
        });
    }
}
