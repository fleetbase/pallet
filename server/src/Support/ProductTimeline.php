<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Models\Product;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What happened to a product. Its stock ledger by itself (the Stock tab), and the ledger
 * merged with field changes, orders, what other extensions did and comments (the Activity tab).
 * Both put a movement in the same group, so their counts agree.
 */
class ProductTimeline
{
    /** Which movements belong together. A type named nowhere here is an adjustment. */
    public const GROUPS = [
        'receipts'   => ['received'],
        'fulfilment' => ['fulfilled', 'fulfilled_reserved', 'shipped', 'picked'],
        'transfers'  => ['transferred', 'transfer_in', 'transfer_out', 'put_away', 'moved', 'relocated'],
        'holds'      => ['reserved', 'released'],
    ];

    public const LIMIT = 500;

    public static function group(string $type): string
    {
        foreach (self::GROUPS as $group => $types) {
            if (in_array($type, $types, true)) {
                return $group;
            }
        }

        return 'adjustments';
    }

    /** Keep the movements of one group; `in` and `out` are the older names the list still takes. */
    public static function only(Builder $query, ?string $group): Builder
    {
        $named = array_merge(...array_values(self::GROUPS));

        return match ($group) {
            'receipts', 'fulfilment', 'transfers', 'holds' => $query->whereIn('t.transaction_type', self::GROUPS[$group]),
            'adjustments', 'adjusted'                      => $query->whereNotIn('t.transaction_type', $named),
            'in'                                           => $query->where('t.quantity', '>', 0)->whereNotIn('t.transaction_type', self::GROUPS['holds']),
            'out'                                          => $query->where('t.quantity', '<', 0)->whereNotIn('t.transaction_type', self::GROUPS['holds']),
            default                                        => $query,
        };
    }

    public static function ledger(Product $product): Builder
    {
        return DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.company_uuid', $product->company_uuid)->where('t.product_uuid', $product->uuid)->whereNull('t.deleted_at');
    }

    /** Rows of the ledger as the screens show them, newest first. */
    public static function movements(Builder $query, int $limit, int $offset = 0): Collection
    {
        $rows = $query->orderByDesc(DB::raw('COALESCE(t.transaction_created_at, t.created_at)'))->orderByDesc('t.id')->offset($offset)->limit($limit)
            ->get(['t.public_id as id', 't.transaction_type as type', 't.quantity', 't.balance_after', 't.meta', 'w.name as warehouse', 'b.bin_number as location', DB::raw('COALESCE(i.lot_number, l.batch_number) as lot'), 'v.name as variant', 'u.name as by', DB::raw('COALESCE(t.transaction_created_at, t.created_at) as at')])
            ->each(fn ($row) => $row->meta = json_decode($row->meta ?? 'null', true) ?: []);
        $links = static::links($rows->pluck('meta'));

        return $rows->map(function ($row) use ($links) {
            $meta = $row->meta;
            $link = collect(array_keys(self::REFERENCES))->map(fn ($key) => isset($meta[$key]) ? $links->get("{$key}:{$meta[$key]}") : null)->filter()->first();

            return [
                'id'        => $row->id,
                'type'      => $row->type,
                'group'     => static::group($row->type),
                'sub'       => ($meta['source'] ?? null) === 'cycle_count' ? 'count' : ($meta['adjustment_type'] ?? null),
                'quantity'  => (int) $row->quantity,
                'balance'   => $row->balance_after !== null ? (int) $row->balance_after : null,
                'reference' => $link['number'] ?? $meta['reference_number'] ?? $meta['order_number'] ?? $meta['reference'] ?? null,
                'link'      => $link ? ['kind' => $link['kind'], 'id' => $link['id']] : null,
                'reason'    => ($meta['reason'] ?? null) === $row->type ? null : ($meta['reason'] ?? null),
                'warehouse' => $row->warehouse,
                'location'  => $row->location,
                'lot'       => $row->lot ?? ($meta['batch_number'] ?? $meta['lot_number'] ?? null),
                'variant'   => $row->variant,
                'by'        => $row->by,
                'at'        => Carbon::parse($row->at)->toIso8601String(),
            ];
        });
    }

