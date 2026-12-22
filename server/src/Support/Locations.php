<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a location is and what may be done in it. `pallet_bin_locations` is the record stock
 * points at; its zone, aisle, rack, shelf and bin only say where it stands. Everything that
 * depends on how that is modelled, or on the unit capacity is measured in, is here.
 */
class Locations
{
    public const TYPES = ['pick', 'bulk', 'receiving', 'staging', 'dock', 'quarantine', 'returns', 'storage'];
    /** Stock rests in these only on its way somewhere, so they are never suggested as a home for it. */
    public const PASSING = ['receiving', 'staging', 'dock', 'quarantine', 'returns'];
    public const STOPS   = ['putaway', 'picking', 'counting'];
    /** Statuses from before blocking existed that also take a location out of use. */
    public const OUT_OF_USE = ['inactive', 'maintenance'];
    /** How full a location is, in the unit its capacity is set in (see `unit()`): units on hand. */
    public const LOAD   = '(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.bin_location_uuid = pallet_bin_locations.uuid and i.deleted_at is null)';
    private const KILOS = ['kg' => 1, 'g' => 0.001, 'lb' => 0.45359237, 'lbs' => 0.45359237, 'oz' => 0.028349523];

    public static function unit(): string
    {
        return (string) PalletSettings::get('warehouses.capacity_unit', 'units');
    }

    /** How a warehouse wants its locations used; a missing rule falls back to the one here. */
    public static function rules(?Warehouse $warehouse): array
    {
        return (array) data_get($warehouse?->meta, 'rules', []);
    }

    /** What happens when a location is full: `block`, `warn` or `allow`. */
    public static function whenFull(?Warehouse $warehouse): string
    {
        $mode = data_get(self::rules($warehouse), 'capacity.when_full', data_get(self::rules($warehouse), 'when_full', 'warn'));

        return in_array($mode, ['block', 'warn', 'allow']) ? $mode : 'warn';
    }

    public static function find(?string $id, ?string $warehouseUuid = null): ?BinLocation
    {
        if (!$id) {
            return null;
        }

        return BinLocation::where('company_uuid', session('company'))
            ->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first();
    }

