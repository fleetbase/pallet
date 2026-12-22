<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Company;
use Fleetbase\Pallet\Models\CustomerTerm;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\Packing;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sales order as the list, the document and the PDF read it.
 *
 * Its status is worked out, never set by hand: draft, on_hold, to_allocate, backordered,
 * part_allocated, ready, picking, to_pack, packed, handed (waits for the driver), stuck (its shipment could not post), shipped,
 * out_for_delivery, delivered or cancelled. It comes from the lines, what is held for them,
 * and how far picking, packing and shipping are.
 */
class SalesDocument
{
    public const VIEWS = ['all', 'to_allocate', 'backordered', 'ready', 'picking', 'to_pack', 'packed', 'shipped', 'cancelled'];

    /** Stages of an order that left. */
    public const GONE = ['shipped', 'out_for_delivery', 'delivered'];

    /* ── Where orders are ───────────────────────────────────────────────── */

    /**
     * Every open order of the company with its stage, and what it was worked out from.
     *
     * @return array{entries: Collection<string, array>, stages: array<string, string>}
     */
    public static function state(): array
    {
        $entries = OrderAllocation::forCompany(session('company'))->keyBy('uuid');
        $lists   = PickList::withOnly([])->where('company_uuid', session('company'))->whereIn('sales_order_uuid', $entries->keys())->whereNotIn('status', ['cancelled', 'canceled', 'shipped'])->get(['uuid', 'sales_order_uuid', 'status'])->groupBy('sales_order_uuid');
        $far     = Fulfilment::progress($entries->map(fn ($entry) => (object) ['uuid' => $entry['uuid']])->values());
        $entries = $entries->map(function ($entry) use ($lists, $far) {
            $entry += ['far' => $far[$entry['uuid']] ?? []];

            return $entry + ['picked' => max(0, min($entry['outstanding'], (int) data_get($entry, 'far.picked', 0))), 'lists' => ($lists[$entry['uuid']] ?? collect())->pluck('status')->all()];
        });

        return ['entries' => $entries, 'stages' => $entries->map(fn ($entry) => self::stageOf($entry))->all()];
    }

    private static function stageOf(array $entry): string
    {
        $left = $entry['outstanding'];
        $open = array_diff($entry['lists'], Holds::CLOSED_LISTS);
        $far  = data_get($entry, 'far.stage');
        if (in_array($far, ['handed', 'stuck', 'packed', 'picking'], true)) {
            return $far;
        }

        return match (true) {
            $left > 0 && $entry['picked'] >= $left && !$open && $entry['lists'] && !array_diff($entry['lists'], ['packed'])   => 'packed',
            $far === 'to_pack' || ($left > 0 && $entry['picked'] >= $left)                                                    => 'to_pack',
            (bool) $open                                                                                                      => 'picking',
            $left > 0 && $entry['firm'] >= $left                                                                              => 'ready',
            $entry['firm'] > 0                                                                                                => 'part_allocated',
            $entry['short'] + $entry['lines']->sum('asked') > 0 && $entry['lines']->sum('free') === 0 && $entry['held'] === 0 => 'backordered',
            default                                                                                                           => 'to_allocate',
        };
    }

    /** @param ?array $far how far its shipment is, for an order that left (see Fulfilment::progress) */
    public static function stage(SalesOrder $order, array $state, ?array $far = null): string
    {
        return match (true) {
            $order->status === 'cancelled'                                                                               => 'cancelled',
            in_array($order->status, ['fulfilled', 'closed'], true) && ($far['stage'] ?? null) === 'delivered'           => 'delivered',
            in_array($order->status, ['fulfilled', 'closed'], true) && data_get($far, 'shipment.method') === 'own_fleet' => 'out_for_delivery',
            in_array($order->status, ['fulfilled', 'closed'], true)                                                      => 'shipped',
            $order->status === 'draft'                                                                                   => 'draft',
            $order->on_hold_at !== null                                                                                  => 'on_hold',
            default                                                                                                      => $state['stages'][$order->uuid] ?? 'to_allocate',
        };
    }

    /* ── The list ───────────────────────────────────────────────────────── */

