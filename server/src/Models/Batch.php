<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Company;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                                  $id
 * @property string                                $uuid
 * @property ?string                               $public_id
 * @property ?string                               $company_uuid
 * @property ?string                               $created_by_uuid
 * @property ?string                               $batch_number
 * @property ?string                               $product_uuid
 * @property ?string                               $variant_uuid
 * @property ?int                                  $quantity
 * @property ?array                                $meta
 * @property ?\Illuminate\Support\Carbon           $manufacture_date_at
 * @property ?\Illuminate\Support\Carbon           $expiry_date_at
 * @property ?\Illuminate\Support\Carbon           $created_at
 * @property ?\Illuminate\Support\Carbon           $updated_at
 * @property ?\Illuminate\Support\Carbon           $deleted_at
 * @property \Fleetbase\Pallet\Models\Company|null $company
 * @property \Fleetbase\Pallet\Models\User|null    $createdBy
 * @property Product|null                          $product
 * @property ProductVariant|null                   $variant
 * @property mixed                                 $incrementing_id
 * @property mixed                                 $on_hand
 * @property mixed                                 $warehouses_count
 * @property mixed                                 $quarantined_rows
 */
class Batch extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use LogsActivity;
    use HasOperationalAuditTrail;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'pallet_batches';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'batch';

    /**
     * The type of `public_id` to generate.
     *
     * @var string
     */
    protected $publicIdType = 'batch';

    /**
     * These attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['batch_number', 'product.name'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'uuid',
        'company_uuid',
        'created_by_uuid',
        'batch_number',
        'product_uuid',
        'variant_uuid',
        'manufacture_date_at',
        'expiry_date_at',
        'quantity',
        'status',
        'status_reason',
        'supplier_lot',
        'meta',
        'created_at',
        'updated_at',
    ];

    public $timestamps = true;

    protected $dates = ['manufacture_date_at', 'expiry_date_at'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta' => Json::class,
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = ['incrementing_id'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array<int, string>
     */
    protected $hidden = [];

    /**
     * @var array<int, string>
     */
    protected $with = [];

    public function getIncrementingIdAttribute(): ?int
    {
        return static::select('id')->where('uuid', $this->uuid)->value('id');
    }

    /**
     * Relationship with the company associated with the batch.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_uuid', 'uuid');
    }

    /**
     * Relationship with the user who created the batch.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_uuid', 'uuid');
    }

    /**
     * Relationship with the product associated with the batch.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->created_at          = now();
            $model->manufacture_date_at = $model->manufacture_date_at ?? now();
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
                'batch_number',
                'quantity',
                'status',
                'expiry_date_at',
                'product_uuid',
                'variant_uuid',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
