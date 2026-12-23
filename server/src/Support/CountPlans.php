<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a count covers, and which products are due one: the scope turned into lines, the
 * value classes, and the programme that plans counts ahead.
 */
class CountPlans
{
    public const KINDS   = ['zone', 'class', 'locations', 'products', 'variance', 'stale', 'all'];
    public const CLASSES = ['A', 'B', 'C'];
    /** Seconds to walk to a location and to count a line in it, for the estimate. */
    private const WALK = 60;
    private const LINE = 45;

    /* ── Scope and rules ──────────────────────────────────────────────── */

    public static function rules(array $given = []): array
    {
        return array_replace(['blind' => (bool) PalletSettings::get('counts.blind', true), 'freeze' => true, 'units' => 2, 'percent' => (float) PalletSettings::get('counts.tolerance', 2), 'include_empty' => true, 'lots' => true, 'recounts' => 2], array_intersect_key(array_filter($given, fn ($value) => $value !== null), array_flip(['blind', 'freeze', 'units', 'percent', 'include_empty', 'lots', 'recounts'])));
    }

    /**
     * Every line a count of this scope would have, in walking order: one per item and lot in
     * a location, and one without an item for a location that should be empty.
     */
    public static function lines(Warehouse $warehouse, array $scope, array $rules): Collection
    {
        $kind      = $scope['kind'] ?? 'all';
        $rows      = Inventory::with(['product', 'variant', 'binLocation', 'batch'])->where('company_uuid', $warehouse->company_uuid)->where('warehouse_uuid', $warehouse->uuid)->whereIn('status', StockControl::USABLE)->where(fn ($query) => $query->where('quantity', '>', 0)->orWhere('reserved_quantity', '>', 0));
        $spots     = BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at');
        $byProduct = null;
        switch ($kind) {
            case 'zone':
                $spots->whereIn('zone_uuid', (array) ($scope['zones'] ?? []));
                break;
            case 'locations':
                $spots->whereIn('uuid', (array) ($scope['locations'] ?? []));
                break;
            case 'products':
                $byProduct = (array) ($scope['products'] ?? []);
                break;
            case 'class':
                $byProduct = self::classes($warehouse)->filter(fn ($class) => in_array($class, (array) ($scope['classes'] ?? [])))->keys()->all();
                break;
            case 'variance':
                $was = self::varied($warehouse);
                $rows->where(fn ($query) => $query->whereIn('uuid', $was['rows'])->orWhereIn('bin_location_uuid', $was['bins']));
                $spots->whereIn('uuid', $was['bins']);
                break;
            case 'stale':
                $since = now()->subDays(max(1, (int) ($scope['days'] ?? 90)));
                $rows->where(fn ($query) => $query->whereNull('last_counted_at')->orWhere('last_counted_at', '<', $since));
                break;
        }
        if ($byProduct !== null) {
            $rows->whereIn('product_uuid', $byProduct);
        } elseif (in_array($kind, ['zone', 'locations'])) {
            $rows->whereIn('bin_location_uuid', (clone $spots)->select('uuid'));
        }
        if ($kind !== 'variance') {
            $closed = Locations::closed('counting');
            $rows->where(fn ($query) => $query->whereNull('bin_location_uuid')->orWhereNotIn('bin_location_uuid', $closed));
            $spots->whereNotIn('uuid', Locations::closed('counting'));
        }
        $rows  = $rows->get();
        $lines = $rows->groupBy(fn ($row) => implode('|', [$row->bin_location_uuid, $row->product_uuid, $row->variant_uuid, ($rules['lots'] ?? true) ? StockControl::lot($row) : '', $row->uuid]))->map(function ($set) {
            $row = $set->first();

            return ['bin' => $row->binLocation, 'product' => $row->product, 'variant' => $row->variant, 'inventory_uuid' => $row->uuid, 'batch_uuid' => $row->batch_uuid, 'lot' => StockControl::lot($row), 'serial' => $row->serial_number, 'expected' => (int) $set->sum('quantity'), 'reserved' => (int) $set->sum('reserved_quantity')];
        })->values();

        // a location somebody would walk past anyway: it should be empty, and the count says whether it is
        if (($rules['include_empty'] ?? true) && in_array($kind, ['zone', 'locations', 'all'])) {
            $full  = Inventory::where('warehouse_uuid', $warehouse->uuid)->whereNotNull('bin_location_uuid')->where('quantity', '>', 0)->distinct()->pluck('bin_location_uuid');
            $lines = $lines->concat($spots->whereNotIn('uuid', $full)->get()->map(fn ($bin) => ['bin' => $bin, 'product' => null, 'variant' => null, 'inventory_uuid' => null, 'batch_uuid' => null, 'lot' => null, 'serial' => null, 'expected' => 0, 'reserved' => 0]));
        }

        return $lines->sortBy(fn ($line) => self::walk($line['bin']) . '|' . $line['product']?->name)->values()->map(fn ($line, $index) => $line + ['task' => self::task($line['bin']), 'sequence' => $index + 1]);
    }