    /** The document a ledger row can name in its meta: table, the column that holds its number, what it is. */
    protected const REFERENCES = [
        'purchase_order_uuid' => ['pallet_purchase_orders', 'order_number', 'purchase-order'],
        'sales_order_uuid'    => ['pallet_sales_orders', 'order_number', 'sales-order'],
        'transfer_uuid'       => ['pallet_stock_transfers', 'transfer_number', 'transfer'],
        'cycle_count_uuid'    => ['pallet_cycle_counts', 'count_number', 'count'],
    ];

    protected static function links(Collection $metas): Collection
    {
        $links = collect();
        foreach (self::REFERENCES as $key => [$table, $number, $kind]) {
            $uuids = $metas->pluck($key)->filter()->unique();
            if ($uuids->isEmpty() || !Schema::hasTable($table)) {
                continue;
            }
            $named = Schema::hasColumn($table, $number);
            DB::table($table)->whereIn('uuid', $uuids)->whereNull('deleted_at')->get()->each(fn ($row) => $links->put("{$key}:{$row->uuid}", ['kind' => $kind, 'id' => $row->public_id, 'number' => ($named ? $row->{$number} : null) ?: $row->public_id]));
        }

        return $links;
    }

    /** Everything that happened, newest first, each with the `group` the screen filters by. */
    public static function events(Product $product, int $limit = self::LIMIT): Collection
    {
        $events = static::movements(static::ledger($product), $limit)->map(fn ($row) => ['kind' => 'stock'] + $row)->collect();
        $at     = fn ($value) => Carbon::parse($value)->toIso8601String();

        if (Schema::hasTable('activity')) {
            $rows = DB::table('activity as a')->leftJoin('users as u', 'u.uuid', '=', 'a.causer_id')->where('a.subject_id', $product->uuid)->where('a.subject_type', Product::class)->orderByDesc('a.id')->limit($limit)
                ->get(['a.id', 'a.event', 'a.properties', 'a.created_at as at', 'u.name as by'])->each(fn ($row) => $row->changes = static::changes($row));
            $names = static::names($rows->pluck('changes')->flatten(1));
            $rows->reject(fn ($row) => $row->event === 'updated' && !$row->changes)->each(fn ($row) => $events->push([
                'kind'    => 'change', 'group' => 'changes', 'id' => "activity-{$row->id}", 'event' => $row->event, 'by' => $row->by, 'at' => $at($row->at),
                'changes' => $row->event === 'created' ? [] : array_map(fn ($change) => ['from' => $names[$change['from']] ?? $change['from'], 'to' => $names[$change['to']] ?? $change['to']] + $change, $row->changes),
            ]));
            $isLogged = $rows->contains('event', 'created');
        }
        if (empty($isLogged)) {
            $events->push(['kind' => 'change', 'group' => 'changes', 'id' => 'created', 'event' => 'created', 'changes' => [], 'by' => DB::table('users')->where('uuid', $product->created_by_uuid)->value('name'), 'at' => $at($product->created_at)]);
        }

        foreach (['sales-order' => ['pallet_sales_order_items', 'pallet_sales_orders', 'sales_order_uuid'], 'purchase-order' => ['pallet_purchase_order_items', 'pallet_purchase_orders', 'purchase_order_uuid']] as $kind => [$lines, $orders, $key]) {
            DB::table("{$lines} as i")->join("{$orders} as o", 'o.uuid', '=', "i.{$key}")->leftJoin('users as u', 'u.uuid', '=', 'o.created_by_uuid')->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')
                ->groupBy('o.public_id', 'o.order_number', 'o.status', 'o.created_at', 'u.name')->orderByDesc('o.created_at')->limit($limit)
                ->get(['o.public_id', 'o.order_number', 'o.status', DB::raw('SUM(i.quantity) as quantity'), 'o.created_at as at', 'u.name as by'])
                ->each(fn ($row) => $events->push(['kind' => 'order', 'group' => 'orders', 'id' => "order-{$row->public_id}", 'reference' => $row->order_number ?: $row->public_id, 'link' => ['kind' => $kind, 'id' => $row->public_id], 'order_type' => $kind === 'sales-order' ? 'sales' : 'purchase', 'status' => $row->status, 'quantity' => (int) $row->quantity, 'by' => $row->by, 'at' => $at($row->at)]));
        }

        DB::table('pallet_audits as a')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')->where('a.auditable_uuid', $product->uuid)->whereNull('a.deleted_at')->orderByDesc('a.id')->limit($limit)
            ->get(['a.public_id as id', 'a.action', 'a.reason', 'a.meta', 'a.created_at as at', 'u.name as by'])
            ->each(fn ($row) => $events->push(['kind' => 'record', 'group' => 'changes', 'id' => $row->id, 'action' => $row->action, 'reason' => $row->reason, 'changes' => data_get(json_decode($row->meta ?? 'null', true), 'changes', []), 'by' => $row->by, 'at' => $at($row->at)]));
        DB::table('comments as c')->leftJoin('users as u', 'u.uuid', '=', 'c.author_uuid')->where('c.subject_uuid', $product->uuid)->whereNull('c.deleted_at')->orderByDesc('c.id')->limit($limit)
            ->get(['c.public_id as id', 'c.content', 'c.created_at as at', 'u.name as by'])->each(fn ($row) => $events->push(['kind' => 'comment', 'group' => 'comments', 'id' => $row->id, 'content' => $row->content, 'by' => $row->by, 'at' => $at($row->at)]));
        Extensions::collect(Extensions::PRODUCT_TIMELINE, $product)->each(fn ($event) => $events->push(['at' => $at($event['at'])] + $event));

        return $events->sortByDesc(fn ($event) => Carbon::parse($event['at'])->timestamp)->values();
    }

