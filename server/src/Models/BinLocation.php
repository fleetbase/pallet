<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Exceptions\DeletionRefusedException;
use Fleetbase\Pallet\Traits\HasOperationalAuditTrail;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Generated from the table schema, the model's casts and its relation methods.
 * PHPStan cannot see Eloquent's magic properties without these; every one of them
 * was a reported error before.
 *
 * @property ?int                                                     $id
 * @property string                                                   $uuid
 * @property ?string                                                  $public_id
 * @property ?string                                                  $company_uuid
 * @property ?string                                                  $warehouse_uuid
 * @property ?string                                                  $zone_uuid
 * @property ?string                                                  $aisle_uuid
 * @property ?string                                                  $rack_uuid
 * @property ?string                                                  $section_uuid
 * @property ?string                                                  $bin_number
 * @property ?string                                                  $barcode
 * @property ?string                                                  $type
 * @property ?string                                                  $status
 * @property ?string                                                  $capacity
 * @property ?string                                                  $current_volume
 * @property ?array                                                   $dimensions
 * @property ?bool                                                    $is_pickable
 * @property ?bool                                                    $is_replenishable
 * @property ?int                                                     $priority
 * @property ?string                                                  $bin_code
 * @property ?string                                                  $max_weight
 * @property ?int                                                     $topup_min
 * @property ?int                                                     $topup_max
 * @property ?bool                                                    $allow_mixed
 * @property ?\Illuminate\Support\Carbon                              $blocked_at
 * @property ?\Illuminate\Support\Carbon                              $blocked_until
 * @property ?string                                                  $blocked_by_uuid
 * @property ?string                                                  $blocked_reason
 * @property ?string                                                  $blocked_note
 * @property ?bool                                                    $stops_putaway
 * @property ?bool                                                    $stops_picking
 * @property ?bool                                                    $stops_counting
 * @property ?\Illuminate\Support\Carbon                              $retired_at
 * @property ?string                                                  $retired_by_uuid
 * @property ?string                                                  $retired_reason
 * @property ?bool                                                    $keeps_code
 * @property ?\Illuminate\Support\Carbon                              $last_printed_at
 * @property ?array                                                   $meta
 * @property ?\Illuminate\Support\Carbon                              $created_at
 * @property ?\Illuminate\Support\Carbon                              $updated_at
 * @property ?\Illuminate\Support\Carbon                              $deleted_at
 * @property WarehouseAisle|null                                      $aisle
 * @property \Illuminate\Database\Eloquent\Collection<int, Inventory> $inventoryItems
 * @property WarehouseRack|null                                       $rack
 * @property WarehouseSection|null                                    $section
 * @property Warehouse|null                                           $warehouse
 * @property WarehouseZone|null                                       $zone
 * @property mixed                                                    $utilization_percentage
 * @property mixed                                                    $available_capacity
 * @property ?string                                                  $aisle_code
 * @property ?string                                                  $rack_code
 * @property ?string                                                  $level_code
 * @property mixed                                                    $stock_quantity
 * @property mixed                                                    $stock_rows
 */