    /** Zone, then aisle, rack and level; what is in no location comes last. */
    public static function walk(?BinLocation $bin): string
    {
        if (!$bin) {
            return '~';
        }
        $at = BinLocation::positionFor($bin);

        return implode('|', [$at['aisle'] ?? '', str_pad((string) $at['rack'], 6, '0', STR_PAD_LEFT), str_pad((string) $at['level'], 4, '0', STR_PAD_LEFT), $bin->bin_number]);
    }

    /** The part of a count one person takes: an aisle, or the zone of a location that has none. */
    public static function task(?BinLocation $bin): string
    {
        $aisle = $bin ? BinLocation::positionFor($bin)['aisle'] : null;

        return $bin ? ($aisle ?: ($bin->zone?->code ?: $bin->zone?->name ?: $bin->bin_number)) : 'unbinned';
    }

    public static function minutes(iterable $lines): int
    {
        $lines = collect($lines);

        return (int) ceil(($lines->map(fn ($line) => $line['bin']?->uuid ?? $line['bin_location_uuid'] ?? 'none')->unique()->count() * self::WALK + $lines->count() * self::LINE) / 60);
    }

    /** How to say a scope in a list. @return array{kind: string, names: array, count: int} */
    public static function scopeOf(CycleCount $count): array
    {
        $scope = (array) $count->scope;
        $kind  = $scope['kind'] ?? ($count->zone_uuid ? 'zone' : (data_get($count->meta, 'inventory_uuids') || $count->type === 'spot' ? 'rows' : 'all'));
        $names = match ($kind) {
            'zone'      => DB::table('pallet_warehouse_zones')->whereIn('uuid', (array) ($scope['zones'] ?? [$count->zone_uuid]))->get(['code', 'name'])->map(fn ($zone) => $zone->code ?: $zone->name)->all(),
            'class'     => (array) ($scope['classes'] ?? []),
            'locations' => BinLocation::whereIn('uuid', (array) ($scope['locations'] ?? []))->orderBy('bin_number')->pluck('bin_number')->all(),
            'products'  => Product::withTrashed()->whereIn('uuid', (array) ($scope['products'] ?? []))->pluck('name')->all(),
            default     => [],
        };

        return ['kind' => $kind, 'names' => $names, 'count' => count($names), 'days' => $scope['days'] ?? null];
    }

    /** Where the last posted count of each place was off. */
    protected static function varied(Warehouse $warehouse): array
    {
        $items = CycleCountItem::withOnly([])->whereIn('cycle_count_uuid', CycleCount::withOnly([])->where('warehouse_uuid', $warehouse->uuid)->where('status', 'approved')->where('updated_at', '>=', now()->subDays(180))->select('uuid'))
            ->orderByDesc('id')->get(['uuid', 'inventory_uuid', 'bin_location_uuid', 'product_uuid', 'variance', 'final_quantity', 'expected_quantity'])
            ->unique(fn ($item) => ($item->inventory_uuid ?: $item->bin_location_uuid) . $item->product_uuid)->filter(fn ($item) => (int) ($item->final_quantity !== null ? $item->final_quantity - $item->expected_quantity : $item->variance) !== 0);

        return ['rows' => $items->pluck('inventory_uuid')->filter()->values()->all(), 'bins' => $items->pluck('bin_location_uuid')->filter()->unique()->values()->all()];
    }

