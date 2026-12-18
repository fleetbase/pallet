<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\Transfers;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                                                             $id
 * @property string                                                           $uuid
 * @property ?string                                                          $public_id
 * @property ?string                                                          $company_uuid
 * @property ?string                                                          $from_warehouse_uuid
 * @property ?string                                                          $to_warehouse_uuid
 * @property ?string                                                          $transfer_number
 * @property ?string                                                          $status
 * @property ?string                                                          $type
 * @property ?string                                                          $requested_by_uuid
 * @property ?string                                                          $approved_by_uuid
 * @property ?\Illuminate\Support\Carbon                                      $shipped_at
 * @property ?\Illuminate\Support\Carbon                                      $received_at
 * @property ?string                                                          $notes
 * @property ?array                                                           $meta
 * @property ?\Illuminate\Support\Carbon                                      $created_at
 * @property ?\Illuminate\Support\Carbon                                      $updated_at
 * @property ?\Illuminate\Support\Carbon                                      $deleted_at
 * @property \Fleetbase\Models\User|null                                      $approvedBy
 * @property Warehouse|null                                                   $fromWarehouse
 * @property \Illuminate\Database\Eloquent\Collection<int, StockTransferItem> $items
 * @property \Fleetbase\Models\User|null                                      $requestedBy
 * @property Warehouse|null                                                   $toWarehouse
 * @property mixed                                                            $total_items
 * @property mixed                                                            $total_quantity
 */