class BinLocation extends Model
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
    protected $table = 'pallet_bin_locations';

    /**
     * Overwrite both entity resource name with `payloadKey`.
     *
     * @var string
     */
    protected $payloadKey = 'bin_location';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'bin';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'company_uuid',
        'warehouse_uuid',
        'zone_uuid',
        'aisle_uuid',
        'rack_uuid',
        'section_uuid',
        'bin_number',
        // _code because aisle and rack are already the legacy relations
        'aisle_code',
        'rack_code',
        'level_code',
        'barcode',
        'type',
        'status',
        'capacity',
        'current_volume',
        'dimensions',
        'is_pickable',
        'is_replenishable',
        'priority',
        'bin_code',
        'max_weight',
        'topup_min',
        'topup_max',
        'allow_mixed',
        'meta',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'meta'              => Json::class,
        'dimensions'        => Json::class,
        'capacity'          => 'decimal:2',
        'current_volume'    => 'decimal:2',
        'priority'          => 'integer',
        'is_pickable'       => 'boolean',
        'is_replenishable'  => 'boolean',
        'max_weight'        => 'decimal:2',
        'topup_min'         => 'integer',
        'topup_max'         => 'integer',
        'allow_mixed'       => 'boolean',
        'blocked_at'        => 'datetime',
        'blocked_until'     => 'datetime',
        'stops_putaway'     => 'boolean',
        'stops_picking'     => 'boolean',
        'stops_counting'    => 'boolean',
        'retired_at'        => 'datetime',
        'keeps_code'        => 'boolean',
        'last_printed_at'   => 'datetime',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array<int, string>
     */
    protected $appends = ['utilization_percentage', 'available_capacity'];

    /**
     * Relationships to eager load.
     *
     * @var array
     */
    /**
     * Relationships to eager load.
     *
     * `warehouse` is deliberately excluded — it eager-loads its zones, which
     * would pull the whole warehouse graph in for every bin.
     *
     * @var array<int, string>
     */
    protected $with = ['zone'];

    /**
     * Searchable columns.
     *
     * @var array
     */
    protected $searchableColumns = ['bin_number', 'barcode', 'type', 'status'];

    /** Stock cannot be left pointing at a location that is not there. */
    protected static function booted(): void
    {
        static::deleting(function (self $location) {
            if ($location->inventoryItems()->where('quantity', '>', 0)->exists()) {
                throw new DeletionRefusedException("{$location->bin_number} still holds stock. Move it out first, then retire the location.");
            }
        });
    }

    /**
     * A location's aisle, rack and level: the stored attributes, or read from a name
     * shaped like A-01-02 when none are stored. `read` says which, so a screen can
     * flag a position that only comes from the name.
     *
     * @return array{aisle: ?string, rack: ?string, level: ?string, read: bool}
     */
    public static function positionFor(self $location): array
    {
        if ($location->aisle_code || $location->rack_code || $location->level_code) {
            return ['aisle' => $location->aisle_code, 'rack' => $location->rack_code, 'level' => $location->level_code, 'read' => false];
        }
        if (preg_match('/^([A-Za-z]+)-(\d+)-(\d+)$/', trim((string) $location->bin_number), $parts)) {
            return ['aisle' => strtoupper($parts[1]), 'rack' => $parts[2], 'level' => $parts[3], 'read' => true];
        }

        return ['aisle' => null, 'rack' => null, 'level' => null, 'read' => false];
    }

    /**
     * "A-C" → A, B, C; "01-04" → 01, 02, 03, 04 (keeping the padding); "A,C" → A, C.
     * A single value is itself. Used by the location generator.
     *
     * @return array<int, string>
     */
    public static function expandRange(string $range): array
    {
        $values = [];
        foreach (array_filter(array_map('trim', explode(',', $range)), 'strlen') as $part) {
            if (!preg_match('/^(\w+)\s*-\s*(\w+)$/', $part, $ends)) {
                $values[] = strtoupper($part);
                continue;
            }
            [$from, $to] = [$ends[1], $ends[2]];
            if (ctype_digit($from) && ctype_digit($to)) {
                $pad = strlen($from);
                foreach (range((int) $from, (int) $to) as $number) {
                    $values[] = str_pad((string) $number, $pad, '0', STR_PAD_LEFT);
                }
            } elseif (ctype_alpha($from) && ctype_alpha($to) && strlen($from) === 1 && strlen($to) === 1) {
                foreach (range(strtoupper($from), strtoupper($to)) as $letter) {
                    $values[] = $letter;
                }
            } else {
                $values[] = strtoupper($part);
            }
            if (count($values) > 500) {
                break;
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Get the warehouse.
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    /**
     * Get the zone.
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(WarehouseZone::class, 'zone_uuid', 'uuid');
    }

    /**
     * Get the aisle.
     */
    public function aisle(): BelongsTo
    {
        return $this->belongsTo(WarehouseAisle::class, 'aisle_uuid', 'uuid');
    }

    /**
     * Get the rack.
     */
    public function rack(): BelongsTo
    {
        return $this->belongsTo(WarehouseRack::class, 'rack_uuid', 'uuid');
    }

    /**
     * Get the section.
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(WarehouseSection::class, 'section_uuid', 'uuid');
    }

    /**
     * Get inventory items in this bin.
     */
    public function inventoryItems(): HasMany
    {
        return $this->hasMany(Inventory::class, 'bin_location_uuid', 'uuid');
    }

    /**
     * Get utilization percentage.
     *
     * @return float
     */
    public function getUtilizationPercentageAttribute()
    {
        if (!$this->capacity || $this->capacity == 0) {
            return 0;
        }

        return round(($this->current_volume / $this->capacity) * 100, 2);
    }

    /**
     * Get available capacity.
     *
     * @return float
     */
    public function getAvailableCapacityAttribute()
    {
        return max(0, $this->capacity - $this->current_volume);
    }

    /**
     * Check if bin has available capacity.
     *
     * @param float $requiredVolume
     *
     * @return bool
     */
    public function hasCapacity($requiredVolume = 0)
    {
        return $this->available_capacity >= $requiredVolume;
    }

    /**
     * Add volume to bin.
     *
     * @param float $volume
     *
     * @return bool
     */
    public function addVolume($volume)
    {
        $this->current_volume += $volume;

        return $this->save();
    }

    /**
     * Remove volume from bin.
     *
     * @param float $volume
     *
     * @return bool
     */
    public function removeVolume($volume)
    {
        $this->current_volume = max(0, $this->current_volume - $volume);

        return $this->save();
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (!$model->status) {
                $model->status = 'active';
            }
            if (!$model->type) {
                $model->type = 'standard'; // standard, bulk, pallet, shelf
            }
            if (!$model->current_volume) {
                $model->current_volume = 0;
            }
            if (!isset($model->is_pickable)) {
                $model->is_pickable = true;
            }
            if (!isset($model->is_replenishable)) {
                $model->is_replenishable = true;
            }
        });
    }
}
