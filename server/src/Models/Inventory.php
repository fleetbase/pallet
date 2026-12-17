<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                                                                $id
 * @property string                                                              $uuid
 * @property ?string                                                             $public_id
 * @property ?string                                                             $status
 * @property ?string                                                             $company_uuid
 * @property ?string                                                             $created_by_uuid
 * @property ?string                                                             $product_uuid
 * @property ?string                                                             $variant_uuid
 * @property ?string                                                             $warehouse_uuid
 * @property ?string                                                             $bin_location_uuid
 * @property ?string                                                             $zone_uuid
 * @property ?string                                                             $supplier_uuid
 * @property ?string                                                             $batch_uuid
 * @property ?string                                                             $lot_number
 * @property ?string                                                             $serial_number
 * @property ?string                                                             $uom
 * @property ?string                                                             $comments
 * @property ?int                                                                $quantity
 * @property ?int                                                                $reserved_quantity
 * @property ?int                                                                $available_quantity
 * @property ?int                                                                $quarantined
 * @property ?int                                                                $on_order
 * @property ?int                                                                $in_transit
 * @property ?int                                                                $min_quantity
 * @property ?int                                                                $max_quantity
 * @property ?int                                                                $reorder_point
 * @property ?string                                                             $unit_cost
 * @property ?array                                                              $meta
 * @property ?\Illuminate\Support\Carbon                                         $expiry_date_at
 * @property ?\Illuminate\Support\Carbon                                         $received_at
 * @property ?\Illuminate\Support\Carbon                                         $last_counted_at
 * @property ?\Illuminate\Support\Carbon                                         $created_at
 * @property ?\Illuminate\Support\Carbon                                         $updated_at
 * @property ?\Illuminate\Support\Carbon                                         $deleted_at
 * @property ?\Illuminate\Support\Carbon                                         $manufactured_date_at
 * @property Batch|null                                                          $batch
 * @property BinLocation|null                                                    $binLocation
 * @property Product|null                                                        $product
 * @property \Illuminate\Database\Eloquent\Collection<int, InventoryReservation> $reservations
 * @property Supplier|null                                                       $supplier
 * @property \Illuminate\Database\Eloquent\Collection<int, StockTransaction>     $transactions
 * @property ProductVariant|null                                                 $variant
 * @property Warehouse|null                                                      $warehouse
 * @property WarehouseZone|null                                                  $zone
 * @property mixed                                                               $incrementing_id
 * @property mixed                                                               $is_low_stock
 * @property mixed                                                               $is_out_of_stock
 * @property mixed                                                               $is_expired
 * @property mixed                                                               $is_expiring_soon
 * @property mixed                                                               $days_until_expiry
 * @property mixed                                                               $total_value
 */
