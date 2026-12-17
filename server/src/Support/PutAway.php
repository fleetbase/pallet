<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Where received stock should go: a warehouse's put-away rules, tried in order. The first
 * one that applies and has a location with room decides; the others say why they did not.
 */
class PutAway
{
    public const WHEN    = ['quality_check', 'same_product', 'quantity', 'expires_within', 'perishable', 'category', 'any'];
    public const TARGETS = ['same', 'type', 'zone', 'location'];
    public const CHOOSE  = ['priority', 'empty', 'most_room', 'least_room', 'front'];

    /** @return array{rule: ?array, location: ?array, skipped: array, over: int} */
    public static function suggest(Warehouse $warehouse, Product $product, int $quantity, ?Carbon $expires = null, ?array $rules = null): array
    {
        $rules   = $rules === null ? Warehouses::putAwayRules($warehouse->uuid) : collect($rules)->map(fn ($rule) => new WarehouseRule($rule));
        $skipped = [];

        foreach ($rules->values() as $index => $rule) {
            $number = $index + 1;
            if (!$rule->is_on) {
                $skipped[] = ['rule' => $number, 'why' => 'off'];
                continue;
            }
            if ($why = self::doesNotApply($rule, $warehouse, $product, $quantity, $expires)) {
                $skipped[] = ['rule' => $number, 'why' => $why];
                continue;
            }
            $location = self::pick($rule, $warehouse, $product, $quantity);
            if (!$location) {
                $skipped[] = ['rule' => $number, 'why' => 'no_room'];
                continue;
            }

            return ['rule' => ['number' => $number, 'target_type' => $rule->target_type, 'choose_by' => $rule->choose_by], 'location' => self::describe($location), 'skipped' => $skipped];
        }

        // no rule decided: the same suggestion a location's own screens make
        $free = Locations::suggest($warehouse->uuid, $quantity, null, [], 1)->first();

        return ['rule' => null, 'location' => $free ? self::describe(BinLocation::where('uuid', $free['uuid'])->first()) : null, 'skipped' => $skipped];
    }

    private static function doesNotApply(WarehouseRule $rule, Warehouse $warehouse, Product $product, int $quantity, ?Carbon $expires): ?string
    {
        $holds = fn () => self::holding($warehouse, $product)->exists();

        return match ($rule->when_type) {
            'quality_check'  => $product->requires_quality_check ? null : 'no_quality_check',
            'perishable'     => $product->is_perishable ? null : 'not_perishable',
            'quantity'       => $quantity >= (int) $rule->when_value ? null : 'too_few',
            'expires_within' => $expires && $expires->lte(now()->addDays((int) $rule->when_value)) ? null : 'not_expiring',
            'category'       => $rule->when_value && in_array($rule->when_value, array_filter([$product->category_uuid, $product->category?->parent_uuid])) ? null : 'other_category',
            'same_product'   => $holds() ? null : 'not_held',
            default          => null,
        };
    }

    /** Locations that already hold the product where it can be picked. */
    private static function holding(Warehouse $warehouse, Product $product)
    {
        return BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNotIn('uuid', Locations::closed('putaway'))->whereNotIn('type', Locations::PASSING)
            ->whereIn('uuid', Inventory::where('warehouse_uuid', $warehouse->uuid)->where('product_uuid', $product->uuid)->where('quantity', '>', 0)->whereNotNull('bin_location_uuid')->select('bin_location_uuid'));
    }

    private static function pick(WarehouseRule $rule, Warehouse $warehouse, Product $product, int $quantity): ?BinLocation
    {
        $query = $rule->target_type === 'same' ? self::holding($warehouse, $product) : BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNotIn('uuid', Locations::closed('putaway'));
        match ($rule->target_type) {
            'zone'     => $query->where('zone_uuid', $rule->target_value),
            'location' => $query->where('uuid', $rule->target_value),
            'type'     => $query->where('type', $rule->target_value),
            default    => null,
        };

        $load = Locations::LOAD;
        $query->select('pallet_bin_locations.*')->selectRaw("{$load} as load_now");
        if (Locations::whenFull($warehouse) !== 'allow') {
            $query->where(fn ($where) => $where->where('capacity', '<=', 0)->orWhereRaw("(case when topup_max < capacity then topup_max else capacity end) - {$load} >= ?", [$quantity]));
        }
        match ($rule->choose_by) {
            'empty'      => $query->orderByRaw("{$load} = 0 desc")->orderBy('priority'),
            'most_room'  => $query->orderByRaw("capacity - {$load} desc"),
            'least_room' => $query->orderByRaw("capacity - {$load} asc"),
            'front'      => $query->orderBy('level_code')->orderBy('priority'),
            default      => $query->orderBy('priority'),
        };

        return $query->orderBy('bin_number')->limit(200)->get()->first(fn ($location) => self::mixRefusal($warehouse, $location, $product) === null);
    }

    private static function describe(BinLocation $location): array
    {
        $load = Locations::load($location->uuid);

        return ['uuid' => $location->uuid, 'public_id' => $location->public_id, 'name' => $location->bin_number, 'type' => $location->type, 'capacity' => (float) $location->capacity, 'free' => Locations::free($location, $load), 'priority' => (int) $location->priority];
    }

    /** Whether the location holds one product at a time: its own setting, else the warehouse's rule. */
    public static function keepsOneProduct(Warehouse $warehouse, BinLocation $location): bool
    {
        $mode = Warehouses::settings($warehouse, 'rules')['capacity']['mixed_products'];

        return $location->allow_mixed === null ? ($mode === 'never' || ($mode === 'not_pick' && $location->type === 'pick')) : !$location->allow_mixed;
    }

    /** Why this product may not share the location, or null. */
    public static function mixRefusal(Warehouse $warehouse, BinLocation $location, Product $product, ?string $batch = null, ?string $lot = null): ?string
    {
        $capacity = Warehouses::settings($warehouse, 'rules')['capacity'];
        $alone    = self::keepsOneProduct($warehouse, $location);
        $held     = DB::table('pallet_inventories')->where('bin_location_uuid', $location->uuid)->where('quantity', '>', 0)->whereNull('deleted_at');
        if ($alone && (clone $held)->where('product_uuid', '!=', $product->uuid)->exists()) {
            return "{$location->bin_number} holds another product, and this warehouse keeps one product per location there.";
        }
        if (!$capacity['mixed_lots'] && ($batch || $lot)) {
            $other = (clone $held)->where('product_uuid', $product->uuid)->where(fn ($where) => $batch ? $where->where('batch_uuid', '!=', $batch) : $where->where('lot_number', '!=', $lot))->exists();
            if ($other) {
                return "{$location->bin_number} holds another lot, and this warehouse keeps one lot per location.";
            }
        }

        return null;
    }

    /** Why stock may not be put in a location by the warehouse's own rules, or null. */
    public static function refusal(BinLocation $location, Inventory $row, int $quantity): ?string
    {
        $warehouse = $location->warehouse ?? Warehouse::where('uuid', $location->warehouse_uuid)->first();
        if (!$warehouse || !$row->product) {
            return null;
        }
        $free = Locations::free($location);
        if ($free !== null && $quantity > $free && Locations::whenFull($warehouse) === 'block') {
            return "{$location->bin_number} has room for " . max(0, (int) $free) . ", not {$quantity}.";
        }

        return self::mixRefusal($warehouse, $location, $row->product, $row->batch_uuid, $row->lot_number);
    }
}
