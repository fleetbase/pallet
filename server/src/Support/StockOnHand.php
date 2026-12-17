<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is on hand, per stock row, with one meaning of "available" and of every view the
 * stock screens show. Given a date, the same figures as they were then: today's units with
 * the movements written since taken back out, rows that are gone by now included.
 */
class StockOnHand
{
    public const VIEWS   = ['unbinned', 'low', 'expiring', 'expired', 'quarantined', 'reserved'];
    /** Batch statuses whose units are not for sale. */
    public const HELD    = ['quarantine', 'quarantined', 'on_hold', 'recalled', 'rejected'];
    public const HOLDING = ['reserved', 'released'];
    private const LOT    = 'coalesce(i.lot_number, l.batch_number)';
    private const EXPIRY = 'coalesce(i.expiry_date_at, l.expiry_date_at)';
    private const COST   = 'coalesce(i.unit_cost, p.unit_cost)';
    private const POINT  = 'coalesce(s.reorder_point, nullif(i.reorder_point, 0), p.reorder_point)';

    private string $onHand;
    private string $reserved;
    private string $available;

    public function __construct(private ?Carbon $at = null)
    {
        $now             = ($at ?? now())->format('Y-m-d H:i:s');
        $this->onHand    = $at ? '(coalesce(i.quantity, 0) - coalesce(later.moved, 0))' : 'coalesce(i.quantity, 0)';
        $this->reserved  = $at ? '(case when coalesce(i.reserved_quantity, 0) - coalesce(later.held, 0) > 0 then coalesce(i.reserved_quantity, 0) - coalesce(later.held, 0) else 0 end)' : 'coalesce(i.reserved_quantity, 0)';
        $held            = "'" . implode("','", self::HELD) . "'";
        $free            = "({$this->onHand} - {$this->reserved} - coalesce(i.quarantined, 0))";
        $this->available = '(case when ' . self::EXPIRY . " <= '{$now}' or i.status = 'quarantined' or l.status in ({$held}) or {$free} < 0 then 0 else {$free} end)";
    }

    /** Every stock row, joined to what its line names. */
    public function query(): Builder
    {
        $query = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')
            ->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 'i.variant_uuid')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')
            ->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_warehouse_zones as z', 'z.uuid', '=', 'b.zone_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')
            ->leftJoin('pallet_product_warehouse_settings as s', fn ($join) => $join->on('s.product_uuid', '=', 'i.product_uuid')->on('s.warehouse_uuid', '=', 'i.warehouse_uuid')->whereNull('s.deleted_at'))
            ->where('i.company_uuid', session('company'));
        if (!$this->at) {
            return $query->whereNull('i.deleted_at')->whereNull('p.deleted_at');
        }
        $later = DB::table('pallet_stock_transactions')->where('company_uuid', session('company'))->whereNull('deleted_at')->whereNotNull('inventory_uuid')
            ->whereRaw('coalesce(transaction_created_at, created_at) > ?', [$this->at->format('Y-m-d H:i:s')])->groupBy('inventory_uuid')
            ->selectRaw("inventory_uuid, sum(case when transaction_type in ('reserved', 'released') then 0 else quantity end) as moved, sum(case transaction_type when 'reserved' then quantity when 'released' then -quantity when 'fulfilled_reserved' then quantity else 0 end) as held");

