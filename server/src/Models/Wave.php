<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                                                    $id
 * @property string                                                  $uuid
 * @property ?string                                                 $public_id
 * @property ?string                                                 $company_uuid
 * @property ?string                                                 $warehouse_uuid
 * @property ?string                                                 $wave_number
 * @property ?string                                                 $type
 * @property ?string                                                 $status
 * @property ?int                                                    $priority
 * @property ?\Illuminate\Support\Carbon                             $scheduled_at
 * @property ?\Illuminate\Support\Carbon                             $started_at
 * @property ?\Illuminate\Support\Carbon                             $completed_at
 * @property ?string                                                 $notes
 * @property ?array                                                  $meta
 * @property ?\Illuminate\Support\Carbon                             $created_at
 * @property ?\Illuminate\Support\Carbon                             $updated_at
 * @property ?\Illuminate\Support\Carbon                             $deleted_at
 * @property \Illuminate\Database\Eloquent\Collection<int, PickList> $pickLists
 * @property Warehouse|null                                          $warehouse
 * @property mixed                                                   $total_pick_lists
 * @property mixed                                                   $completed_pick_lists
 */
class Wave extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use TracksApiCredential;
    use HasMetaAttributes;
    use HasOperationalAuditTrail;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'pallet_waves';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'wave';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'wave';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'company_uuid',
        'warehouse_uuid',
        'wave_number',
        'type',
        'status',
        'priority',
        'scheduled_at',
        'started_at',
        'completed_at',
        'notes',
        'meta',
        'name', 'grouping', 'cut_off_at', 'rules', 'options', 'released_at', 'released_by_uuid', 'created_by_uuid',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta'         => Json::class,
        'priority'     => 'integer',
        'scheduled_at' => 'datetime',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
        'cut_off_at'   => 'datetime',
        'released_at'  => 'datetime',
        'rules'        => Json::class,
        'options'      => Json::class,
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = ['total_pick_lists', 'completed_pick_lists'];

    /**
     * Relationships to eager load.
     *
     * @var array<int, string>
     */
    protected $with = ['warehouse'];

    /**
     * Searchable columns.
     *
     * @var array
     */
    protected $searchableColumns = ['wave_number', 'status', 'type', 'notes'];

    /**
     * Get the warehouse.
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    /**
     * Get the pick lists in this wave.
     */
    public function pickLists(): HasMany
    {
        return $this->hasMany(PickList::class, 'wave_uuid', 'uuid');
    }

    /**
     * Get total pick lists count.
     *
     * @return int
     */
    public function getTotalPickListsAttribute()
    {
        return $this->pickLists()->count();
    }

    /**
     * Get completed pick lists count.
     *
     * @return int
     */
    public function getCompletedPickListsAttribute()
    {
        return $this->pickLists()->where('status', 'completed')->count();
    }

    /**
     * Start the wave.
     *
     * @return bool
     */
    public function start()
    {
        if (!in_array($this->status, ['pending', 'released'], true)) {
            throw new \RuntimeException('Only pending or released waves can be started.');
        }

        $this->status     = 'in_progress';
        $this->started_at = now();

        return $this->save();
    }

    /**
     * Complete the wave.
     *
     * @return bool
     */
    public function complete()
    {
        if ($this->status !== 'in_progress') {
            throw new \RuntimeException('Only in-progress waves can be completed.');
        }

        $this->status       = 'completed';
        $this->completed_at = now();

        return $this->save();
    }

    /**
     * Release the wave: allocate stock for every pending pick list attached
     * to it, generating pick items and hard reservations from the linked
     * sales orders' outstanding lines (FEFO).
     *
     * @return bool
     */
    public function release()
    {
        if ($this->status !== 'pending') {
            throw new \RuntimeException('Only pending waves can be released.');
        }

        $allocated = 0;

        $result = DB::transaction(function () use (&$allocated) {
            $pickLists = $this->pickLists()
                ->where('status', 'pending')
                ->whereNotNull('sales_order_uuid')
                ->doesntHave('items')
                ->lockForUpdate()
                ->get();

            foreach ($pickLists as $pickList) {
                $allocated += $this->allocatePickListItems($pickList);
            }

            $this->status = 'released';

            return $this->save();
        });

        // Log operational audit event
        $this->logAuditEvent(
            AuditEventType::WAVE_RELEASED,
            'Wave Released',
            'released',
            null,
            [
                'wave_number'     => $this->wave_number,
                'warehouse_uuid'  => $this->warehouse_uuid,
                'pick_lists'      => $this->total_pick_lists,
                'items_allocated' => $allocated,
            ]
        );

        return $result;
    }

    /**
     * Explode a pick list's sales-order lines into pick items backed by
     * hard inventory reservations. Allocates what is available; shorted
     * lines stay open on the sales order.
     *
     * @return int number of pick items created
     */
    protected function allocatePickListItems(PickList $pickList): int
    {
        $created    = 1;
        $orderItems = SalesOrderItem::where('sales_order_uuid', $pickList->sales_order_uuid)
            ->orderBy('created_at')
            ->lockForUpdate()
            ->get();

        foreach ($orderItems as $orderItem) {
            $outstanding = max(0, (int) $orderItem->quantity - (int) ($orderItem->quantity_fulfilled ?? 0));

            if ($outstanding <= 0) {
                continue;
            }

            $inventory = Inventory::where('company_uuid', $this->company_uuid)
                ->where('product_uuid', $orderItem->product_uuid)
                ->where('variant_uuid', $orderItem->variant_uuid)
                ->where('warehouse_uuid', $pickList->warehouse_uuid)
                ->whereIn('status', ['active', 'available'])
                ->where('available_quantity', '>', 0)
                ->tap(fn ($query) => \Fleetbase\Pallet\Support\Locations::allowing($query, 'picking'))
                ->tap(fn ($query) => \Fleetbase\Pallet\Support\Lots::order($query, $orderItem->product_uuid, $pickList->warehouse_uuid))
                ->lockForUpdate()
                ->first();

            if (!$inventory) {
                continue;
            }

            $allocate = min($outstanding, (int) $inventory->available_quantity);

            if ($allocate <= 0 || !$inventory->reserve($allocate)) {
                continue;
            }

            InventoryReservation::create([
                'company_uuid'     => $this->company_uuid,
                'product_uuid'     => $orderItem->product_uuid,
                'variant_uuid'     => $orderItem->variant_uuid,
                'inventory_uuid'   => $inventory->uuid,
                'warehouse_uuid'   => $inventory->warehouse_uuid,
                'sales_order_uuid' => $pickList->sales_order_uuid,
                'pick_list_uuid'   => $pickList->uuid,
                'quantity'         => $allocate,
                'status'           => 'active',
                'type'             => 'hard',
                'meta'             => ['source' => 'wave_release', 'wave_uuid' => $this->uuid],
            ]);

            PickListItem::create([
                'company_uuid'       => $this->company_uuid,
                'pick_list_uuid'     => $pickList->uuid,
                'product_uuid'       => $orderItem->product_uuid,
                'variant_uuid'       => $orderItem->variant_uuid,
                'inventory_uuid'     => $inventory->uuid,
                'bin_location_uuid'  => $inventory->bin_location_uuid,
                'quantity_requested' => $allocate,
                'quantity_picked'    => 0,
                'sequence_number'    => $created,
                'status'             => 'pending',
                'lot_number'         => $inventory->lot_number,
                'serial_number'      => $inventory->serial_number,
            ]);

            // point the order line at the reserved row so sales-order
            // fulfillment commits the reservation instead of double-deducting
            if (!$orderItem->inventory_uuid) {
                $orderItem->inventory_uuid = $inventory->uuid;
                $orderItem->save();
            }

            $created++;
        }

        return $created - 1;
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (!$model->wave_number) {
                $model->wave_number = 'WAVE-' . strtoupper(uniqid());
            }
            if (!$model->status) {
                $model->status = 'pending';
            }
            if (!$model->type) {
                $model->type = 'standard'; // standard, express, bulk
            }
            if (!$model->priority) {
                $model->priority = 5;
            }
        });
    }
}
