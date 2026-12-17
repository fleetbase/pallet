<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Models\Wave;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What happened at a warehouse: its stock ledger, the orders, transfers, waves and counts
 * that used it, changes to its structure and settings, and what people wrote about it.
 */
class WarehouseTimeline extends ProductTimeline
{
    public const KINDS = ['stock', 'orders', 'structure', 'settings', 'comments'];

    private const DOCUMENTS = [
        PurchaseOrder::class => ['pallet_purchase_orders', 'order_number', 'purchase-order', ['warehouse_uuid']],
        SalesOrder::class    => ['pallet_sales_orders', 'order_number', 'sales-order', ['warehouse_uuid']],
        StockTransfer::class => ['pallet_stock_transfers', 'transfer_number', 'transfer', ['from_warehouse_uuid', 'to_warehouse_uuid']],
        Wave::class          => ['pallet_waves', 'wave_number', 'wave', ['warehouse_uuid']],
        CycleCount::class    => ['pallet_cycle_counts', 'count_number', 'count', ['warehouse_uuid']],
        PickList::class      => ['pallet_pick_lists', 'pick_list_number', 'pick-list', ['warehouse_uuid']],
    ];

    /** The ledger of one warehouse. A row names it itself, or through its stock row. */
    public static function ledgerOf(Warehouse $warehouse): Builder
    {
        return DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_warehouses as w', fn ($join) => $join->whereRaw('w.uuid = coalesce(i.warehouse_uuid, t.destination_uuid)'))
            ->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.company_uuid', $warehouse->company_uuid)->whereNull('t.deleted_at')
            ->whereNotIn('t.transaction_type', self::GROUPS['holds'])
            ->whereRaw('coalesce(i.warehouse_uuid, t.destination_uuid) = ?', [$warehouse->uuid]);
    }

    /** Movements with the product each is about. */
    public static function movementsOf(Warehouse $warehouse, int $limit, int $offset = 0): Collection
    {
        $rows     = static::movements(static::ledgerOf($warehouse), $limit, $offset);
        $products = DB::table('pallet_stock_transactions as t')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->whereIn('t.public_id', $rows->pluck('id'))->get(['t.public_id as id', 'p.public_id as product_id', 'p.name', 'p.sku'])->keyBy('id');

        return $rows->map(fn ($row) => $row + ['product' => $products[$row['id']]->name ?? null, 'sku' => $products[$row['id']]->sku ?? null, 'product_id' => $products[$row['id']]->product_id ?? null]);
    }

    /** Everything, newest first, each with the `kind` the screen filters by. */
    public static function of(Warehouse $warehouse, int $limit = self::LIMIT): Collection
    {
        $at     = fn ($value) => Carbon::parse($value)->toIso8601String();
        $events = static::movementsOf($warehouse, $limit)->map(fn ($row) => ['kind' => 'stock'] + $row)->collect();

        foreach (self::DOCUMENTS as $class => [$table, $number, $link, $columns]) {
            $named = Schema::hasColumn($table, $number) ? "d.{$number}" : 'd.public_id';
            DB::table('pallet_audits as a')->join("{$table} as d", 'd.uuid', '=', 'a.auditable_uuid')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')
                ->where('a.auditable_type', $class)->where('a.company_uuid', $warehouse->company_uuid)->whereNull('a.deleted_at')
                ->where(function ($where) use ($columns, $warehouse) {
                    foreach ($columns as $column) {
                        $where->orWhere("d.{$column}", $warehouse->uuid);
                    }
                })
                ->orderByDesc('a.id')->limit($limit)
                ->get(['a.public_id as id', 'a.action', 'a.reason', 'a.meta', 'a.created_at as at', 'u.name as by', 'd.public_id as record', DB::raw("{$named} as number"), ...array_map(fn ($column) => "d.{$column}", $columns)])
                ->each(function ($row) use ($events, $link, $at, $warehouse) {
                    $other = $link !== 'transfer' ? null : ($row->from_warehouse_uuid === $warehouse->uuid ? $row->to_warehouse_uuid : $row->from_warehouse_uuid);
                    $events->push([
                        'kind'      => 'orders', 'id' => $row->id, 'action' => $row->action, 'reason' => $row->reason,
                        'reference' => $row->number ?: $row->record, 'link' => ['kind' => $link, 'id' => $row->record],
                        'other'     => $other, 'is_out' => $other && $row->from_warehouse_uuid === $warehouse->uuid,
                        'by'        => $row->by, 'at' => $at($row->at),
                    ]);
                });
        }

        static::structure($warehouse, $limit)->each(fn ($row) => $events->push($row));
        static::settings($warehouse, $limit)->each(fn ($row) => $events->push($row));

        DB::table('comments as c')->leftJoin('users as u', 'u.uuid', '=', 'c.author_uuid')->where('c.subject_uuid', $warehouse->uuid)->whereNull('c.deleted_at')->orderByDesc('c.id')->limit($limit)
            ->get(['c.public_id as id', 'c.content', 'c.created_at as at', 'u.name as by'])->each(fn ($row) => $events->push(['kind' => 'comments', 'id' => $row->id, 'content' => $row->content, 'by' => $row->by, 'at' => $at($row->at)]));

        $names = DB::table('pallet_warehouses')->whereIn('uuid', $events->pluck('other')->filter()->unique())->pluck('name', 'uuid');

        return $events->map(fn ($event) => isset($event['other']) ? ['other' => $names[$event['other']] ?? null] + $event : $event)->sortByDesc('at')->values();
    }