        return $query->leftJoinSub($later, 'later', 'later.inventory_uuid', '=', 'i.uuid')->whereRaw("{$this->onHand} <> 0")
            // a row removed before then had nothing left to show, unless the ledger says it did
            ->where(fn ($where) => $where->whereNull('i.deleted_at')->orWhere('i.deleted_at', '>', $this->at->format('Y-m-d H:i:s')));
    }

    /** @param array<string, mixed> $by view, query, warehouse, product, location, zeros */
    public function filter(Builder $query, array $by): Builder
    {
        $now    = $this->at ?? now();
        $expiry = DB::raw(self::EXPIRY);
        match ($by['view'] ?? null) {
            'unbinned'    => $query->whereNull('i.bin_location_uuid')->whereRaw("{$this->onHand} > 0"),
            'reserved'    => $query->whereRaw("{$this->reserved} > 0"),
            'quarantined' => $query->where(fn ($where) => $where->where('i.quarantined', '>', 0)->orWhere('i.status', 'quarantined')->orWhereIn('l.status', self::HELD))->whereRaw("{$this->onHand} > 0"),
            'expired'     => $query->where($expiry, '<=', $now)->whereRaw("{$this->onHand} > 0"),
            'expiring'    => $query->where($expiry, '>', $now)->where($expiry, '<=', (clone $now)->addDays(max(1, (int) ($by['days'] ?? 30))))->whereRaw("{$this->onHand} > 0"),
            default       => null,
        };
        if (empty($by['zeros'])) {
            $query->whereRaw("({$this->onHand} <> 0 or {$this->reserved} <> 0)");
        }
        foreach (['warehouse' => 'w', 'product' => 'p', 'location' => 'b'] as $key => $table) {
            $query->when($by[$key] ?? null, fn ($where, $id) => $where->where(fn ($either) => $either->where("{$table}.uuid", $id)->orWhere("{$table}.public_id", $id)));
        }
        $query->when($by['ids'] ?? null, fn ($where, $ids) => $where->whereIn('i.uuid', (array) $ids));
        if (($text = trim((string) ($by['query'] ?? ''))) !== '') {
            $like = '%' . addcslashes($text, '%_\\') . '%';
            $query->where(function ($where) use ($like) {
                foreach (['p.name', 'p.sku', 'p.barcode', 'v.sku', 'v.name', 'i.lot_number', 'l.batch_number', 'b.bin_number', 'w.name', 'i.public_id'] as $column) {
                    $where->orWhere($column, 'like', $like);
                }
            });
        }

        return $query;
    }

    /** @return array{rows: int, products: int, warehouses: int, on_hand: int, reserved: int, available: int, value: float, unpriced: int} */
    public function totals(Builder $query): array
    {
        $sum = (clone $query)->reorder()->selectRaw('count(*) as n, count(distinct i.product_uuid) as products, count(distinct i.warehouse_uuid) as warehouses')
            ->selectRaw("coalesce(sum({$this->onHand}), 0) as on_hand, coalesce(sum({$this->reserved}), 0) as reserved, coalesce(sum({$this->available}), 0) as available")
            ->selectRaw("coalesce(sum({$this->onHand} * coalesce(" . self::COST . ', 0)), 0) as worth, sum(case when ' . self::COST . " is null and {$this->onHand} > 0 then 1 else 0 end) as unpriced")->first();

        return ['rows' => (int) $sum->n, 'products' => (int) $sum->products, 'warehouses' => (int) $sum->warehouses, 'on_hand' => (int) $sum->on_hand, 'reserved' => (int) $sum->reserved, 'available' => (int) $sum->available, 'value' => round((float) $sum->worth, 2), 'unpriced' => (int) $sum->unpriced];
    }

    /** How many rows each view holds, for its tab. */
    public function counts(array $by = []): array
    {
        $count = fn ($view) => $this->filter($this->query(), ['view' => $view] + $by)->count();

        return ['all' => $count(null), 'low' => $this->at ? null : count(self::low($by['warehouse'] ?? null))] + collect(['unbinned', 'expiring', 'expired', 'quarantined', 'reserved'])->mapWithKeys(fn ($view) => [$view => $count($view)])->all();
    }

    public function rows(Builder $query): Collection
    {
        $now = $this->at ?? now();

        return $query->select(['i.uuid', 'i.public_id', 'i.status', 'i.product_uuid', 'i.variant_uuid', 'i.warehouse_uuid', 'i.bin_location_uuid', 'i.batch_uuid', 'i.quarantined', 'i.damaged', 'i.received_at', 'i.created_at',
            'p.name as product', 'p.public_id as product_id', 'p.sku', 'p.currency', 'p.is_kit', 'p.is_lot_tracked', 'p.is_perishable', 'p.has_variants', 'v.name as variant', 'v.sku as variant_sku', 'w.name as warehouse', 'w.public_id as warehouse_id', 'b.bin_number as location', 'b.public_id as location_id', 'z.code as zone_code', 'z.name as zone_name', 'l.public_id as lot_id', 'l.status as lot_status', 'l.quantity as lot_received'])
            ->selectRaw(self::LOT . ' as lot, ' . self::EXPIRY . ' as expires, ' . self::COST . ' as cost, ' . self::POINT . " as reorder_point, {$this->onHand} as on_hand, {$this->reserved} as reserved, {$this->available} as available")
            ->get()->map(fn ($row) => $this->present($row, $now));
    }

    private function present(object $row, Carbon $now): array
    {
        $expires = $row->expires ? Carbon::parse($row->expires) : null;
        $days    = $expires ? (int) floor(($expires->timestamp - $now->timestamp) / 86400) : null;
        $isHeld  = (int) $row->quarantined > 0 || $row->status === 'quarantined' || in_array($row->lot_status, self::HELD, true);
        $point   = $row->reorder_point !== null ? (int) $row->reorder_point : null;
        $state   = match (true) {
            (int) $row->on_hand === 0                          => 'empty',
            $expires && $expires->lte($now)                    => 'expired',
            $isHeld                                            => 'quarantined',
            $days !== null && $days <= 30                      => 'expiring',
            !$row->bin_location_uuid                           => 'unbinned',
            $point !== null && (int) $row->available <= $point => 'low',
            default                                            => 'in_stock',
        };

        return [
            'kind'      => 'row', 'uuid' => $row->uuid, 'public_id' => $row->public_id, 'state' => $state, 'days' => $days,
            'product'   => $row->product, 'product_id' => $row->product_id, 'product_uuid' => $row->product_uuid, 'sku' => $row->variant_sku ?: $row->sku, 'variant' => $row->variant, 'is_kit' => (bool) $row->is_kit,
            'warehouse' => $row->warehouse, 'warehouse_id' => $row->warehouse_id, 'warehouse_uuid' => $row->warehouse_uuid, 'location' => $row->location, 'location_id' => $row->location_id, 'location_uuid' => $row->bin_location_uuid, 'zone' => $row->zone_code ?: $row->zone_name,
            'lot'       => $row->lot, 'lot_id' => $row->lot_id, 'lot_status' => $row->lot_status, 'expires' => $expires?->toIso8601String(), 'received_at' => ($row->received_at ?? $row->created_at) ? Carbon::parse($row->received_at ?? $row->created_at)->toIso8601String() : null,
            'item'      => ['uuid' => $row->product_uuid, 'public_id' => $row->product_id, 'name' => $row->product, 'sku' => $row->sku, 'currency' => $row->currency, 'is_lot_tracked' => (bool) $row->is_lot_tracked, 'is_perishable' => (bool) $row->is_perishable, 'has_variants' => (bool) $row->has_variants],
            'on_hand'   => (int) $row->on_hand, 'reserved' => (int) $row->reserved, 'available' => (int) $row->available, 'quarantined' => $isHeld && (int) $row->quarantined === 0 ? (int) $row->on_hand : (int) $row->quarantined,
            'cost'      => $row->cost !== null ? (float) $row->cost : null, 'value' => $row->cost !== null ? round((float) $row->cost * (int) $row->on_hand, 2) : null, 'currency' => $row->currency,
        ];
    }

    /** A page of products, each with its rows under it. */
    public function byProduct(Builder $query, string $sort, int $page, int $limit): array
    {
        $order = ['name' => 'p.name', 'sku' => 'p.sku', 'on_hand' => DB::raw("sum({$this->onHand})"), 'available' => DB::raw("sum({$this->available})"), 'reserved' => DB::raw("sum({$this->reserved})")];
        $paged = (clone $query)->groupBy('i.product_uuid', 'p.name', 'p.sku')->select('i.product_uuid')->orderBy($order[ltrim($sort, '-')] ?? 'p.name', str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('i.product_uuid');
        $total = (clone $query)->distinct()->count('i.product_uuid');
        $ids   = $paged->offset(($page - 1) * $limit)->limit($limit)->pluck('product_uuid');
        $rows  = $this->rows((clone $query)->whereIn('i.product_uuid', $ids)->orderBy('w.name')->orderByRaw('b.bin_number is null')->orderBy('b.bin_number')->orderByRaw(self::EXPIRY))->groupBy('product_uuid');
        $lines = $ids->flatMap(function ($id) use ($rows) {
            $mine  = $rows[$id];
            $first = $mine->first();

            return collect([['kind' => 'group', 'uuid' => "p:{$id}", 'public_id' => $first['product_id'], 'product' => $first['product'], 'product_id' => $first['product_id'], 'product_uuid' => $id, 'sku' => $first['variant'] ? null : $first['sku'], 'is_kit' => $first['is_kit'], 'rows' => $mine->count(), 'places' => $mine->pluck('warehouse_uuid')->unique()->count(), 'on_hand' => $mine->sum('on_hand'), 'reserved' => $mine->sum('reserved'), 'available' => $mine->sum('available')]])->concat($mine);
        });

        return [$lines->values(), $total];
    }

    /** Every location with what is in it, unbinned stock last in each warehouse; empty ones when asked for. */
    public function byLocation(Builder $query, bool $empty, int $page, int $limit, ?string $warehouse = null, ?string $text = null): array
    {
        $rows   = $this->rows((clone $query)->orderBy('b.bin_number')->orderBy('p.name'))->groupBy(fn ($row) => $row['location_uuid'] ?? "none:{$row['warehouse_uuid']}");
        $shown  = DB::table('pallet_bin_locations as b')->join('pallet_warehouses as w', 'w.uuid', '=', 'b.warehouse_uuid')->leftJoin('pallet_warehouse_zones as z', 'z.uuid', '=', 'b.zone_uuid')
            ->where('b.company_uuid', session('company'))->whereNull('b.deleted_at')->whereNull('w.deleted_at')->when($warehouse, fn ($where) => $where->where(fn ($either) => $either->where('w.uuid', $warehouse)->orWhere('w.public_id', $warehouse)))
            ->where(fn ($where) => $where->whereIn('b.uuid', $rows->keys())->when($empty, fn ($or) => $or->orWhere(fn ($all) => $all->whereNull('b.retired_at')->when($text, fn ($named) => $named->where('b.bin_number', 'like', '%' . addcslashes($text, '%_\\') . '%')))))
            ->orderBy('w.name')->orderByRaw('z.uuid is null')->orderBy('z.code')->orderBy('b.bin_number')
            ->get(['b.uuid', 'b.public_id', 'b.bin_number', 'b.capacity', 'b.zone_uuid', 'b.warehouse_uuid', 'w.name as warehouse', 'w.public_id as warehouse_id', 'z.code as zone_code', 'z.name as zone_name']);
        $places = $shown->map(fn ($bin) => ['uuid' => $bin->uuid, 'public_id' => $bin->public_id, 'name' => $bin->bin_number, 'zone' => $bin->zone_code ?: $bin->zone_name, 'has_zone' => $bin->zone_uuid !== null, 'capacity' => (float) $bin->capacity, 'warehouse_uuid' => $bin->warehouse_uuid, 'warehouse' => $bin->warehouse, 'warehouse_id' => $bin->warehouse_id]);
        foreach ($rows as $key => $mine) {
            if (str_starts_with((string) $key, 'none:')) {
                $places->push(['uuid' => null, 'public_id' => null, 'name' => null, 'zone' => null, 'has_zone' => true, 'capacity' => 0.0, 'warehouse_uuid' => $mine[0]['warehouse_uuid'], 'warehouse' => $mine[0]['warehouse'], 'warehouse_id' => $mine[0]['warehouse_id']]);
            }
        }
        $all = $places->groupBy('warehouse_uuid');
        if ($empty && !$text) {
            // a warehouse with no locations at all is worth saying so
            DB::table('pallet_warehouses')->where('company_uuid', session('company'))->whereNull('deleted_at')->whereNotIn('uuid', $all->keys()->filter())->when($warehouse, fn ($where) => $where->where(fn ($either) => $either->where('uuid', $warehouse)->orWhere('public_id', $warehouse)))->orderBy('name')->get(['uuid', 'public_id', 'name'])
                ->each(fn ($house) => $all->put($house->uuid, collect([['uuid' => null, 'nothing' => true, 'warehouse_uuid' => $house->uuid, 'warehouse' => $house->name, 'warehouse_id' => $house->public_id]])));
        }
        $flat  = $all->sortBy(fn ($list) => $list[0]['warehouse'])->flatten(1)->values();
        $zones = $places->groupBy('warehouse_uuid')->map(fn ($list) => $list->pluck('zone')->filter()->unique()->count());
        $last  = null;
        $lines = collect();
        foreach ($flat->slice(($page - 1) * $limit, $limit) as $place) {
            if ($last !== $place['warehouse_uuid']) {
                $last = $place['warehouse_uuid'];
                $lines->push(['kind' => 'group', 'uuid' => "w:{$last}", 'public_id' => $place['warehouse_id'], 'warehouse' => $place['warehouse'], 'warehouse_id' => $place['warehouse_id'], 'locations' => $all[$last]->whereNotNull('uuid')->count(), 'zones' => $zones[$last] ?? 0]);
            }
            if (!empty($place['nothing'])) {
                $lines->push(['kind' => 'none', 'uuid' => "n:{$last}", 'warehouse_uuid' => $last, 'warehouse_id' => $place['warehouse_id']]);
                continue;
            }
            $mine = $rows[$place['uuid'] ?? "none:{$last}"] ?? collect();
            $load = $mine->sum('on_hand');
            $spot = ['place' => $place, 'load' => $load, 'fill' => $place['capacity'] > 0 ? round($load / $place['capacity'] * 100, 1) : null];
            if ($mine->isEmpty()) {
                $lines->push(['kind' => 'empty', 'uuid' => "b:{$place['uuid']}", 'public_id' => null, 'location' => $place['name'], 'on_hand' => 0, 'available' => 0, 'state' => $place['has_zone'] ? 'empty' : 'no_zone', 'is_first' => true] + $spot);
            }
            foreach ($mine->values() as $index => $row) {
                $lines->push($row + ['is_first' => $index === 0] + $spot);
            }
        }

        return [$lines, $flat->count()];
    }

    /** Lots, the one to use first at the top: earliest expiry, then oldest received. */
    public static function lots(array $by, int $page, int $limit): array
    {
        $now    = now();
        $onHand = '(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.batch_uuid = l.uuid and i.deleted_at is null)';
        $base   = DB::table('pallet_batches as l')->join('pallet_products as p', 'p.uuid', '=', 'l.product_uuid')->where('l.company_uuid', session('company'))->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->when($by['product'] ?? null, fn ($where, $id) => $where->where(fn ($either) => $either->where('p.uuid', $id)->orWhere('p.public_id', $id)))
            ->when($by['warehouse'] ?? null, fn ($where, $id) => $where->whereExists(fn ($row) => $row->from('pallet_inventories as i')->join('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')->whereColumn('i.batch_uuid', 'l.uuid')->whereNull('i.deleted_at')->where(fn ($either) => $either->where('w.uuid', $id)->orWhere('w.public_id', $id))))
            ->when(trim((string) ($by['query'] ?? '')), fn ($where, $text) => $where->where(fn ($any) => $any->where('l.batch_number', 'like', "%{$text}%")->orWhere('l.supplier_lot', 'like', "%{$text}%")->orWhere('p.name', 'like', "%{$text}%")->orWhere('p.sku', 'like', "%{$text}%")));
        $held   = fn ($query, array $statuses) => $query->whereRaw("{$onHand} > 0")->whereIn('l.status', $statuses);
        $view   = fn ($query, ?string $name) => match ($name) {
            'expiring'    => $query->whereRaw("{$onHand} > 0")->where('l.expiry_date_at', '>', $now)->where('l.expiry_date_at', '<=', (clone $now)->addDays(30)),
            'expired'     => $query->whereRaw("{$onHand} > 0")->where('l.expiry_date_at', '<=', $now),
            'quarantined' => $query->whereRaw("{$onHand} > 0")->where(fn ($where) => $where->whereIn('l.status', ['quarantine', 'quarantined'])->orWhereExists(fn ($row) => $row->from('pallet_inventories as i')->whereColumn('i.batch_uuid', 'l.uuid')->whereNull('i.deleted_at')->where('i.status', 'quarantined'))),
            'on_hold'     => $held($query, ['on_hold']),
            'recalled'    => $held($query, ['recalled']),
            'depleted'    => $query->whereRaw("{$onHand} <= 0"),
            default       => $query,
        };
        $counts = collect([null, 'expiring', 'expired', 'quarantined', 'on_hold', 'recalled', 'depleted'])->mapWithKeys(fn ($name) => [$name ?? 'all' => $view(clone $base, $name)->count()])->all();
        $found  = $view(clone $base, $by['view'] ?? null);
        $total  = $found->count();
        $lots   = $found->select(['l.uuid', 'l.public_id', 'l.batch_number', 'l.supplier_lot', 'l.status', 'l.manufacture_date_at', 'l.expiry_date_at', 'l.created_at', 'p.uuid as product_uuid', 'p.public_id as product_id', 'p.name as product', 'p.sku'])->selectRaw("{$onHand} as on_hand")
            ->orderByRaw("case when {$onHand} > 0 then 0 else 1 end")->orderByRaw('l.expiry_date_at is null')->orderBy('l.expiry_date_at')->orderBy('l.created_at')->offset(($page - 1) * $limit)->limit($limit)->get();
        $rows     = DB::table('pallet_inventories as i')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->whereIn('i.batch_uuid', $lots->pluck('uuid'))->whereNull('i.deleted_at')->where('i.quantity', '>', 0)->orderByDesc('i.quantity')->get(['i.uuid', 'i.batch_uuid', 'i.quantity', 'i.status', 'w.name as warehouse', 'b.bin_number as location'])->groupBy('batch_uuid');
        $received = DB::table('pallet_stock_transactions')->whereIn('batch_uuid', $lots->pluck('uuid'))->where('transaction_type', 'received')->whereNull('deleted_at')->groupBy('batch_uuid')->selectRaw('batch_uuid, sum(quantity) as units')->pluck('units', 'batch_uuid');

        return [$lots->map(function ($lot) use ($rows, $received, $now) {
            $mine    = $rows[$lot->uuid] ?? collect();
            $expires = $lot->expiry_date_at ? Carbon::parse($lot->expiry_date_at) : null;
            $days    = $expires ? (int) floor(($expires->timestamp - $now->timestamp) / 86400) : null;
            $state   = match (true) {
                $mine->isEmpty()                                                                                       => 'depleted',
                $lot->status === 'recalled'                                                                            => 'recalled',
                in_array($lot->status, ['quarantine', 'quarantined']) || $mine->contains('status', 'quarantined')      => 'quarantined',
                $lot->status === 'on_hold'                                                                             => 'on_hold',
                $expires && $expires->lte($now)                                                                        => 'expired',
                $days !== null && $days <= 30                                                                          => 'expiring',
                default                                                                                                => 'released',
            };

            return [
                'kind'  => 'lot', 'uuid' => $lot->uuid, 'public_id' => $lot->public_id, 'lot' => $lot->batch_number, 'supplier_lot' => $lot->supplier_lot, 'product' => $lot->product, 'product_id' => $lot->product_id, 'product_uuid' => $lot->product_uuid, 'sku' => $lot->sku,
                'made'  => $lot->manufacture_date_at ? Carbon::parse($lot->manufacture_date_at)->toIso8601String() : null, 'expires' => $expires?->toIso8601String(), 'days' => $days, 'received' => isset($received[$lot->uuid]) ? (int) $received[$lot->uuid] : null, 'on_hand' => (int) $lot->on_hand,
                'where' => $mine->isEmpty() ? null : ['warehouse' => $mine[0]->warehouse, 'location' => $mine[0]->location, 'more' => $mine->count() - 1], 'stock' => $mine->pluck('uuid')->all(), 'state' => $state,
            ];
        }), $total, $counts];
    }

    /**
     * Products at or below their reorder point in a warehouse, with what is already coming
     * and the simplest way to fill the gap.
     */
    public static function low(?string $warehouse = null, ?string $text = null): array
    {
        $company = session('company');
        $stock   = (new self())->query()->groupBy('i.product_uuid', 'i.warehouse_uuid')
            ->selectRaw('i.product_uuid, i.warehouse_uuid, sum(coalesce(i.quantity, 0)) as on_hand, sum(coalesce(i.reserved_quantity, 0)) as reserved, max(i.reorder_point) as row_point, max(i.max_quantity) as row_max, sum(' . (new self())->available . ') as available')->get();
        $set     = DB::table('pallet_product_warehouse_settings')->where('company_uuid', $company)->whereNull('deleted_at')->get()->keyBy(fn ($row) => "{$row->product_uuid}:{$row->warehouse_uuid}");
        $keys    = $stock->map(fn ($row) => "{$row->product_uuid}:{$row->warehouse_uuid}")->concat($set->keys())->unique();
        $held    = $stock->keyBy(fn ($row) => "{$row->product_uuid}:{$row->warehouse_uuid}");
        $never   = DB::table('pallet_products')->where('company_uuid', $company)->whereNull('deleted_at')->whereNotNull('reorder_point')->where(fn ($where) => $where->whereNull('status')->orWhereNotIn('status', ['archived', 'draft']))->whereNotIn('uuid', $keys->map(fn ($key) => explode(':', $key)[0])->unique())->pluck('uuid');
        $keys    = $keys->concat($never->map(fn ($id) => "{$id}:"));
        $goods   = DB::table('pallet_products as p')->leftJoin('vendors as s', 's.uuid', '=', 'p.supplier_uuid')->whereIn('p.uuid', $keys->map(fn ($key) => explode(':', $key)[0])->unique())->whereNull('p.deleted_at')->where(fn ($where) => $where->whereNull('p.status')->orWhere('p.status', '!=', 'archived'))->get(['p.uuid', 'p.public_id', 'p.name', 'p.sku', 'p.unit_cost', 'p.currency', 'p.reorder_point', 'p.reorder_quantity', 'p.max_quantity', 'p.supplier_uuid', 's.name as supplier', 's.public_id as supplier_id'])->keyBy('uuid');
        $houses  = DB::table('pallet_warehouses')->where('company_uuid', $company)->whereNull('deleted_at')->get(['uuid', 'public_id', 'name'])->keyBy('uuid');
        $point   = fn ($key) => [$id = explode(':', $key)[0], $set[$key]->reorder_point ?? (($held[$key]->row_point ?? 0) ?: null) ?? $goods[$id]->reorder_point ?? null][1];

        $short = $keys->filter(fn ($key) => isset($goods[explode(':', $key)[0]]) && ($point($key) ?? null) !== null && (int) $point($key) > 0 && (int) ($held[$key]->available ?? 0) <= (int) $point($key))->values();
        if ($short->isEmpty()) {
            return [];
        }
        $ids    = $short->map(fn ($key) => explode(':', $key)[0])->unique();
        $orders = DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->whereIn('i.product_uuid', $ids)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', Warehouses::INCOMING_PURCHASE)->where('o.is_incoming', true)->get(['i.product_uuid', 'o.warehouse_uuid', 'o.order_number as number', 'o.public_id as id', DB::raw('i.quantity - i.closed_short as quantity'), 'i.quantity_received'])->each(fn ($row) => $row->kind = 'purchase-order');
        $moves  = DB::table('pallet_stock_transfer_items as i')->join('pallet_stock_transfers as o', 'o.uuid', '=', 'i.stock_transfer_uuid')->whereIn('i.product_uuid', $ids)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', Warehouses::IN_TRANSIT)->get(['i.product_uuid', 'o.to_warehouse_uuid as warehouse_uuid', 'o.transfer_number as number', 'o.public_id as id', 'i.quantity', 'i.quantity_received'])->each(fn ($row) => $row->kind = 'transfer');
        $coming = $orders->concat($moves)->map(fn ($row) => ['kind' => $row->kind, 'id' => $row->id, 'number' => $row->number ?: $row->id, 'product' => $row->product_uuid, 'warehouse' => $row->warehouse_uuid, 'units' => max(0, (int) $row->quantity - (int) $row->quantity_received)])->where('units', '>', 0);

        return $short->map(function ($key) use ($held, $set, $goods, $houses, $point, $coming) {
            [$id, $place] = explode(':', $key);
            $product      = $goods[$id];
            $row          = $held[$key] ?? null;
            $need         = (int) $point($key);
            $free         = (int) ($row->available ?? 0);
            $max          = $set[$key]->max_quantity ?? ($row->row_max ?? null) ?? $product->max_quantity;
            $incoming     = $coming->filter(fn ($line) => $line['product'] === $id && (!$line['warehouse'] || !$place || $line['warehouse'] === $place));
            $units        = (int) $incoming->sum('units');
            $order        = max(0, $max !== null ? (int) $max - $free - $units : max($need - $free - $units, (int) ($set[$key]->reorder_quantity ?? $product->reorder_quantity ?? 0)));
            // another warehouse that stays above its own reorder point after giving what is short
            $giver = collect($held)->filter(fn ($other, $at) => $other->product_uuid === $id && $other->warehouse_uuid !== $place && isset($houses[$other->warehouse_uuid]) && (int) $other->available - (int) ($point($at) ?? 0) >= max(1, $need - $free))->sortByDesc('available')->first();

            return [
                'kind'          => 'low', 'uuid' => $key, 'public_id' => $product->public_id, 'product' => $product->name, 'product_id' => $product->public_id, 'product_uuid' => $id, 'sku' => $product->sku, 'currency' => $product->currency, 'cost' => $product->unit_cost !== null ? (float) $product->unit_cost : null,
                'warehouse'     => $houses[$place]->name ?? null, 'warehouse_uuid' => $place ?: null, 'warehouse_id' => $houses[$place]->public_id ?? null, 'on_hand' => (int) ($row->on_hand ?? 0), 'reserved' => (int) ($row->reserved ?? 0), 'available' => $free,
                'reorder_point' => $need, 'max' => $max !== null ? (int) $max : null, 'short' => $need - $free, 'incoming' => $units, 'order' => $order, 'coming' => $incoming->values()->all(),
                'supplier'      => $product->supplier_uuid ? ['uuid' => $product->supplier_uuid, 'id' => $product->supplier_id, 'name' => $product->supplier] : null,
                'suggestion'    => $units > 0 && $free + $units > $need ? 'covered' : ($giver ? 'transfer' : 'order'),
                'giver'         => $giver ? ['uuid' => $giver->warehouse_uuid, 'name' => $houses[$giver->warehouse_uuid]->name, 'available' => (int) $giver->available] : null,
            ];
        })->when($warehouse, fn ($rows) => $rows->filter(fn ($row) => in_array($warehouse, [$row['warehouse_uuid'], $row['warehouse_id']], true)))
            ->when(trim((string) $text), fn ($rows, $needle) => $rows->filter(fn ($row) => str_contains(mb_strtolower("{$row['product']} {$row['sku']} {$row['warehouse']}"), mb_strtolower($needle))))
            ->sortBy([fn ($a, $b) => $b['short'] <=> $a['short'], fn ($a, $b) => $a['product'] <=> $b['product']])->values()->all();
    }

    /** What the ledger cannot answer about a past date: its older rows kept no balance. */
    public static function gaps(): array
    {
        $rows = DB::table('pallet_stock_transactions')->where('company_uuid', session('company'))->whereNull('deleted_at')->whereNull('balance_after');
        $last = (clone $rows)->max(DB::raw('coalesce(transaction_created_at, created_at)'));
        $edge = DB::table('pallet_stock_transactions')->where('company_uuid', session('company'))->whereNull('deleted_at')->min(DB::raw('coalesce(transaction_created_at, created_at)'));

        return ['without_balance' => $rows->count(), 'until' => $last ? Carbon::parse($last)->toIso8601String() : null, 'first' => $edge ? Carbon::parse($edge)->toIso8601String() : null];
    }
}