    /** Open pick lists that still have to take something from these locations. */
    public static function picking(array $bins, array $rows = []): Collection
    {
        return PickListItem::with('pickList')->whereNull('picked_at')->where(fn ($query) => $query->whereIn('bin_location_uuid', $bins)->orWhereIn('inventory_uuid', $rows))
            ->whereHas('pickList', fn ($query) => $query->where('company_uuid', session('company'))->whereIn('status', ['released', 'assigned', 'in_progress']))->get()
            ->map(fn ($line) => $line->pickList)->filter()->unique('uuid')->map(fn ($list) => ['id' => $list->public_id, 'number' => $list->pick_list_number])->values();
    }

    /* ── Classes ──────────────────────────────────────────────────────── */

    /**
     * Products by what their use is worth: A is the first 80% of the value that left in 90
     * days, B the next 15%, C the rest. With nothing shipped yet, by the value on hand.
     *
     * @return Collection<string, string> product uuid to class
     */
    public static function classes(Warehouse $warehouse): Collection
    {
        $cost  = 'coalesce(nullif(%s.unit_cost, 0), p.unit_cost, 0)';
        $held  = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->where('i.warehouse_uuid', $warehouse->uuid)->whereNull('i.deleted_at')->whereNull('p.deleted_at')
            ->groupBy('i.product_uuid')->selectRaw('i.product_uuid, sum(i.quantity * ' . sprintf($cost, 'i') . ') as worth')->pluck('worth', 'product_uuid');
        $used  = DB::table('pallet_stock_transactions as t')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->where('t.destination_uuid', $warehouse->uuid)->whereNull('t.deleted_at')
            ->whereIn('t.transaction_type', [...ProductTimeline::GROUPS['fulfilment'], 'transferred'])->where('t.quantity', '<', 0)->where('t.created_at', '>=', now()->subDays(90))
            ->groupBy('t.product_uuid')->selectRaw('t.product_uuid, sum(-t.quantity * ' . sprintf($cost, 'i') . ') as worth')->pluck('worth', 'product_uuid');
        $by    = $used->sum() > 0 ? $used : $held;
        $all   = $held->keys()->mapWithKeys(fn ($uuid) => [$uuid => (float) ($by[$uuid] ?? 0)])->sortDesc();
        $total = $all->sum();
        $sum   = 0.0;

        return $all->map(function ($worth) use (&$sum, $total) {
            $before = $total > 0 ? $sum / $total : 1;
            $sum += $worth;

            return $worth <= 0 ? 'C' : ($before < 0.8 ? 'A' : ($before < 0.95 ? 'B' : 'C'));
        });
    }

    /* ── The programme ────────────────────────────────────────────────── */

    public static function programme(): array
    {
        $set            = (array) PalletSettings::get('counts.programme', []);
        $set['classes'] = array_map('intval', array_replace(['A' => 30, 'B' => 90, 'C' => 365], (array) ($set['classes'] ?? [])));

        return $set;
    }

    /** Warehouses the programme counts: the chosen ones, or all that hold stock. */
    public static function warehouses(): Collection
    {
        $chosen = array_filter((array) (self::programme()['warehouses'] ?? []));

        return Warehouses::query()->when($chosen, fn ($query) => $query->whereIn('uuid', $chosen), fn ($query) => $query->whereIn('uuid', Inventory::where('company_uuid', session('company'))->where('quantity', '>', 0)->select('warehouse_uuid')))->get();
    }

    /**
     * Every product held there with its class, when it was last counted and when it is due.
     *
     * @return Collection<int, array{product: string, warehouse: string, class: string, last: ?Carbon, due: Carbon}>
     */
    public static function dates(Warehouse $warehouse): Collection
    {
        $every = self::programme()['classes'];
        $last  = Inventory::where('warehouse_uuid', $warehouse->uuid)->where('quantity', '>', 0)->groupBy('product_uuid')->selectRaw('product_uuid, min(coalesce(last_counted_at, created_at)) as since, min(case when last_counted_at is null then 0 else 1 end) as counted')->toBase()->get()->keyBy('product_uuid');

        return self::classes($warehouse)->filter(fn ($class, $uuid) => $last->has($uuid))->map(fn ($class, $uuid) => [
            'product' => $uuid, 'warehouse' => $warehouse->uuid, 'class' => $class, 'last' => $last[$uuid]->counted ? Carbon::parse($last[$uuid]->since) : null, 'due' => Carbon::parse($last[$uuid]->since)->addDays($every[$class])->startOfDay(),
        ])->values();
    }