class Inventory extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasMetaAttributes;
    use HasOperationalAuditTrail;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'pallet_inventories';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'inventory';

    /**
     * The type of `public_id` to generate.
     *
     * @var string
     */
    protected $publicIdType = 'inventory';

    /**
     * These attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['product.name', 'variant.name', 'variant.sku', 'warehouse.address', 'comments', 'lot_number', 'serial_number'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        // there is no `supplier` column — only supplier_uuid. The console's
        // inventory serializer embeds the supplier relation, so every update sent a
        // `supplier` key, this let it through to the UPDATE, and MySQL answered
        // "Unknown column 'supplier' in 'field list'" for every save.
        'supplier_uuid',
        'company_uuid',
        'created_by_uuid',
        'product_uuid',
        'variant_uuid',
        'warehouse_uuid',
        'batch_uuid',
        'bin_location_uuid',
        'zone_uuid',
        'quantity',
        'reserved_quantity',
        'available_quantity',
        'in_transit',
        'on_order',
        'quarantined',
        'damaged',
        'label_printed_at',
        'min_quantity',
        'max_quantity',
        'reorder_point',
        'lot_number',
        'serial_number',
        'uom',
        'unit_cost',
        'manufactured_date_at',
        'expiry_date_at',
        'received_at',
        'last_counted_at',
        'comments',
        'status',
        'meta',
    ];

    public $timestamps = true;

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta'                => Json::class,
        'quantity'            => 'integer',
        'reserved_quantity'   => 'integer',
        'available_quantity'  => 'integer',
        'in_transit'          => 'integer',
        'on_order'            => 'integer',
        'quarantined'         => 'integer',
        'damaged'             => 'integer',
        'label_printed_at'    => 'datetime',
        'min_quantity'        => 'integer',
        'max_quantity'        => 'integer',
        'reorder_point'       => 'integer',
        'unit_cost'           => 'decimal:2',
        'expiry_date_at'      => 'datetime',
        'manufactured_date_at'=> 'datetime',
        'received_at'         => 'datetime',
        'last_counted_at'     => 'datetime',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'incrementing_id',
        'is_low_stock',
        'is_out_of_stock',
        'is_expired',
        'is_expiring_soon',
        'days_until_expiry',
        'total_value',
    ];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array<int, string>
     */
    protected $hidden = [];

    /**
     * @var array<int, string>
     */
    protected $with = ['product', 'variant', 'batch', 'warehouse', 'supplier', 'binLocation'];

    protected $filterParams = [
        'comments',
        'expiry_date_at',
        'status',
        'company',
        'createdBy',
        'lot_number',
        'serial_number',
        'warehouse',
        'product',
        'variant',
    ];

    public function getIncrementingIdAttribute(): ?int
    {
        return static::select('id')->where('uuid', $this->uuid)->value('id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'batch_uuid', 'uuid');
    }

    public function binLocation(): BelongsTo
    {
        return $this->belongsTo(BinLocation::class, 'bin_location_uuid', 'uuid');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(WarehouseZone::class, 'zone_uuid', 'uuid');
    }

    /**
     * Get inventory reservations.
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(InventoryReservation::class, 'inventory_uuid', 'uuid');
    }

    /**
     * Get stock transactions for this inventory.
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class, 'inventory_uuid', 'uuid');
    }

    /**
     * Check if stock is low.
     *
     * @return bool
     */
    public function getIsLowStockAttribute()
    {
        return $this->available_quantity <= $this->min_quantity;
    }

    /**
     * Check if out of stock.
     *
     * @return bool
     */
    public function getIsOutOfStockAttribute()
    {
        return $this->available_quantity <= 0;
    }

    /**
     * Check if expired.
     *
     * @return bool
     */
    public function getIsExpiredAttribute()
    {
        return $this->expiry_date_at && $this->expiry_date_at->isPast();
    }

    /**
     * Check if expiring soon (within 30 days).
     *
     * @return bool
     */
    public function getIsExpiringSoonAttribute()
    {
        if (!$this->expiry_date_at) {
            return false;
        }

        return $this->expiry_date_at->isFuture() && (int) $this->expiry_date_at->diffInDays(now(), true) <= 30;
    }

    /**
     * Get days until expiry.
     *
     * @return int|null
     */
    public function getDaysUntilExpiryAttribute()
    {
        if (!$this->expiry_date_at) {
            return null;
        }

        if ($this->is_expired) {
            return 0;
        }

        return (int) $this->expiry_date_at->diffInDays(now(), true);
    }

    /**
     * Get total inventory value.
     *
     * @return float
     */
    public function getTotalValueAttribute()
    {
        return $this->quantity * ($this->unit_cost ?? $this->product->unit_cost ?? 0);
    }

    /**
     * Reserve quantity.
     *
     * @param int $quantity
     *
     * @return bool
     */
    public function reserve($quantity)
    {
        $quantity = (int) $quantity;

        if ($quantity <= 0 || $this->available_quantity < $quantity) {
            return false;
        }

        $this->reserved_quantity += $quantity;
        $this->syncAvailableQuantity();

        $saved = $this->save();

        if ($saved) {
            $this->recordStockTransaction('reserved', $quantity);
        }

        return $saved;
    }

    /**
     * Release reservation.
     *
     * @param int $quantity
     *
     * @return bool
     */
    public function releaseReservation($quantity)
    {
        $quantity = (int) $quantity;

        if ($quantity <= 0) {
            return false;
        }

        $this->reserved_quantity = max(0, $this->reserved_quantity - min($quantity, $this->reserved_quantity));
        $this->syncAvailableQuantity();

        $saved = $this->save();

        if ($saved) {
            $this->recordStockTransaction('released', $quantity);
        }

        return $saved;
    }

    /**
     * Deduct quantity (for picks/shipments).
     *
     * @param int $quantity
     *
     * @return bool
     */
    public function deduct($quantity, string $transactionType = 'fulfilled', array $meta = [])
    {
        $quantity = (int) $quantity;

        if ($quantity <= 0 || $this->available_quantity < $quantity) {
            return false;
        }

        $this->quantity -= $quantity;
        $this->syncAvailableQuantity();

        $saved = $this->save();

        if ($saved) {
            $this->recordStockTransaction($transactionType, $quantity * -1, $meta);
        }

        return $saved;
    }

    /**
     * Deduct stock that has already been reserved.
     *
     * @param int $quantity
     *
     * @return bool
     */
    public function commitReserved($quantity, array $meta = [])
    {
        $quantity = (int) $quantity;

        if ($quantity <= 0 || $this->reserved_quantity < $quantity || $this->quantity < $quantity) {
            return false;
        }

        $this->quantity -= $quantity;
        $this->reserved_quantity -= $quantity;
        $this->syncAvailableQuantity();

        $saved = $this->save();

        if ($saved) {
            $this->recordStockTransaction('fulfilled_reserved', $quantity * -1, $meta);
        }

        return $saved;
    }

    /**
     * Add quantity (for receiving/adjustments).
     *
     * @param int $quantity
     *
     * @return bool
     */
    public function add($quantity, string $transactionType = 'received', array $meta = [])
    {
        $quantity = (int) $quantity;

        if ($quantity <= 0) {
            return false;
        }

        $this->quantity += $quantity;
        $this->syncAvailableQuantity();

        $saved = $this->save();

        if ($saved) {
            $this->recordStockTransaction($transactionType, $quantity, $meta);
        }

        return $saved;
    }

    /**
     * Bulk delete one row at a time, so a row that still holds units refuses here too:
     * core's version deletes through the query builder, which fires no model events.
     */
    public function bulkRemove($ids = [])
    {
        return \Illuminate\Support\Facades\DB::transaction(fn () => static::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))
            ->get()
            ->each(fn ($row) => $row->delete())
            ->count());
    }

    public function recordStockTransaction(string $type, int $quantity, array $meta = []): ?StockTransaction
    {
        if ($quantity === 0) {
            return null;
        }

        return StockTransaction::create([
            'company_uuid'            => $this->company_uuid,
            'created_by_uuid'         => session('user') ?: $this->created_by_uuid,
            'product_uuid'            => $this->product_uuid,
            'variant_uuid'            => $this->variant_uuid,
            'batch_uuid'              => $this->batch_uuid,
            'inventory_uuid'          => $this->uuid,
            'bin_location_uuid'       => $this->bin_location_uuid,
            'lot_number'              => $this->lot_number ?: $this->batch?->batch_number,
            'pair_uuid'               => $meta['pair_uuid'] ?? null,
            'transaction_type'        => $type,
            'quantity'                => $quantity,
            // The on-hand figure this movement left behind, so a ledger row can
            // answer "why is this number what it is" without replaying every
            // prior transaction for the record.
            'balance_after'           => (int) $this->quantity,
            'transaction_date_at'     => now(),
            'transaction_created_at'  => now(),
            'source_uuid'             => $this->uuid,
            'source_type'             => static::class,
            'destination_uuid'        => $this->warehouse_uuid,
            'meta'                    => array_filter(array_merge([
                'inventory_uuid' => $this->uuid,
                'warehouse_uuid' => $this->warehouse_uuid,
            ], $meta), fn ($value) => $value !== null),
        ]);
    }

    /**
     * Keep available quantity derived from on-hand minus reserved quantity.
     */
    public function syncAvailableQuantity(): void
    {
        $this->reserved_quantity  = max(0, min((int) $this->reserved_quantity, (int) $this->quantity));
        $this->available_quantity = max(0, (int) $this->quantity - (int) $this->reserved_quantity);
    }

    /**
     * Undocumented function.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSummarizeByProduct($query)
    {
        return $query
            ->selectRaw('
                pallet_inventories.product_uuid,
                pallet_inventories.variant_uuid,
                pallet_inventories.batch_uuid,
                pallet_inventories.supplier_uuid,
                pallet_inventories.warehouse_uuid,
                MAX(pallet_inventories.created_at) as latest_created_at,
                MAX(pallet_inventories.updated_at) as latest_updated_at,
                MAX(pallet_inventories.public_id) as latest_public_id,
                MAX(pallet_inventories.uuid) as latest_uuid,
                MAX(pallet_inventories.comments) as latest_comments,
                (SELECT GROUP_CONCAT(DISTINCT pallet_batches.uuid) FROM pallet_batches WHERE pallet_batches.uuid = pallet_inventories.batch_uuid) as batch_uuids,
                (SELECT GROUP_CONCAT(DISTINCT pallet_batches.batch_number) FROM pallet_batches WHERE pallet_batches.uuid = pallet_inventories.batch_uuid) as batch_numbers,
                SUM(pallet_inventories.quantity) as total_quantity,
                SUM(pallet_inventories.available_quantity) as total_available_quantity,
                SUM(pallet_inventories.reserved_quantity) as total_reserved_quantity,
                SUM(pallet_inventories.in_transit) as total_in_transit,
                SUM(pallet_inventories.on_order) as total_on_order,
                SUM(pallet_inventories.quarantined) as total_quarantined,
                MIN(pallet_inventories.status) as summary_status,
                MAX(pallet_inventories.min_quantity) as minimum_quantity,
                MAX(pallet_inventories.expiry_date_at) as latest_expiry_date_at
            ')
            ->leftJoin('pallet_batches', 'pallet_inventories.batch_uuid', '=', 'pallet_batches.uuid')
            ->groupBy('pallet_inventories.product_uuid', 'pallet_inventories.variant_uuid', 'pallet_inventories.batch_uuid', 'pallet_inventories.supplier_uuid', 'pallet_inventories.warehouse_uuid');
    }

    /**
     * Scope to get low stock items.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeLowStock($query)
    {
        return $query->whereRaw('available_quantity <= min_quantity');
    }

    /**
     * Scope to get expired items.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeExpired($query)
    {
        return $query->whereNotNull('expiry_date_at')
            ->where('expiry_date_at', '<', now());
    }

    /**
     * Scope to get expiring soon items.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int                                   $days
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeExpiringSoon($query, $days = 30)
    {
        return $query->whereNotNull('expiry_date_at')
            ->where('expiry_date_at', '>', now())
            ->where('expiry_date_at', '<=', now()->addDays($days));
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->created_at = now();
            if (!$model->received_at) {
                $model->received_at = now();
            }
            if (!isset($model->reserved_quantity)) {
                $model->reserved_quantity = 0;
            }
            $model->syncAvailableQuantity();
        });

        static::created(function ($model) {
            if ((int) $model->quantity > 0) {
                $model->recordStockTransaction('received', (int) $model->quantity, ['source' => 'inventory_create']);
            }
        });

        // Deleting a row with units on it took them off hand with no movement to say so.
        static::deleting(function ($model) {
            if ((int) $model->quantity > 0) {
                throw new \RuntimeException("This stock row still holds {$model->quantity} units. Adjust or move them out before deleting it.");
            }
        });

        static::saving(function ($model) {
            // blocked for want of a lot or an expiry date: having one is what it waited for
            $needs = data_get($model->meta, 'needs');
            if (($needs === 'lot' && ($model->lot_number || $model->batch_uuid)) || ($needs === 'expiry' && $model->expiry_date_at)) {
                $model->meta   = array_diff_key((array) $model->meta, ['needs' => 1]);
                $model->status = $model->status === 'quarantined' ? 'active' : $model->status;
            }

            // Ensure available quantity is calculated correctly
            if ($model->isDirty(['quantity', 'reserved_quantity'])) {
                $model->syncAvailableQuantity();
            }
        });
    }

    /**
     * Configure Spatie activity log options.
     * Logs only the specified attributes when they change (dirty only).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'quantity',
                'unit_price',
                'status',
                'warehouse_uuid',
                'product_uuid',
                'variant_uuid',
                'batch_uuid',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