    /** What a scan or a typed code means: a barcode first, then a code; retired ones last. */
    public static function scan(string $code, ?string $warehouseUuid = null): ?BinLocation
    {
        return BinLocation::where('company_uuid', session('company'))
            ->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))
            ->where(fn ($query) => $query->where('barcode', trim($code))->orWhere('bin_number', trim($code)))
            ->orderByRaw('retired_at is not null')->orderByRaw('case when barcode = ? then 0 else 1 end', [trim($code)])->first();
    }

    public static function load(string $uuid): int
    {
        return (int) Inventory::where('bin_location_uuid', $uuid)->sum('quantity');
    }

    /** Room left, or null when no capacity is set. Below zero when it is over. */
    public static function free(BinLocation $location, ?int $load = null): ?float
    {
        return (float) $location->capacity > 0 ? (float) $location->capacity - ($load ?? self::load($location->uuid)) : null;
    }

    public static function kilos(Inventory $row, ?int $quantity = null): ?float
    {
        $item = $row->variant && (float) $row->variant->weight > 0 ? $row->variant : $row->product;
        $unit = strtolower((string) ($item?->weight_unit ?: 'kg'));

        return $item && (float) $item->weight > 0 && isset(self::KILOS[$unit]) ? (float) $item->weight * self::KILOS[$unit] * ($quantity ?? (int) $row->quantity) : null;
    }

    public static function isBlocked(BinLocation $location): bool
    {
        return $location->blocked_at !== null && ($location->blocked_until === null || $location->blocked_until->isFuture());
    }

    /** Why stock may not go in (`putaway`), be picked from (`picking`) or be counted in (`counting`) it, or null. */
    public static function stop(BinLocation $location, string $what): ?string
    {
        if ($location->retired_at) {
            return "{$location->bin_number} is retired.";
        }
        if (self::isBlocked($location) && $location->{"stops_{$what}"}) {
            return "{$location->bin_number} is blocked" . ($location->blocked_reason ? ': ' . lcfirst($location->blocked_reason) : '') . '.';
        }
        if ($what !== 'counting' && in_array($location->status, self::OUT_OF_USE)) {
            return "{$location->bin_number} is out of use ({$location->status}).";
        }
        if ($what === 'picking' && !$location->is_pickable) {
            return "{$location->bin_number} is not a pickable location.";
        }

        return null;
    }

    /** Keep only the stock rows whose location allows it; stock in no location is always kept. */
    public static function allowing($query, string $what, string $column = 'pallet_inventories.bin_location_uuid')
    {
        return $query->where(fn ($where) => $where->whereNull($column)->orWhereNotIn($column, self::closed($what)));
    }

    /** The uuids of this company's locations that do not allow it, as a subquery. */
    public static function closed(string $what)
    {
        return DB::table('pallet_bin_locations as closed')->select('closed.uuid')->where(function ($where) use ($what) {
            $where->whereNotNull('closed.retired_at')
                ->orWhere(fn ($block) => $block->whereNotNull('closed.blocked_at')->where("closed.stops_{$what}", true)->where(fn ($until) => $until->whereNull('closed.blocked_until')->orWhere('closed.blocked_until', '>', now())));
            if ($what !== 'counting') {
                $where->orWhereIn('closed.status', self::OUT_OF_USE);
            }
            if ($what === 'picking') {
                $where->orWhere('closed.is_pickable', false);
            }
        });
    }

    /**
     * Locations with room, nearest first: the same zone and aisle by how many racks away,
     * then the rest of the warehouse by priority.
     *
     * @return Collection<int, array>
     */
    public static function suggest(string $warehouseUuid, int $quantity, ?BinLocation $near = null, array $except = [], int $limit = 5): Collection
    {
        $from  = $near ? BinLocation::positionFor($near) : null;
        $fresh = BinLocation::query()->select('pallet_bin_locations.*')->selectRaw(self::LOAD . ' as load_now')
            ->where('company_uuid', session('company'))->where('warehouse_uuid', $warehouseUuid)
            ->where('capacity', '>', 0)->whereNotNull('zone_uuid')
            ->whereNotIn('uuid', self::closed('putaway'))
            ->when($near && in_array($near->type, self::PASSING), fn ($query) => $query->where(fn ($where) => $where->where('type', $near->type)->orWhereNotIn('type', self::PASSING)), fn ($query) => $query->whereNotIn('type', self::PASSING))
            ->when($near, fn ($query) => $query->where('uuid', '!=', $near->uuid))
            ->when($except, fn ($query) => $query->whereNotIn('uuid', $except))
            ->whereRaw('capacity - ' . self::LOAD . ' >= ?', [max(1, $quantity)])
            ->limit(2000)->get();

        return $fresh->map(function ($location) use ($near, $from) {
            $position  = BinLocation::positionFor($location);
            $sameAisle = $from && $from['aisle'] && $position['aisle'] === $from['aisle'] && $location->zone_uuid === $near->zone_uuid;
            $racks     = $sameAisle && is_numeric($position['rack']) && is_numeric($from['rack']) ? abs((int) $position['rack'] - (int) $from['rack']) : null;

            return [
                'uuid'       => $location->uuid,
                'id'         => $location->public_id,
                'name'       => $location->bin_number,
                'zone'       => $location->zone?->code ?: $location->zone?->name,
                'free'       => (float) $location->capacity - (int) $location->load_now,
                'capacity'   => (float) $location->capacity,
                'empty'      => (int) $location->load_now === 0,
                'same_aisle' => $sameAisle,
                'same_zone'  => $near && $location->zone_uuid === $near->zone_uuid,
                'racks'      => $racks,
                'priority'   => (int) $location->priority,
            ];
        })->sort(fn ($a, $b) => [!$a['same_aisle'], $a['racks'] ?? 999, !$a['same_zone'], !$a['empty'], $a['priority'], $a['name']] <=> [!$b['same_aisle'], $b['racks'] ?? 999, !$b['same_zone'], !$b['empty'], $b['priority'], $b['name']])
            ->take($limit)->values();
    }
}