    public static function rows()
    {
        $lines = DB::table('pallet_sales_order_items')->whereNull('deleted_at')->groupBy('sales_order_uuid')
            ->selectRaw('sales_order_uuid, count(*) as line_count, sum(quantity) as units, sum(quantity * coalesce(unit_price, 0)) as value, max(fulfilled_at) as shipped_at');

        return SalesOrder::without(['customer', 'warehouse', 'items.product', 'items.variant', 'items.warehouse', 'items.inventory'])
            ->leftJoinSub($lines, 'l', 'l.sales_order_uuid', '=', 'pallet_sales_orders.uuid')
            ->leftJoin('contacts as c', 'c.uuid', '=', 'pallet_sales_orders.customer_uuid')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'pallet_sales_orders.warehouse_uuid')
            ->where('pallet_sales_orders.company_uuid', session('company'))
            ->select(['pallet_sales_orders.*', 'c.name as customer_name', 'c.public_id as customer_id', 'w.name as warehouse_name', 'w.public_id as warehouse_id', 'l.shipped_at', DB::raw('coalesce(l.line_count, 0) as line_count'), DB::raw('coalesce(l.units, 0) as units'), DB::raw('coalesce(pallet_sales_orders.total, l.value, 0) as amount')]);
    }

    /** The saved views, as conditions. What an order's stage is, is in `$state`. */
    public static function view($query, ?string $view, array $state)
    {
        $o  = 'pallet_sales_orders';
        $in = fn (callable $is) => $query->whereIn("{$o}.uuid", $state['entries']->filter($is)->keys());
        $at = fn (string $stage) => $in(fn ($entry) => $state['stages'][$entry['uuid']] === $stage);
        if ($own = Extensions::get(Extensions::SALES_VIEWS, $view)) {
            return $own($query) ?? $query;
        }

        return match ($view) {
            'to_allocate'                 => $in(fn ($entry) => $state['stages'][$entry['uuid']] === 'to_allocate' || ($state['stages'][$entry['uuid']] === 'part_allocated' && $entry['lines']->sum('free') > 0)),
            'backordered'                 => $in(fn ($entry) => $entry['lines']->contains(fn ($line) => Backorders::isShort($entry, $line))),
            'ready', 'picking', 'to_pack' => $at($view),
            'packed'                      => $in(fn ($entry) => in_array($state['stages'][$entry['uuid']], ['packed', 'handed', 'stuck'], true)),
            'shipped'                     => $query->whereIn("{$o}.status", ['fulfilled', 'closed']),
            'cancelled'                   => $query->where("{$o}.status", 'cancelled'),
            default                       => $query,
        };
    }

    public static function filter($query, array $by)
    {
        $o = 'pallet_sales_orders';
        foreach (['warehouse' => 'warehouse_uuid', 'customer' => 'customer_uuid', 'delivery' => 'delivery_method'] as $key => $column) {
            if (!empty($by[$key])) {
                $by[$key] === 'none' ? $query->whereNull("{$o}.{$column}") : $query->whereIn("{$o}.{$column}", (array) $by[$key]);
            }
        }
        if (!empty($by['channel'])) {
            $query->where(fn ($where) => $where->where("{$o}.channel", $by['channel'])->when($by['channel'] === 'manual', fn ($any) => $any->orWhereNull("{$o}.channel")));
        }
        foreach (['ship' => "{$o}.expected_delivery_at", 'shipped' => 'l.shipped_at'] as $key => $column) {
            empty($by["{$key}_from"]) || $query->where($column, '>=', Carbon::parse($by["{$key}_from"])->startOfDay());
            empty($by["{$key}_to"]) || $query->where($column, '<=', Carbon::parse($by["{$key}_to"])->endOfDay());
        }
        if (!empty($by['carrier'])) {
            $query->whereExists(fn ($exists) => $exists->from('pallet_shipments as s')->whereColumn('s.sales_order_uuid', "{$o}.uuid")->whereNull('s.deleted_at')->where('s.status', '!=', 'cancelled')->where(fn ($any) => $by['carrier'] === 'own_fleet' ? $any->where('s.method', 'own_fleet') : $any->where('s.carrier', $by['carrier'])));
        }
        if (!empty($by['delivery_state'])) {
            self::deliveredAs($query, $by['delivery_state']);
        }
        if (!empty($by['packed_from']) || !empty($by['packed_to'])) {
            $query->whereExists(fn ($exists) => $exists->from('pallet_packings as k')->whereColumn('k.sales_order_uuid', "{$o}.uuid")->whereNull('k.deleted_at')->where('k.status', 'finished')
                ->when($by['packed_from'] ?? null, fn ($q, $day) => $q->where('k.finished_at', '>=', Carbon::parse($day)->startOfDay()))->when($by['packed_to'] ?? null, fn ($q, $day) => $q->where('k.finished_at', '<=', Carbon::parse($day)->endOfDay())));
        }
        empty($by['ids']) || $query->whereIn("{$o}.uuid", (array) $by['ids']);
        foreach (Extensions::all(Extensions::SALES_FILTERS) as $key => $apply) {
            empty($by[$key]) || $apply($query, (string) $by[$key]);
        }
        if (trim((string) ($by['query'] ?? '')) !== '') {
            $like = StockControl::like($by['query']);
            $query->where(fn ($where) => $where->where("{$o}.order_number", 'like', $like)->orWhere("{$o}.public_id", 'like', $like)->orWhere("{$o}.customer_reference_code", 'like', $like)->orWhere("{$o}.channel_reference", 'like', $like)->orWhere('c.name', 'like', $like)
                ->orWhereExists(fn ($exists) => $exists->from('pallet_sales_order_items as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->whereColumn('i.sales_order_uuid', "{$o}.uuid")->whereNull('i.deleted_at')->where(fn ($any) => $any->where('p.sku', 'like', $like)->orWhere('p.name', 'like', $like)->orWhere('p.barcode', 'like', $like))));
        }

        return $query;
    }

    /** Orders by how their delivery stands: none, delivered, failed, out_for_delivery or in_transit. */
    private static function deliveredAs($query, string $state): void
    {
        $sent = fn ($exists) => $exists->from('pallet_shipments as s')->whereColumn('s.sales_order_uuid', 'pallet_sales_orders.uuid')->whereNull('s.deleted_at')->where('s.status', '!=', 'cancelled');
        if ($state === 'none') {
            $query->whereNotExists($sent);

            return;
        }
        $open   = fn ($exists) => $sent($exists)->whereNull('s.delivered_at');
        $failed = fn ($exists) => Schema::hasTable('delivery_attempts') ? $open($exists)->whereIn('s.fleetops_order_uuid', DB::table('delivery_attempts')->whereNull('deleted_at')->select('order_uuid')) : $open($exists)->whereRaw('1 = 0');
        match ($state) {
            'delivered' => $query->whereExists($sent)->whereNotExists($open),
            'failed'    => $query->whereExists($failed),
            default     => $query->whereNotExists($failed)->whereExists(fn ($exists) => $open($exists)->where('s.method', $state === 'out_for_delivery' ? '=' : '!=', 'own_fleet')),
        };
    }

    /** What a manifest says of orders that are packed: who they go to, how, and their cartons. @param array $rows rows of the list */
    public static function manifest(array $rows): array
    {
        $orders = SalesOrder::withOnly(['customer', 'warehouse'])->whereIn('uuid', array_column($rows, 'uuid'))->get()->keyBy('uuid');
        $first  = $orders->first();
        $set    = (array) PalletSettings::get('purchasing.pdf', []);
        $name   = ['own_fleet' => 'Own fleet', 'carrier' => 'Carrier', 'pickup' => 'Collected by the customer'];
        $lines  = collect($rows)->filter(fn ($row) => isset($orders[$row['uuid']]))->map(fn ($row) => [
            'number'   => $row['number'], 'customer' => $row['customer']['name'] ?? '—', 'to' => Fulfilment::place($orders[$row['uuid']]->ship_to) ?: '—', 'ship_by' => $row['ship_by'] ? Carbon::parse($row['ship_by'])->format('M j') : '—',
            'delivery' => implode(' · ', array_filter([$name[$row['delivery']] ?? 'Not chosen', data_get($row, 'going.carrier'), data_get($row, 'going.service')])), 'cartons' => (int) data_get($row, 'going.cartons', 0), 'weight' => data_get($row, 'going.weight'),
            'from'     => $row['warehouse']['name'] ?? 'No warehouse',
        ]);

        return [
            'company' => ($set['company_name'] ?? null) ?: Company::where('uuid', session('company'))->value('name'), 'printed_on' => now()->format('M j, Y'), 'orders' => $lines->count(), 'cartons' => $lines->sum('cartons'), 'weight' => $lines->contains(fn ($line) => $line['weight'] === null) ? null : round($lines->sum('weight'), 2),
            'houses'  => $lines->groupBy('from')->map(fn ($same) => $same->values()->all())->all(), 'title' => $first && $orders->pluck('warehouse_uuid')->unique()->count() === 1 ? $first->warehouse?->name : null,
        ];
    }

    /** Where an order can come from: Pallet's own two, then what extensions add. */
    public static function channels(): array
    {
        return collect(['manual' => ['label' => 'Manual', 'icon' => 'pencil'], 'api' => ['label' => 'API', 'icon' => 'code']] + Extensions::all(Extensions::SALES_CHANNELS))->map(fn ($channel, $key) => ['key' => $key] + $channel)->values()->all();
    }

    public static function channel(SalesOrder $order): array
    {
        $key = $order->channel ?: 'manual';

        return (collect(self::channels())->firstWhere('key', $key) ?? ['key' => $key, 'label' => ucfirst(str_replace(['-', '_'], ' ', $key)), 'icon' => 'plug']) + ['reference' => $order->channel_reference];
    }

    /** Units still held for orders that are over, by order: the hold should have gone with the order. */
    public static function staleHolds(Collection $orders): Collection
    {
        return InventoryReservation::withOnly([])->whereIn('sales_order_uuid', $orders)->where('status', 'active')->get(['uuid', 'public_id', 'number', 'sales_order_uuid', 'quantity'])->groupBy('sales_order_uuid')->map(fn ($holds) => ['units' => (int) $holds->sum('quantity'), 'holds' => $holds->pluck('uuid')->all(), 'number' => $holds->first()->number ?: $holds->first()->public_id]);
    }

    /** Rows of the list. */
    public static function listed(Collection $orders, array $state): array
    {
        $over   = self::staleHolds($orders->whereIn('status', SalesOrder::ENDED)->pluck('uuid'));
        $closed = SalesOrderItem::withOnly([])->whereIn('sales_order_uuid', $orders->pluck('uuid'))->whereNotNull('meta')->get(['sales_order_uuid', 'meta'])->groupBy('sales_order_uuid')->map(fn ($items) => (int) $items->sum(fn ($item) => OrderAllocation::closed($item)));

        $far    = self::far($orders);

        return $orders->map(function ($order) use ($state, $over, $closed, $far) {
            $stage = self::stage($order, $state, $far[$order->uuid] ?? null);
            $entry = $state['entries'][$order->uuid] ?? null;
            $lines = $entry['lines'] ?? collect();
            $need  = $entry ? $entry['outstanding'] - $entry['firm'] : 0;
            $can   = $entry ? min($need, $entry['held'] - $entry['firm'] + (int) $lines->sum('free')) : 0;

            return [
                'uuid'       => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $stage, 'short' => $entry ? (int) $lines->sum('short') + (int) $lines->sum('asked') : 0, 'hold_reason' => $order->hold_reason,
                'channel'    => self::channel($order), 'customer' => $order->customer_uuid ? ['uuid' => $order->customer_uuid, 'id' => $order->customer_id, 'name' => $order->customer_name] : null, 'warehouse' => $order->warehouse_uuid ? ['uuid' => $order->warehouse_uuid, 'id' => $order->warehouse_id, 'name' => $order->warehouse_name] : null,
                'lines'      => (int) $order->line_count, 'units' => (int) $order->units - ($stage === 'cancelled' ? 0 : (int) ($closed[$order->uuid] ?? 0)), 'total' => (float) $order->amount, 'currency' => $order->currency ?: PalletSettings::currency(), 'ship_by' => self::day($order->expected_delivery_at), 'is_late' => self::isLate($order, $stage),
                'created_at' => $order->created_at?->toIso8601String(), 'rule' => $order->allocation_rule ?: 'fefo', 'delivery' => $order->delivery_method, 'priority' => $order->priority ?: 'normal', 'free_now' => $can, 'need' => $need, 'shipped_at' => $order->shipped_at ? Carbon::parse($order->shipped_at)->format('Y-m-d') : null, 'shipped' => $entry ? (int) $lines->sum('fulfilled') : null,
                'going'      => $far[$order->uuid]['going'] ?? null, 'stale_hold' => $over[$order->uuid] ?? null, 'next' => self::next($order, $stage, $entry, $over[$order->uuid] ?? null), 'ext' => (object) Extensions::keyed(Extensions::SALES_ROWS, $order),
            ];
        })->values()->all();
    }

    /**
     * How far orders are past picking, with what their cartons and their last shipment say as
     * `going`: cartons, weight, packed, carrier, tracking, eta, delivered and proof.
     */
    public static function far(Collection $orders): Collection
    {
        $orders = $orders->reject(fn ($order) => in_array($order->status, ['draft', 'cancelled'], true));
        $ids    = $orders->pluck('uuid')->all();
        if (!$ids) {
            return collect();
        }
        $boxes = Package::whereIn('sales_order_uuid', $ids)->whereIn('status', ['closed', 'open'])->get(['uuid', 'sales_order_uuid', 'shipment_uuid', 'weight'])->groupBy('sales_order_uuid');
        $packs = Packing::whereIn('sales_order_uuid', $ids)->where('status', 'finished')->orderBy('id')->get()->keyBy('sales_order_uuid');
        $ships = Shipment::whereIn('sales_order_uuid', $ids)->where('status', '!=', 'cancelled')->orderBy('id')->get()->keyBy('sales_order_uuid');
        $fleet = self::fleet($ships->pluck('fleetops_order_uuid')->filter()->values()->all());

        return Fulfilment::progress($orders)->map(function ($far, $uuid) use ($boxes, $packs, $ships, $fleet) {
            $mine = $boxes[$uuid] ?? collect();
            $pack = $packs[$uuid] ?? null;
            $ship = $ships[$uuid] ?? null;
            $by   = $ship ? $fleet[$ship->fleetops_order_uuid] ?? null : null;

            return $far + ['going' => !$mine->isNotEmpty() && !$pack && !$ship ? null : [
                'cartons'  => $mine->count(), 'weight' => $mine->isEmpty() || $mine->contains(fn ($box) => $box->weight === null) ? null : round((float) $mine->sum('weight'), 3), 'packed_at' => StockControl::at($pack?->finished_at), 'packed_by' => StockControl::person($pack?->finished_by_uuid)['name'] ?? null,
                'shipment' => $ship ? ['id' => $ship->public_id, 'number' => $ship->number, 'status' => $ship->status, 'method' => $ship->method] : null, 'carrier' => $ship?->carrier, 'service' => $ship?->service, 'posted_at' => StockControl::at($ship?->posted_at), 'delivered_at' => StockControl::at($ship?->delivered_at), 'eta' => StockControl::at($ship?->expected_at ?? $ship?->window_end) ?? ($by['eta'] ?? null),
                'tracking' => $ship?->tracking_number ?? ($by['id'] ?? null), 'tracking_url' => $ship?->tracking_url, 'fleet' => $by ? ['id' => $by['id'], 'failed_at' => $by['failed_at']] : null, 'proof' => $by['proof'] ?? null,
            ]];
        });
    }

    /** What Fleet-Ops knows of the orders it delivers for Pallet: proof, and a failed attempt nobody has made good yet. */
    private static function fleet(array $uuids): array
    {
        if (!$uuids || !Delivery::isOn()) {
            return [];
        }
        $orders = \Fleetbase\FleetOps\Models\Order::withOnly([])->whereIn('uuid', $uuids)->get();
        $proofs = DB::table('proofs')->whereIn('order_uuid', $uuids)->whereNull('deleted_at')->orderBy('id')->get(['order_uuid', 'file_uuid'])->keyBy('order_uuid');
        $failed = Schema::hasTable('delivery_attempts') ? DB::table('delivery_attempts')->whereIn('order_uuid', $uuids)->whereNull('deleted_at')->orderBy('id')->get(['order_uuid', 'occurred_at'])->keyBy('order_uuid') : collect();

        return $orders->mapWithKeys(fn ($order) => [$order->uuid => [
            'id'        => $order->public_id, 'eta' => StockControl::at($order->time_window_end ?? $order->scheduled_at), 'proof' => isset($proofs[$order->uuid]) ? ($order->pod_method ?: 'proof') : null,
            'failed_at' => $order->status !== 'completed' && isset($failed[$order->uuid]) ? StockControl::at($failed[$order->uuid]->occurred_at) : null,
        ]])->all();
    }

    private static function day($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d') : null;
    }

    private static function isLate(SalesOrder $order, string $stage): bool
    {
        return $order->expected_delivery_at && !in_array($stage, [...self::GONE, 'cancelled', 'draft'], true) && Carbon::parse($order->expected_delivery_at)->startOfDay()->lt(now()->startOfDay());
    }

    /** The one action that moves an order on, as a name the screens word. */
    public static function next(SalesOrder $order, string $stage, ?array $entry, ?array $over = null): array
    {
        $lines     = $entry['lines'] ?? collect();
        $short     = $entry ? $lines->filter(fn ($line) => Backorders::isShort($entry, $line)) : collect();
        $undecided = $short->filter(fn ($line) => $line['asked'] === 0 && !data_get($line['decision'], 'kind'));
        $moving    = $lines->first(fn ($line) => data_get($line['decision'], 'transfer.number') && ($line['moving'] > 0 || $line['elsewhere'] > 0));
        $wait      = ['units' => (int) $short->sum('short'), 'po' => data_get($short->first(fn ($line) => $line['cover']), 'cover.0.order'), 'eta' => self::day(data_get($short->first(fn ($line) => $line['cover']), 'cover.0.expected'))];

        return match (true) {
            $over && $over['units'] > 0                                                                                          => ['do' => 'release_hold', 'units' => $over['units']],
            $stage === 'draft'                                                                                                   => ['do' => 'place'],
            $stage === 'on_hold'                                                                                                 => ['do' => 'resume'],
            $moving && ($stage === 'ready' || ($stage === 'to_allocate' && $lines->sum('free') === 0))                           => ['do' => 'await_transfer', 'units' => $moving['moving'] ?: $moving['elsewhere'], 'number' => data_get($moving['decision'], 'transfer.number'), 'id' => data_get($moving['decision'], 'transfer.id')],
            $stage === 'to_allocate'                                                                                             => ['do' => 'allocate', 'units' => $lines->sum('can_ship')],
            $undecided->isNotEmpty() && ($stage === 'backordered' || $stage === 'part_allocated')                                => ['do' => 'decide', 'item' => $undecided->first()['item_uuid'], 'units' => (int) $undecided->sum('short'), 'can_pick' => $stage === 'part_allocated'],
            $stage === 'backordered' && $lines->sum('asked') > 0                                                                 => ['do' => 'await_customer', 'units' => (int) $lines->sum('asked')],
            $stage === 'backordered'                                                                                             => ['do' => 'await_stock'] + $wait,
            $stage === 'part_allocated' && (!$order->allow_partial || data_get($short->first(), 'decision.kind') === 'complete') => ['do' => 'await_stock'] + $wait,
            $stage === 'part_allocated'                                                                                          => ['do' => 'pick', 'units' => $entry['firm']],
            $stage === 'ready'                                                                                                   => ['do' => $lines->sum('elsewhere') > 0 ? 'transfer' : 'wave', 'units' => $lines->sum('elsewhere') ?: $entry['firm']],
            $stage === 'picking'                                                                                                 => ['do' => 'pick', 'units' => $entry['outstanding'] - $entry['picked']],
            $stage === 'to_pack'                                                                                                 => ['do' => 'pack'],
            $stage === 'packed'                                                                                                  => ['do' => 'ship'],
            $stage === 'stuck'                                                                                                   => ['do' => 'settle'],
            $stage === 'handed', $stage === 'shipped', $stage === 'out_for_delivery'                                             => ['do' => 'track'],
            $stage === 'delivered'                                                                                               => ['do' => 'return'],
            default                                                                                                              => ['do' => null],
        };
    }

    /* ── The document ───────────────────────────────────────────────────── */

    public static function show(SalesOrder $order): array
    {
        Backorders::expire();
        $order  = SalesOrder::with(['items.product', 'items.variant', 'customer', 'warehouse'])->whereKey($order->getKey())->firstOrFail();
        $state  = self::state();
        $far    = self::far(collect([$order]))[$order->uuid] ?? [];
        $stage  = self::stage($order, $state, $far);
        $entry  = $state['entries'][$order->uuid] ?? null;
        $items  = $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $holds  = InventoryReservation::with(['inventory.binLocation', 'inventory.batch', 'warehouse', 'pickList'])->where('sales_order_uuid', $order->uuid)->where('status', 'active')->orderBy('id')->get();
        $share  = OrderAllocation::share($items, $holds);
        $pick   = Selling::picked($order);
        $lines  = $items->map(fn ($item) => self::lineOf($item, $order, collect($entry['lines'] ?? [])->firstWhere('item_uuid', $item->uuid), $share[$item->uuid], (int) $pick[$item->uuid]));
        $total  = Selling::totalsOf($order);
        $over   = in_array($order->status, SalesOrder::ENDED, true) ? self::staleHolds(collect([$order->uuid]))[$order->uuid] ?? null : null;
        $terms  = Selling::terms($order->customer_uuid);
        $units  = ['ordered' => (int) $lines->sum('ordered'), 'allocated' => (int) $lines->sum('allocated'), 'reserved' => (int) $lines->sum('reserved'), 'picked' => (int) $lines->sum('picked'), 'shipped' => (int) $lines->sum('shipped'), 'cancelled' => (int) $lines->sum('cancelled'), 'short' => (int) $lines->sum('short'), 'outstanding' => (int) $lines->sum('outstanding'), 'free' => (int) $lines->sum('free'), 'to_transfer' => (int) $holds->filter(fn ($hold) => self::needsTransfer($hold, $order))->sum('quantity')];
        $ledger = SalesTimeline::ledger($order);
        $events = SalesTimeline::events($order);
        $isOpen = in_array($order->status, OrderAllocation::OPEN, true);
        $ask    = SalesApprovals::waiting($order);
        $ships  = Shipment::where('sales_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->orderByDesc('id')->get();

        return [
            'uuid'       => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $stage, 'raw_status' => $order->status, 'is_late' => self::isLate($order, $stage), 'channel' => self::channel($order), 'is_part_cancelled' => $order->status !== 'cancelled' && $units['cancelled'] > 0,
            'customer'   => $order->customer ? ['uuid' => $order->customer->uuid, 'id' => $order->customer->public_id, 'name' => $order->customer->name, 'email' => $order->customer->email, 'phone' => $order->customer->phone] : null, 'contact' => Backorders::contact($order), 'own_contact' => $order->contact, 'ship_to' => $order->ship_to, 'bill_to' => $order->bill_to,
            'warehouse'  => $order->warehouse ? ['uuid' => $order->warehouse->uuid, 'id' => $order->warehouse->public_id, 'name' => $order->warehouse->name] : null, 'customer_po' => $order->customer_reference_code, 'price_list' => $order->price_list, 'delivery_method' => $order->delivery_method, 'priority' => $order->priority ?: 'normal',
            'ship_by'    => self::day($order->expected_delivery_at), 'allocation_rule' => $order->allocation_rule ?: 'fefo', 'min_shelf_days' => $order->min_shelf_days, 'shelf_days' => OrderAllocation::shelfDays($order), 'customer_days' => $terms?->min_shelf_days, 'allow_partial' => (bool) $order->allow_partial, 'short_rule' => $order->short_rule,
            'currency'   => $order->currency ?: PalletSettings::currency(), 'shipping' => (int) $order->shipping, 'totals' => $total, 'customer_note' => $order->customer_note, 'internal_note' => $order->internal_note ?: $order->comments,
            'created_at' => $order->created_at?->toIso8601String(), 'created_by' => StockControl::person($order->created_by_uuid)['name'] ?? null, 'placed_at' => ($order->placed_at ?? ($order->status === 'draft' ? null : $order->created_at))?->toIso8601String(), 'read_at' => $order->updated_at?->toIso8601String(),
            'on_hold'    => $order->on_hold_at ? ['at' => $order->on_hold_at->toIso8601String(), 'reason' => $order->hold_reason, 'by' => StockControl::person($order->held_by_uuid)['name'] ?? null] : null, 'confirmed_at' => $order->confirmed_at?->toIso8601String(), 'confirmed_to' => $order->confirmed_to,
            'closed'     => data_get($order->meta, 'closed_at') ? ['reason' => data_get($order->meta, 'closed_reason'), 'at' => data_get($order->meta, 'closed_at')] : null, 'shipped_at' => StockControl::at($items->max('fulfilled_at')),
            'units'      => $units, 'lines' => $lines->all(), 'holds' => $holds->map(fn ($hold) => self::holdOf($hold, $order, $share))->values()->all(), 'ledger' => $ledger->all(), 'stale_hold' => $over, 'put_backs' => array_values((array) $order->put_backs),
            'released'   => InventoryReservation::with(['inventory.binLocation', 'inventory.batch', 'inventory.product', 'warehouse'])->where('sales_order_uuid', $order->uuid)->where('status', 'released')->orderByDesc('released_at')->limit(50)->get()->map(fn ($hold) => ['number' => $hold->number, 'product' => $hold->inventory?->product?->name, 'lot' => StockControl::lot($hold->inventory), 'location' => $hold->inventory?->binLocation?->bin_number, 'warehouse' => $hold->warehouse?->name, 'units' => (int) $hold->quantity, 'at' => StockControl::at($hold->released_at), 'by' => StockControl::person($hold->released_by_uuid)['name'] ?? null, 'reason' => $hold->release_reason])->all(),
            'next'       => self::next($order, $stage, $entry, $over), 'steps' => self::steps($order, $stage, $units, $items, $far), 'problems' => $order->status === 'draft' ? Selling::problems($order) : [], 'credit' => Selling::credit($order->customer_uuid, $total['total'], $order->currency, $order->uuid), 'credit_state' => $order->credit_state, 'approval' => SalesApprovals::shown($ask),
            'going'      => $far['going'] ?? null, 'shipments' => $ships->map(fn ($ship) => Shipping::show($ship))->all(), 'picked_on' => self::pickedOn($order),
            'locked'     => Selling::locked($order), 'counts' => ['lines' => $items->count(), 'holds' => $holds->count(), 'movements' => $ledger->count(), 'shipments' => $ships->count(), 'returns' => SalesReturn::where('sales_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->count(), 'activity' => count($events)],
            'can'        => [
                'edit' => Selling::editRefusal($order) ?? true, 'allocate' => Access::refusal('allocate sales-order') ?? OrderAllocation::refusal($order) ?? true, 'cancel' => SalesCancelling::refusal($order) ?? Access::refusal('cancel sales-order') ?? true, 'approve' => Access::refusal('approve sales-order') ?? true, 'hold' => $isOpen && !$order->on_hold_at, 'delete' => $order->status === 'draft',
            ],
            'ext'        => (object) Extensions::keyed(Extensions::SALES_DOCUMENT, $order),
        ];
    }

    private static function needsTransfer(InventoryReservation $hold, SalesOrder $order): bool
    {
        return $hold->warehouse_uuid !== $order->warehouse_uuid && data_get($hold->meta, 'ships_from') !== 'there' && !data_get($hold->meta, 'transfer_uuid');
    }

    private static function lineOf(SalesOrderItem $item, SalesOrder $order, ?array $entry, array $share, int $picked): array
    {
        $holds = collect($share['holds']);
        $short = (int) ($entry['short'] ?? 0);
        $asked = (int) ($entry['asked'] ?? 0);
        $firm  = (int) ($entry['firm'] ?? 0);
        $left  = $order->status === 'cancelled' ? 0 : OrderAllocation::outstanding($item);
        $cover = $entry['cover'][0] ?? null;

        return Selling::line($item) + [
            'id'        => $item->public_id, 'product_id' => $item->product?->public_id, 'photo' => $item->product?->photo_url, 'unit' => $item->unit_of_measure ?: $item->product?->uom, 'net' => Selling::net(Selling::line($item)),
            'ordered'   => (int) $item->quantity - OrderAllocation::closed($item), 'was' => (int) $item->quantity, 'allocated' => $firm, 'reserved' => (int) ($entry['held'] ?? 0) - $firm, 'picked' => $picked, 'shipped' => (int) $item->quantity_fulfilled, 'cancelled' => OrderAllocation::closed($item), 'outstanding' => $left, 'free' => (int) ($entry['free'] ?? 0), 'moving' => (int) ($entry['moving'] ?? 0), 'short' => $short, 'asked' => $asked, 'is_short' => $asked > 0 || ($short > 0 && ((int) ($entry['free'] ?? 0) === 0 || $firm > 0)),
            'held_in'   => $holds->map(fn ($hold) => $hold->warehouse_uuid !== $order->warehouse_uuid ? $hold->warehouse?->name : ($hold->inventory?->binLocation?->bin_number ?? $hold->warehouse?->name))->filter()->unique()->values()->all(), 'cover' => $cover ? ['order' => $cover['order'], 'id' => $cover['id'], 'units' => $cover['quantity'], 'expected' => self::day($cover['expected'])] : null, 'decision' => Backorders::shown($item->decision),
            'state'     => match (true) {
                $order->status === 'draft'                                     => 'draft',
                $left === 0 && (int) $item->quantity_fulfilled > 0             => 'shipped',
                $left === 0                                                    => 'cancelled',
                $asked > 0                                                     => 'asked',
                $picked >= $left                                               => 'picked',
                $firm >= $left                                                 => 'allocated',
                (int) ($entry['moving'] ?? 0) > 0                              => 'in_transfer',
                $short > 0 && $firm > 0                                        => 'part',
                $short > 0 && (int) ($entry['free'] ?? 0) === 0                => 'short',
                default                                                        => 'to_allocate',
            },
        ];
    }

    private static function holdOf(InventoryReservation $hold, SalesOrder $order, array $share): array
    {
        $row = $hold->inventory;

        return [
            'uuid'     => $hold->uuid, 'public_id' => $hold->public_id, 'number' => $hold->number ?: $hold->public_id, 'line' => collect($share)->search(fn ($part) => collect($part['holds'])->contains('uuid', $hold->uuid)) ?: null, 'lot' => StockControl::lot($row), 'location' => $row?->binLocation?->bin_number, 'warehouse' => $hold->warehouse?->name,
            'expires'  => self::day($row?->expiry_date_at), 'received' => self::day($row?->received_at), 'units' => (int) $hold->quantity, 'type' => OrderAllocation::isSoft($hold) ? 'soft' : 'hard', 'until' => StockControl::at($hold->expires_at), 'at' => StockControl::at($hold->created_at), 'on_hand' => (int) $row?->quantity, 'is_elsewhere' => $hold->warehouse_uuid !== $order->warehouse_uuid, 'pick_list' => $hold->pickList?->pick_list_number,
            'state'    => match (true) {
                self::needsTransfer($hold, $order)                         => 'transfer_needed',
                (bool) data_get($hold->meta, 'transfer_uuid')              => 'transfer_planned',
                $hold->warehouse_uuid !== $order->warehouse_uuid           => 'ships_from_there',
                (bool) $hold->pick_list_uuid                               => 'on_list',
                default                                                    => 'held',
            },
        ];
    }

    /** The pick lists an order was picked on: who, when and in which wave. */
    private static function pickedOn(SalesOrder $order): array
    {
        $ids = Fulfilment::pickedLines([$order->uuid])->pluck('list_uuid')->unique()->all();

        return PickList::withOnly(['wave'])->whereIn('uuid', $ids)->orderBy('id')->get()->map(fn ($list) => ['id' => $list->public_id, 'number' => $list->pick_list_number, 'status' => $list->status, 'at' => StockControl::at($list->completed_at), 'by' => StockControl::person($list->assigned_to_uuid)['name'] ?? null, 'wave' => $list->wave ? ['id' => $list->wave->public_id, 'number' => $list->wave->wave_number] : null])->values()->all();
    }

    /** The steps across the top: done, current or still to come, with when. */
    private static function steps(SalesOrder $order, string $stage, array $units, Collection $items, array $far): array
    {
        $last = $stage === 'cancelled' ? 0 : ['draft' => 0, 'to_allocate' => 1, 'backordered' => 1, 'part_allocated' => 1, 'ready' => 2, 'picking' => 2, 'to_pack' => 3, 'packed' => 4, 'handed' => 4, 'stuck' => 4, 'shipped' => 5, 'out_for_delivery' => 5, 'delivered' => 6][$stage] ?? ($units['allocated'] >= $units['outstanding'] && $units['outstanding'] > 0 ? 2 : 1);
        $at   = [StockControl::at($order->placed_at ?? $order->created_at), null, null, data_get($far, 'going.packed_at'), StockControl::at($items->max('fulfilled_at')), data_get($far, 'going.delivered_at')];
        $list = [
            ['key' => 'created', 'units' => null], ['key' => 'allocated', 'units' => $units['allocated'] + $units['shipped']], ['key' => 'picked', 'units' => $units['picked'] + $units['shipped']], ['key' => 'packed', 'units' => null], ['key' => 'shipped', 'units' => $units['shipped']], ['key' => 'delivered', 'units' => null],
        ];

        return array_map(fn ($step, $index) => $step + ['of' => $units['ordered'], 'at' => $at[$index], 'state' => $index < $last || ($index === 0 && $order->status !== 'draft') ? 'done' : ($index === $last ? 'current' : 'next')], $list, array_keys($list));
    }

    /* ── What the form needs ────────────────────────────────────────────── */

    /**
     * What can be had of each product: free at a warehouse after older orders, elsewhere, and on its way.
     *
     * @param array<int, array{product_uuid: string, variant_uuid: ?string}> $of
     *
     * @return array<string, array> by `product|variant`
     */
    public static function availability(array $of, ?string $warehouse, ?string $except = null): array
    {
        $products = array_values(array_unique(array_filter(array_column($of, 'product_uuid'))));
        $stock    = Inventory::withOnly([])->where('company_uuid', session('company'))->whereIn('product_uuid', $products)->whereIn('status', StockControl::USABLE)->tap(fn ($where) => Locations::allowing($where, 'picking'))->selectRaw('product_uuid, variant_uuid, warehouse_uuid, sum(available_quantity) as free')->groupBy('product_uuid', 'variant_uuid', 'warehouse_uuid')->toBase()->get();
        $names    = Warehouse::withOnly([])->where('company_uuid', session('company'))->pluck('name', 'uuid');
        $taken    = [];
        foreach (OrderAllocation::forCompany(session('company')) as $entry) {
            foreach ($entry['uuid'] === $except ? [] : $entry['lines'] as $line) {
                $key         = "{$line['product_uuid']}|{$line['variant_uuid']}|{$line['warehouse_uuid']}";
                $taken[$key] = ($taken[$key] ?? 0) + $line['free'];
            }
        }
        $coming = OrderAllocation::incoming(session('company'));

        return collect($of)->mapWithKeys(function ($one) use ($stock, $names, $taken, $coming, $warehouse) {
            $key  = ($one['product_uuid'] ?? '') . '|' . ($one['variant_uuid'] ?? '');
            $rows = $stock->filter(fn ($row) => "{$row->product_uuid}|{$row->variant_uuid}" === $key)->map(fn ($row) => ['uuid' => $row->warehouse_uuid, 'name' => $names[$row->warehouse_uuid] ?? null, 'free' => max(0, (int) $row->free - ($taken["{$key}|{$row->warehouse_uuid}"] ?? 0))]);

            return [$key => [
                'free'     => (int) ($rows->firstWhere('uuid', $warehouse)['free'] ?? 0), 'elsewhere' => $rows->filter(fn ($row) => $row['uuid'] !== $warehouse && $row['free'] > 0 && $row['name'])->sortByDesc('free')->values()->all(),
                'incoming' => array_map(fn ($po) => ['order' => $po['order'], 'id' => $po['id'], 'units' => $po['quantity'], 'expected' => self::day($po['expected'])], array_slice($coming[$key] ?? [], 0, 3)),
            ]];
        })->all();
    }

    /** Products as a line takes them; one with variants comes as each of them. */
    public static function products(Collection $products, ?string $warehouse, ?string $list): array
    {
        $rows = $products->flatMap(fn ($product) => ($product->variants->isEmpty() ? collect([null]) : $product->variants->prepend(null))->map(fn ($variant) => [$product, $variant]));
        $have = self::availability($rows->map(fn ($row) => ['product_uuid' => $row[0]->uuid, 'variant_uuid' => $row[1]?->uuid])->all(), $warehouse);

        return $rows->map(function ($row) use ($have, $list) {
            [$product, $variant] = $row;

            return ['product_uuid' => $product->uuid, 'variant_uuid' => $variant?->uuid, 'name' => trim($product->name . ($variant ? " · {$variant->name}" : '')), 'sku' => $variant?->sku ?: $product->sku, 'photo' => $product->photo_url, 'unit' => $product->uom, 'unit_price' => Selling::price($product, $variant, $list), 'is_base' => !$variant && $product->variants->isNotEmpty()] + $have["{$product->uuid}|{$variant?->uuid}"];
        })->reject(fn ($row) => $row['is_base'] && $row['free'] === 0 && !$row['elsewhere'])->values()->all();
    }

    /** A customer as the picker shows them, with what is agreed and where they can be shipped to. */
    public static function customer($contact, ?CustomerTerm $terms = null): array
    {
        $places = DB::table('places')->whereNull('deleted_at')->where(fn ($where) => $where->where('owner_uuid', $contact->uuid)->orWhere('uuid', $contact->place_uuid ?? ''))->orderBy('id')->limit(20)->get();

        return [
            'uuid'   => $contact->uuid, 'id' => $contact->public_id, 'name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone, 'note' => $contact->notes ?? null,
            'places' => $places->map(fn ($place) => array_filter(['uuid' => $place->uuid, 'name' => $place->name, 'line' => $place->street1, 'line2' => $place->street2, 'city' => $place->city, 'postcode' => $place->postal_code, 'country' => $place->country]))->filter(fn ($place) => isset($place['line']) || isset($place['city']) || isset($place['name']))->values()->all(),
            'terms'  => $terms ? ['price_list' => $terms->price_list, 'credit_limit' => $terms->credit_limit, 'currency' => $terms->currency, 'min_shelf_days' => $terms->min_shelf_days, 'allow_partial' => $terms->allow_partial, 'delivery_method' => $terms->delivery_method] : null,
        ];
    }

    /* ── On paper ───────────────────────────────────────────────────────── */

    public static function paper(SalesOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'customer', 'warehouse']);
        $company = Company::where('uuid', $order->company_uuid)->first();
        $set     = (array) PalletSettings::get('purchasing.pdf', [], $order->company_uuid);
        $totals  = Selling::totalsOf($order);
        $money   = fn ($amount) => PurchaseDocument::money($amount, $order->currency);
        $date    = fn ($value) => $value ? Carbon::parse($value)->format('M j, Y') : '—';
        $contact = Backorders::contact($order);
        $place   = fn ($address) => $address ? ['name' => $address['name'] ?? $order->customer?->name ?? '—', 'lines' => array_values(array_filter([$address['line'] ?? null, $address['line2'] ?? null, trim(($address['city'] ?? '') . ' ' . ($address['postcode'] ?? '')), $address['country'] ?? null]))] : null;

        return [
            'number'   => $order->order_number, 'printed_on' => now()->format('M j, Y'), 'company' => ($set['company_name'] ?? null) ?: $company?->name, 'address' => ($set['address'] ?? null) ?: ($company ? PurchaseDocument::address($company) : null), 'tax_number' => $set['tax_number'] ?? null, 'footer' => $set['footer'] ?? null, 'status' => $order->status === 'draft' ? 'Draft' : ($order->status === 'cancelled' ? 'Cancelled' : null),
            'customer' => ['name' => $order->customer?->name ?? '—', 'lines' => array_values(array_filter([$contact['name'] ?? null, $contact['email'] ?? null, $contact['phone'] ?? null]))], 'ship_to' => $place($order->ship_to) ?? ['name' => $order->delivery_method === 'pickup' ? 'Collected' : '—', 'lines' => []], 'bill_to' => $place($order->bill_to) ?? ['name' => 'Same as ship to', 'lines' => []],
            'facts'    => array_values(array_filter([['label' => 'Order date', 'value' => $date($order->placed_at ?? $order->created_at)], ['label' => 'Ship by', 'value' => $date($order->expected_delivery_at)], ['label' => 'Ships from', 'value' => $order->warehouse?->name ?? '—'], $order->customer_reference_code ? ['label' => 'Your PO', 'value' => $order->customer_reference_code] : null])),
            'lines'    => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn ($item) => Selling::line($item) + ['unit' => $item->unit_of_measure ?: $item->product?->uom ?: 'ea'])->filter(fn ($line) => $line['quantity'] > 0)->values()->map(fn ($line, $at) => ['at' => $at + 1, 'sku' => $line['sku'] ?: '—', 'name' => $line['name'], 'quantity' => number_format($line['quantity']), 'unit' => $line['unit'], 'unit_price' => $money($line['unit_price']), 'discount' => $line['discount'] > 0 ? "{$line['discount']}%" : '—', 'amount' => $money(Selling::net($line))])->all(),
            'notes'    => (string) $order->customer_note,
            'sums'     => array_values(array_filter([
                ['label' => 'Subtotal', 'value' => $money($totals['subtotal']), 'is_total' => false], $totals['discounts'] ? ['label'                    => 'Discount', 'value' => $money(-1 * $totals['discounts']), 'is_total' => false] : null, $totals['shipping'] ? ['label' => 'Shipping', 'value' => $money($totals['shipping']), 'is_total' => false] : null,
                ...array_map(fn ($tax) => ['label' => $tax['name'], 'value' => $money($tax['amount']), 'is_total' => false], $totals['taxes']), ['label' => trim("Total {$order->currency}"), 'value' => $money($totals['total']), 'is_total' => true],
            ])),
        ];
    }
}