    /** The programme card: per class how many are due and overdue, how much of it was counted this quarter, and the next two weeks. */
    public static function overview(): array
    {
        $set     = self::programme();
        $places  = self::warehouses();
        $dates   = $places->flatMap(fn ($warehouse) => self::dates($warehouse));
        $today   = now()->startOfDay();
        $quarter = now()->startOfQuarter();
        $planned = CycleCount::withOnly(['warehouse', 'zone'])->where('company_uuid', session('company'))->whereIn('status', ['pending', 'in_progress'])->whereBetween('scheduled_at', [$today, $today->copy()->addDays(14)->endOfDay()])->get();

        return [
            'on'      => (bool) ($set['on'] ?? false), 'settings' => $set, 'warehouses' => $places->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'name' => $warehouse->name])->values(),
            'classes' => collect(self::CLASSES)->map(function ($class) use ($dates, $set, $today, $quarter) {
                $of = $dates->where('class', $class);

                return ['class' => $class, 'products' => $of->count(), 'every' => $set['classes'][$class], 'due' => $of->filter(fn ($row) => $row['due']->gte($today) && $row['due']->lte($today->copy()->addDays(14)))->count(), 'overdue' => $of->filter(fn ($row) => $row['due']->lt($today))->count(), 'coverage' => $of->count() ? round($of->filter(fn ($row) => $row['last']?->gte($quarter))->count() / $of->count() * 100) : null];
            }),
            'calendar' => collect(range(0, 13))->map(fn ($day) => $today->copy()->addDays($day))->reject(fn ($day) => $day->isWeekend())->take(10)->map(fn ($day) => [
                'date'    => $day->toDateString(),
                'planned' => $planned->filter(fn ($count) => $count->scheduled_at->isSameDay($day))->map(fn ($count) => ['id' => $count->public_id, 'scope' => self::scopeOf($count), 'warehouse' => $count->warehouse?->name])->values(),
                'due'     => $dates->filter(fn ($row) => $row['due']->isSameDay($day) || ($day->isSameDay($today) && $row['due']->lt($today)))->groupBy(fn ($row) => $row['warehouse'] . $row['class'])->map(fn ($set) => ['class' => $set->first()['class'], 'warehouse' => $places->firstWhere('uuid', $set->first()['warehouse'])?->name, 'products' => $set->count()])->values(),
            ])->values(),
        ];
    }

    /** Plan counts for what is due soon and not in an open count yet. Returns the counts made. */
    public static function generate(): Collection
    {
        $set = self::programme();
        if (!($set['on'] ?? false)) {
            return collect();
        }
        $until = now()->startOfDay()->addDays(max(0, (int) ($set['lead_days'] ?? 2)));

        return self::warehouses()->flatMap(function ($warehouse) use ($set, $until) {
            $open = CycleCountItem::withOnly([])->whereIn('cycle_count_uuid', CycleCount::withOnly([])->where('warehouse_uuid', $warehouse->uuid)->whereIn('status', ['pending', 'in_progress', 'completed'])->select('uuid'))->whereNotNull('product_uuid')->pluck('product_uuid')->flip();

            return self::dates($warehouse)->filter(fn ($row) => $row['due']->lte($until) && !$open->has($row['product']))->groupBy('class')->map(fn ($rows, $class) => Counts::plan($warehouse, ['kind' => 'products', 'products' => $rows->pluck('product')->all(), 'class' => $class, 'source' => 'programme'], ['blind' => $set['blind'] ?? true, 'freeze' => $set['freeze'] ?? true], ['scheduled_at' => $rows->min('due')->max(now()->startOfDay()->addDay())->setTime(8, 0), 'type' => 'abc']))->values();
        });
    }
}