    /** Zones, locations and docks made, changed or taken away. Locations made together are one line. */
    private static function structure(Warehouse $warehouse, int $limit): Collection
    {
        $at     = fn ($value) => Carbon::parse($value)->toIso8601String();
        $events = collect();
        foreach ([['zone', 'pallet_warehouse_zones', 'code', 'name', WarehouseZone::class], ['dock', 'pallet_warehouse_docks', 'dock_number', 'direction', WarehouseDock::class]] as [$what, $table, $code, $name, $class]) {
            $by = Schema::hasColumn($table, 'created_by_uuid') ? 'x.created_by_uuid' : DB::raw('null');
            DB::table("{$table} as x")->leftJoin('users as u', 'u.uuid', '=', $by)->where('x.warehouse_uuid', $warehouse->uuid)->orderByDesc('x.id')->limit($limit)
                ->get(['x.uuid', "x.{$code} as code", "x.{$name} as name", 'x.capacity', 'x.created_at', 'x.deleted_at', 'u.name as by'])
                ->each(function ($row) use ($events, $what, $at) {
                    $events->push(['kind' => 'structure', 'id' => "{$what}-{$row->uuid}", 'event' => "{$what}_created", 'reference' => $row->code ?: $row->name, 'detail' => $row->name, 'capacity' => (float) $row->capacity, 'by' => $row->by, 'at' => $at($row->created_at)]);
                    if ($row->deleted_at) {
                        $events->push(['kind' => 'structure', 'id' => "{$what}-{$row->uuid}-gone", 'event' => "{$what}_removed", 'reference' => $row->code ?: $row->name, 'detail' => $row->name, 'by' => null, 'at' => $at($row->deleted_at)]);
                    }
                });
        }

        DB::table('pallet_bin_locations')->where('warehouse_uuid', $warehouse->uuid)->groupByRaw("date_format(created_at, '%Y-%m-%d %H:%i')")->orderByRaw('min(created_at) desc')->limit($limit)
            ->selectRaw('min(uuid) as uuid, count(*) as total, min(bin_number) as first, max(bin_number) as last, min(created_at) as at')->get()
            ->each(fn ($row) => $events->push(['kind' => 'structure', 'id' => "bins-{$row->uuid}", 'event' => 'locations_created', 'count' => (int) $row->total, 'reference' => $row->total > 1 ? "{$row->first} – {$row->last}" : $row->first, 'by' => null, 'at' => $at($row->at)]));

        DB::table('pallet_audits as a')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')->where('a.company_uuid', $warehouse->company_uuid)->whereIn('a.auditable_type', [BinLocation::class, WarehouseZone::class])->where('a.meta->warehouse_uuid', $warehouse->uuid)->whereNull('a.deleted_at')->orderByDesc('a.id')->limit($limit)
            ->get(['a.public_id as id', 'a.action', 'a.reason', 'a.meta', 'a.old_values', 'a.new_values', 'a.created_at as at', 'u.name as by'])
            ->each(function ($row) use ($events, $at) {
                $before = json_decode($row->old_values ?? 'null', true) ?: [];
                $after  = json_decode($row->new_values ?? 'null', true) ?: [];
                $meta   = json_decode($row->meta ?? 'null', true) ?: [];
                $events->push(['kind' => 'structure', 'id' => $row->id, 'action' => $row->action, 'reason' => $row->reason, 'reference' => $meta['location'] ?? $meta['zone'] ?? null, 'changes' => array_map(fn ($key) => ['field' => $key, 'from' => $before[$key] ?? null, 'to' => $after[$key] ?? null], array_keys($before + $after)), 'by' => $row->by, 'at' => $at($row->at)]);
            });

        if (Schema::hasTable('activity')) {
            $inside = [
                WarehouseZone::class => DB::table('pallet_warehouse_zones')->where('warehouse_uuid', $warehouse->uuid)->pluck('code', 'uuid'),
                BinLocation::class   => DB::table('pallet_bin_locations')->where('warehouse_uuid', $warehouse->uuid)->pluck('bin_number', 'uuid'),
                WarehouseDock::class => DB::table('pallet_warehouse_docks')->where('warehouse_uuid', $warehouse->uuid)->pluck('dock_number', 'uuid'),
            ];
            foreach ($inside as $class => $codes) {
                static::changed($class, $codes->keys(), $limit)->each(fn ($row) => $events->push(['kind' => 'structure', 'event' => 'changed', 'reference' => $codes[$row['subject']] ?? null] + $row));
            }
        }

        return $events;
    }