    public static function count(Product $product): int
    {
        return static::events($product)->count();
    }

    /** @param array<string, mixed> $by kind, groups, person, query, from, to */
    public static function filter(Collection $events, array $by): Collection
    {
        $edge   = fn (string $value, bool $isEnd) => strlen($value) === 10 && $isEnd ? Carbon::parse($value)->endOfDay() : Carbon::parse($value);
        $groups = array_filter(explode(',', (string) ($by['groups'] ?? '')));
        $needle = mb_strtolower(trim((string) ($by['query'] ?? '')));

        return $events
            ->when($by['kind'] ?? null, fn ($list, $kind) => $list->filter(fn ($event) => $event['kind'] === $kind || ($kind === 'change' && $event['kind'] === 'record')))
            ->when($groups, fn ($list) => $list->filter(fn ($event) => in_array($event['group'], $groups, true)))
            ->when($by['person'] ?? null, fn ($list, $person) => $list->where('by', $person))
            ->when($by['from'] ?? null, fn ($list, $from) => $list->filter(fn ($event) => Carbon::parse($event['at'])->gte($edge($from, false))))
            ->when($by['to'] ?? null, fn ($list, $to) => $list->filter(fn ($event) => Carbon::parse($event['at'])->lte($edge($to, true))))
            ->when($needle !== '', fn ($list) => $list->filter(fn ($event) => str_contains(mb_strtolower(json_encode(array_diff_key($event, ['id' => 1, 'link' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $needle)))
            ->values();
    }

    /** @return array<int, array{field: string, from: mixed, to: mixed}> */
    protected static function changes(object $row): array
    {
        $properties = json_decode($row->properties ?? 'null', true) ?: [];
        $plain      = fn ($value) => is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : $value;

        return collect($properties['attributes'] ?? [])->reject(fn ($value, $field) => in_array($field, ['updated_at', 'created_at', 'slug', 'photo_url', 'storefront_product_uuid']))
            ->map(fn ($value, $field) => ['field' => $field, 'from' => $plain($properties['old'][$field] ?? null), 'to' => $plain($value)])
            ->filter(fn ($change) => $change['from'] !== $change['to'] && !($change['from'] === null && $change['to'] === ''))->values()->all();
    }

    /** Names for the category and supplier ids a change is written with. @return array<string, string> */
    protected static function names(Collection $changes): array
    {
        $uuids = fn (string $field) => $changes->where('field', $field)->flatMap(fn ($change) => [$change['from'], $change['to']])->filter()->unique()->values();

        return Category::whereIn('uuid', $uuids('category_uuid'))->pluck('name', 'uuid')->all()
            + DB::table('vendors')->whereIn('uuid', $uuids('supplier_uuid'))->pluck('name', 'uuid')->all();
    }

    /** A sheet with every cell quoted, and none that a spreadsheet would run as a formula. */
    public static function csv(array $head, iterable $rows, string $name)
    {
        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $head);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value, $row));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }
}