class StockTransfer extends Model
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
    protected $table = 'pallet_stock_transfers';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'stock_transfer';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'transfer';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'company_uuid',
        'from_warehouse_uuid',
        'to_warehouse_uuid',
        'transfer_number',
        'status',
        'type',
        'requested_by_uuid',
        'approved_by_uuid',
        'shipped_at',
        'received_at',
        'needed_by_at',
        'reference',
        'carrier',
        'tracking_number',
        'eta_at',
        'submitted_at',
        'approved_at',
        'closed_at',
        'shipped_by_uuid',
        'received_by_uuid',
        'return_of_uuid',
        'notes',
        'meta',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta'         => Json::class,
        'shipped_at'   => 'datetime',
        'received_at'  => 'datetime',
        'needed_by_at' => 'datetime',
        'eta_at'       => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at'  => 'datetime',
        'closed_at'    => 'datetime',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = ['total_items', 'total_quantity'];

    /**
     * Relationships to eager load.
     *
     * @var array<int, string>
     */
    protected $with = ['fromWarehouse', 'toWarehouse', 'items.product', 'items.variant'];

    /**
     * Searchable columns.
     *
     * @var array
     */
    protected $searchableColumns = ['transfer_number', 'status', 'type', 'notes'];

    /**
     * Get the source warehouse.
     */
    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_uuid', 'uuid');
    }

    /**
     * Get the destination warehouse.
     */
    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_uuid', 'uuid');
    }

    /**
     * Get the user who requested the transfer.
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\User::class, 'requested_by_uuid', 'uuid');
    }

    /**
     * Get the user who approved the transfer.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\User::class, 'approved_by_uuid', 'uuid');
    }

    /**
     * Get the transfer items.
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class, 'stock_transfer_uuid', 'uuid');
    }

    /**
     * Get total items count.
     *
     * @return int
     */
    public function getTotalItemsAttribute()
    {
        return $this->items()->count();
    }

    /**
     * Get total quantity.
     *
     * @return int
     */
    public function getTotalQuantityAttribute()
    {
        return $this->items()->sum('quantity');
    }

    /**
     * Approve the transfer.
     *
     * @param string|null $userUuid
     *
     * @return bool
     */
    public function approve($userUuid = null)
    {
        if ($this->status !== 'pending') {
            throw new \RuntimeException('Only pending stock transfers can be approved.');
        }

        $this->status = 'approved';
        if ($userUuid) {
            $this->approved_by_uuid = $userUuid;
        }

        return $this->save();
    }

    /**
     * Ship the transfer.
     *
     * @return bool
     */
    public function ship()
    {
        if ($this->status !== 'approved') {
            throw new \RuntimeException('Only approved stock transfers can be shipped.');
        }
        // approved in the console, where approving sets the units aside
        if (Transfers::holds($this)->exists()) {
            Transfers::ship($this);

            return $this->refresh()->exists;
        }

        $result = DB::transaction(function () {
            foreach ($this->items as $item) {
                // The lot travels with the units: a line that names a lot ships from that
                // lot only; one that does not ships earliest expiry first, across as many
                // rows as it takes. The line records each row and lot it took, so receiving
                // lands the units on the same lots and cancelling returns them where they were.
                $rows = Inventory::where('company_uuid', $this->company_uuid)
                    ->where('product_uuid', $item->product_uuid)
                    ->where('variant_uuid', $item->variant_uuid)
                    ->where('warehouse_uuid', $this->from_warehouse_uuid)
                    ->whereIn('status', ['active', 'available'])
                    ->where('available_quantity', '>', 0)
                    ->when($item->lot_number, fn ($query, $lot) => $query->where(fn ($where) => $where->where('lot_number', $lot)->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', $lot))))
                    ->orderByRaw('expiry_date_at is null, expiry_date_at asc')
                    ->orderBy('received_at')
                    ->lockForUpdate()
                    ->get();

                if ((int) $rows->sum('available_quantity') < (int) $item->quantity) {
                    throw new \RuntimeException($item->lot_number ? "Lot {$item->lot_number} does not have {$item->quantity} free at the source warehouse." : 'Insufficient source inventory for stock transfer item.');
                }

                $left        = (int) $item->quantity;
                $allocations = [];
                foreach ($rows as $inventory) {
                    $take = min($left, (int) $inventory->available_quantity);
                    if ($take <= 0) {
                        break;
                    }
                    $allocations[] = [
                        'inventory_uuid' => $inventory->uuid,
                        'batch_uuid'     => $inventory->batch_uuid,
                        'lot'            => $inventory->batch?->batch_number ?? $inventory->lot_number,
                        'expiry_date_at' => $inventory->expiry_date_at?->toDateTimeString(),
                        'unit_cost'      => $inventory->unit_cost,
                        'quantity'       => $take,
                    ];
                    $left -= $take;
                }

                $lots       = collect($allocations)->pluck('lot')->unique();
                $item->meta = array_merge((array) $item->meta, ['allocations' => $allocations], array_filter(Arr::only($allocations[0], ['batch_uuid', 'lot', 'expiry_date_at'])));
                if (!$item->lot_number && $lots->count() === 1 && $lots->first()) {
                    $item->lot_number = $lots->first();
                }
                $item->save();

                foreach ($allocations as $allocation) {
                    $rows->firstWhere('uuid', $allocation['inventory_uuid'])->deduct($allocation['quantity'], 'transferred', $this->movementReference($item));
                }
            }

            $this->status     = 'in_transit';
            $this->shipped_at = now();

            return $this->save();
        });

        // Log operational audit event
        $this->logAuditEvent(
            AuditEventType::STOCK_TRANSFER,
            'Stock Transfer Shipped',
            'shipped',
            null,
            [
                'transfer_number'     => $this->transfer_number,
                'from_warehouse_uuid' => $this->from_warehouse_uuid,
                'to_warehouse_uuid'   => $this->to_warehouse_uuid,
                'total_items'         => $this->total_items,
                'total_quantity'      => $this->total_quantity,
            ]
        );

        return $result;
    }

    /**
     * Receive the transfer: what arrived per line (`$arrived`, keyed by item uuid; all
     * of it when not given). A line that receives less than shipped records the rest
     * as missing; a receipt of nothing at all is refused unless it is recorded as lost,
     * so a transfer can no longer complete with every unit gone and no one deciding it.
     *
     * @param array<string, int>|null $arrived
     */
    public function receive(?array $arrived = null, bool $lost = false, ?string $note = null)
    {
        if ($this->status !== 'in_transit') {
            throw new \RuntimeException('Only in-transit stock transfers can be received.');
        }

        if ($arrived !== null && array_sum(array_map('intval', $arrived)) === 0 && !$lost) {
            $shipped = (int) $this->items->sum(fn ($item) => $item->shipped() - (int) $item->quantity_received);
            throw new \RuntimeException("Nothing was entered as arrived. Receive what arrived, or record the {$shipped} as lost.");
        }

        $result = DB::transaction(function () use ($arrived, $lost, $note) {
            $missing = 0;
            foreach ($this->items as $item) {
                $outstanding = $item->shipped() - (int) $item->quantity_received;
                if ($outstanding <= 0) {
                    continue;
                }
                $receivingNow = $arrived === null ? $outstanding : max(0, min($outstanding, (int) ($arrived[$item->uuid] ?? 0)));
                if ($receivingNow < $outstanding) {
                    $missing += $outstanding - $receivingNow;
                    $item->meta = array_merge((array) $item->meta, ['missing' => $outstanding - $receivingNow, 'lost' => $lost]);
                    $item->save();
                }
                if ($receivingNow <= 0) {
                    continue;
                }

                // `?? $item->quantity` never fired: both controllers that create a
                // transfer item write quantity_received as 0, not null, and 0 ?? x is
                // 0. So a completed transfer deducted the full quantity at the source
                // and added nothing at the destination — the stock simply vanished.
                $receiving = $receivingNow;

                foreach ($this->spread($item, (int) $item->quantity_received, $receiving) as $allocation) {
                    $inventory = Inventory::firstOrCreate(
                        [
                            'product_uuid'      => $item->product_uuid,
                            'variant_uuid'      => $item->variant_uuid,
                            'warehouse_uuid'    => $this->to_warehouse_uuid,
                            'company_uuid'      => $this->company_uuid,
                            'batch_uuid'        => $allocation['batch_uuid'] ?? null,
                            'lot_number'        => $allocation['lot'] ?? null,
                            'bin_location_uuid' => null,
                        ],
                        [
                            'quantity'           => 0,
                            'available_quantity' => 0,
                            'reserved_quantity'  => 0,
                            'expiry_date_at'     => $allocation['expiry_date_at'] ?? null,
                            'unit_cost'          => $allocation['unit_cost'] ?? null,
                            'status'             => 'active',
                        ]
                    );
                    $inventory->add($allocation['quantity'], 'transferred', $this->movementReference($item));
                }

                $item->recordReceived((int) $item->quantity_received + $receiving);
            }

            $this->status      = 'completed';
            $this->received_at = now();
            if ($missing > 0) {
                $this->meta = array_merge((array) $this->meta, ['missing' => $missing, 'lost' => $lost, 'receipt_note' => $note]);
            }

            return $this->save();
        });

        // Log operational audit event
        $this->logAuditEvent(
            AuditEventType::STOCK_TRANSFER,
            'Stock Transfer Completed',
            'completed',
            null,
            [
                'transfer_number'     => $this->transfer_number,
                'from_warehouse_uuid' => $this->from_warehouse_uuid,
                'to_warehouse_uuid'   => $this->to_warehouse_uuid,
                'total_items'         => $this->total_items,
                'total_quantity'      => $this->total_quantity,
            ]
        );

        return $result;
    }

    /**
     * Cancel the transfer.
     *
     * @return bool
     */
    public function cancel()
    {
        if (in_array($this->status, ['completed', 'discrepancy', 'cancelled'])) {
            throw new \RuntimeException('Completed or cancelled stock transfers cannot be cancelled.');
        }

        // stock deducted by ship() must return to the source warehouse
        $restoreStock = $this->status === 'in_transit';

        $result = DB::transaction(function () use ($restoreStock) {
            Transfers::holds($this)->get()->each(fn ($hold) => Holds::release($hold, null, "{$this->transfer_number} cancelled"));
            if ($restoreStock) {
                foreach ($this->items as $item) {
                    foreach ($this->spread($item, 0, $item->shipped()) as $allocation) {
                        $scope = Inventory::where('company_uuid', $this->company_uuid)
                            ->where('product_uuid', $item->product_uuid)
                            ->where('variant_uuid', $item->variant_uuid)
                            ->where('warehouse_uuid', $this->from_warehouse_uuid);

                        $inventory = isset($allocation['inventory_uuid'])
                            ? (clone $scope)->where('uuid', $allocation['inventory_uuid'])->lockForUpdate()->first()
                            : null;
                        $inventory ??= $scope
                            ->whereIn('status', ['active', 'available'])
                            ->where('batch_uuid', $allocation['batch_uuid'] ?? null)
                            ->lockForUpdate()
                            ->first();
                        $inventory ??= Inventory::create([
                            'company_uuid'       => $this->company_uuid,
                            'product_uuid'       => $item->product_uuid,
                            'variant_uuid'       => $item->variant_uuid,
                            'warehouse_uuid'     => $this->from_warehouse_uuid,
                            'batch_uuid'         => $allocation['batch_uuid'] ?? null,
                            'lot_number'         => $allocation['lot'] ?? null,
                            'expiry_date_at'     => $allocation['expiry_date_at'] ?? null,
                            'unit_cost'          => $allocation['unit_cost'] ?? null,
                            'quantity'           => 0,
                            'reserved_quantity'  => 0,
                            'available_quantity' => 0,
                            'status'             => 'active',
                        ]);

                        $inventory->add($allocation['quantity'], 'transfer_cancelled', $this->movementReference($item));
                    }
                }
            }

            $this->status = 'cancelled';

            return $this->save();
        });

        // Log operational audit event
        $this->logAuditEvent(
            AuditEventType::STOCK_TRANSFER,
            'Stock Transfer Cancelled',
            'cancelled',
            null,
            [
                'transfer_number'     => $this->transfer_number,
                'from_warehouse_uuid' => $this->from_warehouse_uuid,
                'to_warehouse_uuid'   => $this->to_warehouse_uuid,
                'stock_restored'      => $restoreStock,
            ]
        );

        return $result;
    }

    /**
     * The lots a run of a line's units belong to, in the order they shipped: skip the
     * first `$from`, then cover `$quantity`. A line shipped before allocations were kept
     * answers with the one lot it names.
     *
     * @return array<int, array<string, mixed>>
     */
    public function spread(StockTransferItem $item, int $from, int $quantity): array
    {
        $allocations = data_get($item->meta, 'allocations') ?: [[
            'batch_uuid'     => data_get($item->meta, 'batch_uuid'),
            'lot'            => data_get($item->meta, 'lot') ?? $item->lot_number,
            'expiry_date_at' => data_get($item->meta, 'expiry_date_at'),
            'quantity'       => (int) $item->quantity,
        ]];

        $parts = [];
        foreach ($allocations as $allocation) {
            $size = (int) $allocation['quantity'];
            $skip = min($from, $size);
            $from -= $skip;
            $take = min($quantity, $size - $skip);
            if ($take > 0) {
                $parts[] = array_merge($allocation, ['quantity' => $take]);
                $quantity -= $take;
            }
        }

        return $parts;
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (!$model->transfer_number) {
                $model->transfer_number = \Fleetbase\Pallet\Support\Numbers::next('transfer', $model, 'transfer_number');
            }
            if (!$model->status) {
                $model->status = 'pending';
            }
            if (!$model->type) {
                $model->type = 'standard'; // standard, emergency, replenishment
            }
        });
    }

    /**
     * What a transfer's movements carry, so the ledger and a lot's trace can name the
     * transfer and pair its out with its in.
     */
    public function movementReference($item): array
    {
        return [
            'reference_number' => $this->transfer_number,
            'transfer_uuid'    => $this->uuid,
            'transfer_item'    => $item->uuid ?? null,
        ];
    }
}