    private static function settings(Warehouse $warehouse, int $limit): Collection
    {
        $at      = fn ($value) => Carbon::parse($value)->toIso8601String();
        $events  = Schema::hasTable('activity') ? static::changed(Warehouse::class, collect([$warehouse->uuid]), $limit)->map(fn ($row) => ['kind' => 'settings', 'event' => 'edited'] + $row) : collect();
        $created = DB::table('users')->where('uuid', $warehouse->created_by_uuid)->value('name');

        DB::table('pallet_audits as a')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')->where('a.auditable_uuid', $warehouse->uuid)->whereNull('a.deleted_at')->orderByDesc('a.id')->limit($limit)
            ->get(['a.public_id as id', 'a.action', 'a.old_values', 'a.new_values', 'a.created_at as at', 'u.name as by'])
            ->each(function ($row) use ($events, $at) {
                $before = json_decode($row->old_values ?? 'null', true) ?: [];
                $after  = json_decode($row->new_values ?? 'null', true) ?: [];
                $events->push(['kind' => 'settings', 'id' => $row->id, 'action' => $row->action, 'by' => $row->by, 'at' => $at($row->at), 'changes' => array_map(fn ($key) => ['field' => $key, 'from' => $before[$key] ?? null, 'to' => $after[$key] ?? null], array_keys($before + $after))]);
            });

        return $events->push(['kind' => 'settings', 'id' => 'created', 'event' => 'created', 'reference' => $warehouse->public_id, 'changes' => [], 'by' => $created, 'at' => $at($warehouse->created_at)]);
    }

    /** Field changes the activity log kept for these records. */
    private static function changed(string $class, Collection $uuids, int $limit): Collection
    {
        if ($uuids->isEmpty()) {
            return collect();
        }

        return DB::table('activity as a')->leftJoin('users as u', 'u.uuid', '=', 'a.causer_id')->where('a.subject_type', $class)->where('a.event', 'updated')->whereIn('a.subject_id', $uuids)->orderByDesc('a.id')->limit($limit)
            ->get(['a.id', 'a.event', 'a.subject_id', 'a.properties', 'a.created_at as at', 'u.name as by'])
            ->map(fn ($row) => ['id' => "activity-{$row->id}", 'subject' => $row->subject_id, 'changes' => static::changes($row), 'by' => $row->by, 'at' => Carbon::parse($row->at)->toIso8601String()])
            ->filter(fn ($row) => $row['changes'])->values();
    }
}
