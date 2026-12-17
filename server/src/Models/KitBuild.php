<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kits put together from their components, or taken apart into them. */
class KitBuild extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;

    protected $table = 'pallet_kit_builds';

    protected $publicIdType = 'kit_build';

    protected $fillable = ['company_uuid', 'created_by_uuid', 'number', 'kind', 'status', 'kit_product_uuid', 'warehouse_uuid', 'bin_location_uuid', 'inventory_uuid', 'quantity', 'labour_cost', 'unit_cost', 'currency', 'reason', 'note', 'lines', 'meta', 'built_by_uuid', 'picked_at', 'built_at'];

    protected $casts = ['lines' => Json::class, 'meta' => Json::class, 'quantity' => 'integer', 'labour_cost' => 'float', 'unit_cost' => 'float', 'picked_at' => 'datetime', 'built_at' => 'datetime'];

    public function kit(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'kit_product_uuid', 'uuid')->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function binLocation(): BelongsTo
    {
        return $this->belongsTo(BinLocation::class, 'bin_location_uuid', 'uuid');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_uuid', 'uuid');
    }

    public function builtBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'built_by_uuid', 'uuid');
    }

    protected static function booted(): void
    {
        static::creating(function (KitBuild $build) {
            $last = (int) substr((string) static::withoutGlobalScopes()->where('company_uuid', $build->company_uuid)->orderByRaw('length(number) desc')->orderByDesc('number')->value('number'), 3);
            $build->number ??= 'KB-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
        });
    }
}
