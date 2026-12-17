<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\Wave;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Waves: which orders match a set of rules, the pick lists they make, and releasing them.
 *
 * A pending wave only remembers its orders. Releasing looks at them again, says what changed, and
 * then puts each order's own holds on pick lists; units an order may have and does not hold yet are
 * held first. So nothing is picked that is not held for its order.
 */
class Waves
{
    public const GROUPINGS = ['zone', 'order', 'batch'];
    public const FIELDS    = ['status', 'ship_by', 'delivery', 'channel', 'zones', 'customer', 'priority'];
    public const OPS       = ['is', 'is_not', 'by', 'after'];
    private const LIMIT    = 300;

    public static function find(string $id): Wave
    {
        return Wave::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('wave_number', $id))->firstOrFail();
    }

    /* ── Which orders ─────────────────────────────────────────────────── */

    /** Rules as they are kept: `[{ field, op, value }]`, all of which have to hold. */
    public static function rules(mixed $rules): array
    {
        return collect((array) $rules)->map(fn ($rule) => ['field' => data_get($rule, 'field'), 'op' => in_array(data_get($rule, 'op'), self::OPS, true) ? $rule['op'] : 'is', 'value' => data_get($rule, 'value')])->filter(fn ($rule) => in_array($rule['field'], self::FIELDS, true))->values()->all();
    }

    public static function options(array $data): array
    {
        $most = fn ($key) => is_numeric($data[$key] ?? null) && (int) $data[$key] > 0 ? (int) $data[$key] : null;

        return ['max_orders' => $most('max_orders'), 'max_units' => $most('max_units'), 'pickers' => array_values(array_filter((array) ($data['pickers'] ?? []), 'is_string'))];
    }

    /**
     * Every open order of a warehouse against the rules.
     *
     * @param string[]|null $only these orders whatever the rules say, for looking at a saved wave again
     *
     * @return array{orders: Collection, left: Collection}
     */
    public static function match(Warehouse $warehouse, array $rules, array $options = [], ?array $only = null): array
    {
        $open    = OrderAllocation::forCompany(session('company'))->keyBy('uuid');
        $orders  = SalesOrder::withOnly(['customer', 'items.product', 'items.variant'])->where('company_uuid', session('company'))->whereIn('status', OrderAllocation::OPEN)
            ->when($only !== null, fn ($query) => $query->whereIn('uuid', $only))
            ->where(fn ($query) => $query->where('warehouse_uuid', $warehouse->uuid)->orWhereHas('items', fn ($items) => $items->where('warehouse_uuid', $warehouse->uuid)))
            ->orderByRaw('expected_delivery_at is null')->orderBy('expected_delivery_at')->orderBy('id')->limit(self::LIMIT)->get();
        $holds   = InventoryReservation::withOnly([])->whereIn('sales_order_uuid', $orders->pluck('uuid'))->where('status', 'active')->orderBy('id')->get()->groupBy('sales_order_uuid');
        $lists   = PickList::withOnly([])->whereIn('uuid', $holds->flatten()->pluck('pick_list_uuid')->filter()->unique())->get()->keyBy('uuid');
        $today   = Fulfilment::today($warehouse, is_string($options['zone'] ?? null) ? $options['zone'] : null);
        $bins    = [];
        $matched = collect();
        $left    = collect();
        foreach ($orders as $order) {
            $entry = $open[$order->uuid] ?? null;
            $stops = $entry ? self::stops($order, $warehouse, $entry, $holds[$order->uuid] ?? collect(), $lists) : collect();
            $zones = $stops->map(function ($stop) use (&$bins) {
                return $stop['location_uuid'] ? ($bins[$stop['location_uuid']] ??= Fulfilment::zone(BinLocation::withOnly(['zone'])->where('uuid', $stop['location_uuid'])->first()) ?? false) : false;
            })->map(fn ($zone) => $zone ?: null);
            $lines = collect($entry['lines'] ?? [])->where('warehouse_uuid', $warehouse->uuid)->where('outstanding', '>', 0);
            $taken = collect($holds[$order->uuid] ?? [])->filter(fn ($hold) => self::isListed($hold, $lists))->sum('quantity');
            $row   = Fulfilment::order($order) + [
                'lines' => $stops->pluck('item_uuid')->unique()->count() ?: $order->items->count(), 'units' => (int) $stops->sum('units'), 'needs' => max(0, (int) $lines->sum('outstanding') - (int) $taken), 'short' => (int) $lines->sum('short'),
                'zones' => $zones->filter()->unique('uuid')->sortBy('code')->values()->all(), 'stops' => $stops->values()->all(), 'priority' => $order->priority,
            ];
            $row['needs'] = $row['needs'] ?: (int) $order->items->sum(fn ($item) => OrderAllocation::outstanding($item));
            $why          = match (true) {
                $order->on_hold_at !== null                                                                   => ['kind' => 'on_hold', 'text' => $order->hold_reason],
                $stops->isEmpty() && $taken > 0                                                               => ['kind' => 'on_a_list'],
                $stops->isEmpty() && $lines->contains(fn ($line) => $line['short'] > 0 && !$line['decision']) => ['kind' => 'undecided'],
                $stops->isEmpty()                                                                             => ['kind' => 'no_stock'],
                default                                                                                       => $only === null ? self::refused($row, $rules, $today) : null,
            };
            $why ? $left->push($row + ['why' => $why]) : $matched->push($row);
        }
        if ($only === null && !empty($options['max_orders']) && $matched->count() > $options['max_orders']) {
            $left    = $matched->slice($options['max_orders'])->map(fn ($row) => $row + ['why' => ['kind' => 'too_many']])->concat($left);
            $matched = $matched->take($options['max_orders']);
        }

        return ['orders' => $matched->values(), 'left' => $left->values()];
    }

    /** A hold that is on a list somebody picks or picked already. */
    private static function isListed(InventoryReservation $hold, Collection $lists): bool
    {
        $list = $hold->pick_list_uuid ? $lists->get($hold->pick_list_uuid) : null;

        return $list && !in_array($list->status, Fulfilment::GONE_LISTS, true);
    }

    /** Where an order's units would be picked: its own holds, then what it would be given. */
    private static function stops(SalesOrder $order, Warehouse $warehouse, array $entry, Collection $holds, Collection $lists): Collection
    {
        $free  = $holds->reject(fn ($hold) => self::isListed($hold, $lists) || OrderAllocation::isSoft($hold));
        $stops = collect();
        $rows  = Inventory::withOnly([])->whereIn('uuid', $free->pluck('inventory_uuid')->filter())->get()->keyBy('uuid');
        foreach (OrderAllocation::share($order->items, $free) as $item => $share) {
            foreach (collect($share['holds'])->unique('uuid') as $hold) {
                if ($hold->warehouse_uuid === $warehouse->uuid && ($row = $rows->get($hold->inventory_uuid))) {
                    $stops->push(['item_uuid' => $item, 'hold_uuid' => $hold->uuid, 'inventory_uuid' => $row->uuid, 'location_uuid' => $row->bin_location_uuid, 'units' => (int) $hold->quantity]);
                }
            }
        }
        $stops = $stops->unique('hold_uuid');
        if (collect($entry['lines'])->where('warehouse_uuid', $warehouse->uuid)->sum('free') > 0) {
            foreach (OrderAllocation::plan($order)['lines'] as $line) {
                foreach ($line['rows'] as $row) {
                    if ($row['take'] > 0 && $row['warehouse_uuid'] === $warehouse->uuid) {
                        $stops->push(['item_uuid' => $line['uuid'], 'hold_uuid' => null, 'inventory_uuid' => $row['inventory_uuid'], 'location_uuid' => $row['location_uuid'], 'units' => (int) $row['take']]);
                    }
                }
            }
        }

        return $stops->values();
    }

    /** The first rule an order does not meet, or null. */
    private static function refused(array $row, array $rules, Carbon $today): ?array
    {
        foreach ($rules as $rule) {
            $value  = $rule['value'];
            $values = array_filter((array) $value, fn ($one) => $one !== null && $one !== '');
            if (!$values) {
                continue;
            }
            $isIn = fn ($mine) => in_array($mine, $values, true) !== ($rule['op'] === 'is_not');
            $day  = fn ($text) => match ($text) {
                'today'    => $today->format('Y-m-d'),
                'tomorrow' => $today->copy()->addDay()->format('Y-m-d'),
                default    => Carbon::parse($text)->format('Y-m-d'),
            };
            $fits = match ($rule['field']) {
                // ready: every unit still to ship can be picked now; part: some of them can
                'status'   => $isIn($row['units'] >= $row['needs'] ? 'ready' : 'part'),
                // no date asked is never too late
                'ship_by'  => $row['ship_by'] === null ? $rule['op'] !== 'after' : match ($rule['op']) {
                    'after'  => $row['ship_by'] > $day($values[array_key_first($values)]),
                    'is'     => $row['ship_by'] === $day($values[array_key_first($values)]),
                    'is_not' => $row['ship_by'] !== $day($values[array_key_first($values)]),
                    default  => $row['ship_by'] <= $day($values[array_key_first($values)]),
                },
                'delivery' => $isIn($row['delivery'] ?: 'own_fleet'),
                'channel'  => $isIn($row['channel'] ?: 'manual'),
                'customer' => $isIn($row['customer_id']),
                'priority' => $isIn($row['priority'] ?: 'normal'),
                // an order goes to one wave whole, so all of its zones have to be in the rule
                'zones'    => collect($row['zones'])->every(fn ($zone) => in_array($zone['uuid'], $values, true) !== ($rule['op'] === 'is_not')) && ($row['zones'] || $rule['op'] === 'is_not'),
            };
            if (!$fits) {
                return ['kind' => $rule['field'] === 'status' ? ($row['units'] >= $row['needs'] ? 'ready' : 'part') : $rule['field'], 'rule' => true];
            }
        }

        return null;
    }

    /* ── The pick lists they make ─────────────────────────────────────── */

    /**
     * Splits stops into lists: per zone, per order or all together, none over the most units a list
     * may carry, in walking order, and each for the picker with the least to do.
     */
    public static function lists(Collection $orders, string $grouping, array $options = []): Collection
    {
        $stops = $orders->flatMap(fn ($order) => collect($order['stops'])->map(fn ($stop) => $stop + ['order_uuid' => $order['uuid'], 'order' => $order['number']]));
        $bins  = BinLocation::withOnly(['zone'])->whereIn('uuid', $stops->pluck('location_uuid')->filter()->unique())->get()->keyBy('uuid');
        $stops = $stops->map(fn ($stop) => $stop + ['location' => $bins->get($stop['location_uuid'])?->bin_number, 'zone' => Fulfilment::zone($bins->get($stop['location_uuid'])), 'walk' => CountPlans::walk($bins->get($stop['location_uuid']))]);
        $key   = fn ($stop) => match ($grouping) {
            'order' => $stop['order_uuid'],
            'batch' => 'all',
            default => $stop['zone']['uuid'] ?? 'none',
        };
        $most = $options['max_units'] ?? null;
        $load = array_fill_keys($options['pickers'] ?? [], 0);

        return $stops->groupBy($key)->flatMap(function ($group) use ($most) {
            $parts = [[]];
            $units = 0;
            foreach ($group->sortBy('walk', SORT_STRING) as $stop) {
                if ($most && $units > 0 && $units + $stop['units'] > $most) {
                    $parts[] = [];
                    $units   = 0;
                }
                $parts[array_key_last($parts)][] = $stop;
                $units += $stop['units'];
            }

            return array_map(fn ($part) => collect($part), $parts);
        })->filter->isNotEmpty()->sortBy(fn ($part) => $part->first()['walk'], SORT_STRING)->values()->map(function ($part) use (&$load, $grouping) {
            $picker = null;
            if ($load) {
                asort($load);
                $picker = array_key_first($load);
                $load[$picker] += $part->sum('units');
            }
            $zones = $part->pluck('zone')->filter()->unique('uuid')->values();

            return [
                'zone'   => $grouping === 'zone' || $zones->count() === 1 ? $zones->first() : null, 'zones' => $zones->all(), 'picker' => StockControl::person($picker), 'orders' => $part->pluck('order_uuid')->unique()->count(), 'stops' => $part->count(), 'units' => (int) $part->sum('units'),
                'from'   => $part->first()['location'], 'to' => $part->last()['location'], 'items' => $part->values()->all(),
            ];
        });
    }

    /** What the new wave sheet shows while its rules are written. */
    public static function preview(array $data): array
    {
        $house   = Warehouses::find($data['warehouse_uuid'] ?? null);
        $options = self::options($data);
        $found   = self::match($house, self::rules($data['rules'] ?? []), $options);
        $lists   = self::lists($found['orders'], in_array($data['grouping'] ?? null, self::GROUPINGS, true) ? $data['grouping'] : 'zone', $options);
        $plain   = fn ($row) => array_diff_key($row, ['stops' => 1]);

        return ['orders' => $found['orders']->map($plain)->all(), 'left' => $found['left']->map($plain)->all(), 'lists' => $lists->map(fn ($list) => array_diff_key($list, ['items' => 1]))->all(), 'units' => (int) $found['orders']->sum('units')];
    }

    /* ── Keeping and releasing one ────────────────────────────────────── */

    /** A wave that waits for its release. `orders`, when it is given, are the matching orders that were left ticked. */
    public static function create(array $data): Wave
    {
        Fulfilment::allow('create wave');
        $house   = Warehouses::find($data['warehouse_uuid'] ?? null);
        $rules   = self::rules($data['rules'] ?? []);
        $options = self::options($data);
        $found   = self::match($house, $rules, $options);
        $chosen  = isset($data['orders']) ? $found['orders']->whereIn('uuid', (array) $data['orders']) : $found['orders'];
        if ($chosen->isEmpty()) {
            throw new \RuntimeException('No order matches these rules, so there is nothing to pick.');
        }

        return DB::transaction(function () use ($data, $house, $rules, $options, $found, $chosen) {
            $wave = Wave::create([
                'company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'warehouse_uuid' => $house->uuid, 'wave_number' => Fulfilment::next('WAVE-', 'pallet_waves', 'wave_number'), 'name' => trim((string) ($data['name'] ?? '')) ?: null, 'type' => 'standard', 'status' => 'pending', 'priority' => 5,
                'grouping'     => in_array($data['grouping'] ?? null, self::GROUPINGS, true) ? $data['grouping'] : 'zone', 'scheduled_at' => ($data['scheduled_at'] ?? null) ? Carbon::parse($data['scheduled_at']) : null, 'cut_off_at' => ($data['cut_off_at'] ?? null) ? Carbon::parse($data['cut_off_at']) : null, 'rules' => $rules,
                'notes'        => trim((string) ($data['cut_off_note'] ?? '')) ?: null,
                'options'      => $options + ['orders' => $chosen->map(fn ($row) => ['uuid' => $row['uuid'], 'number' => $row['number'], 'units' => $row['units']])->values()->all(), 'left_out' => $found['left']->count() + $found['orders']->count() - $chosen->count()],
            ]);
            $wave->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Wave Created', 'created', null, ['orders' => $chosen->count(), 'units' => (int) $chosen->sum('units')]);

            return $wave;
        });
    }

    /** The release dialog: its lists as they would be now, and what is not as it was when the wave was made. */
    public static function releasing(Wave $wave): array
    {
        $saved   = collect((array) data_get($wave->options, 'orders'));
        $now     = self::match($wave->warehouse, [], [], $saved->pluck('uuid')->all());
        $left    = $now['left']->keyBy('uuid');
        $there   = $now['orders']->keyBy('uuid');
        $changes = $saved->map(function ($was) use ($left, $there) {
            $row = $there->get($was['uuid']) ?? $left->get($was['uuid']);
            if ($there->has($was['uuid'])) {
                return $row['units'] !== (int) $was['units'] ? ['kind' => 'units', 'uuid' => $was['uuid'], 'id' => $row['id'], 'number' => $row['number'], 'units' => (int) $was['units'], 'now' => $row['units']] : null;
            }
            $order = SalesOrder::withOnly([])->withTrashed()->where('uuid', $was['uuid'])->first();

            return ['kind' => $row['why']['kind'] ?? 'ended', 'uuid' => $was['uuid'], 'id' => $order?->public_id, 'number' => $was['number'], 'units' => (int) $was['units'], 'now' => 0, 'text' => $order?->hold_reason, 'by' => StockControl::person($order?->held_by_uuid)['name'] ?? null, 'at' => StockControl::at($order?->on_hold_at), 'status' => $order?->status];
        })->filter()->values();
        $lists = self::lists($now['orders'], $wave->grouping ?: 'zone', (array) $wave->options);
        $loose = $now['orders']->flatMap(fn ($order) => $order['stops'])->whereNull('hold_uuid');

        return [
            'number'     => $wave->wave_number, 'changes' => $changes->all(), 'orders' => $now['orders']->map(fn ($row) => ['uuid' => $row['uuid'], 'id' => $row['id'], 'number' => $row['number'], 'units' => $row['units']])->all(), 'to_hold' => (int) $loose->sum('units'),
            'lists'      => $lists->map(fn ($list, $index) => ['number' => Fulfilment::next('PL-', 'pallet_pick_lists', 'pick_list_number', $index + 1)] + array_diff_key($list, ['items' => 1]))->all(), 'refusal' => Fulfilment::refusal('update wave'),
        ];
    }

    /**
     * Makes the pick lists. `$answer` says what to do about orders that changed: `without` them,
     * or `rerun` the rules and take what matches now.
     */
    public static function release(Wave $wave, ?string $answer = null): Wave
    {
        Fulfilment::allow('update wave');

        return DB::transaction(function () use ($wave, $answer) {
            $wave = Wave::whereKey($wave->getKey())->lockForUpdate()->firstOrFail();
            if ($wave->status !== 'pending') {
                throw new \RuntimeException("{$wave->wave_number} was already released.");
            }
            if ($answer === 'rerun') {
                $found         = self::match($wave->warehouse, self::rules($wave->rules), (array) $wave->options);
                $wave->options = array_merge((array) $wave->options, ['orders' => $found['orders']->map(fn ($row) => ['uuid' => $row['uuid'], 'number' => $row['number'], 'units' => $row['units']])->all(), 'left_out' => $found['left']->count()]);
            } elseif ($answer !== 'without' && ($gone = collect(self::releasing($wave)['changes'])->where('kind', '!=', 'units')->first())) {
                throw new StaleOrder("{$gone['number']} changed since this wave was made. Say what to do with it.");
            }
            $saved = collect((array) data_get($wave->options, 'orders'));
            $made  = self::build($wave->warehouse, $saved->pluck('uuid')->all(), $wave->grouping ?: 'zone', (array) $wave->options, ['wave_uuid' => $wave->uuid, 'priority' => $wave->priority ?: 5, 'type' => ['zone' => 'zone', 'order' => 'discrete', 'batch' => 'batch'][$wave->grouping ?: 'zone']], $wave->wave_number);
            if ($made['lists']->isEmpty()) {
                throw new \RuntimeException('None of its orders can be picked now, so there is nothing to release.');
            }
            $wave->options = array_merge((array) $wave->options, ['dropped' => $saved->whereNotIn('uuid', $made['orders'])->values()->all()]);
            $wave->fill(['status' => 'released', 'released_at' => now(), 'released_by_uuid' => session('user')])->save();
            $wave->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Wave Released', 'released', null, ['wave_number' => $wave->wave_number, 'warehouse_uuid' => $wave->warehouse_uuid, 'pick_lists' => $made['lists']->count(), 'units' => $made['units'], 'orders' => count($made['orders'])]);

            return $wave;
        });
    }

    /**
     * Puts orders' holds on new pick lists, holding first what an order may have and does not hold.
     *
     * @return array{lists: Collection<int, PickList>, orders: string[], units: int, skipped: array<int, array{number: string, why: string}>}
     */
    public static function build(Warehouse $warehouse, array $ids, string $grouping, array $options, array $attributes = [], ?string $for = null): array
    {
        $skipped = [];
        $orders  = SalesOrder::where('company_uuid', session('company'))->whereIn('uuid', $ids)->get();
        foreach ($orders as $order) {
            if ($why = OrderAllocation::refusal($order)) {
                $skipped[] = ['number' => $order->order_number, 'why' => $why];
                continue;
            }
            OrderAllocation::allocate($order, ['short' => 'ask', 'from' => $for]);
        }
        $ready = self::match($warehouse, [], [], $ids)['orders']->map(fn ($order) => ['stops' => collect($order['stops'])->whereNotNull('hold_uuid')->values()->all()] + $order)->filter(fn ($order) => $order['stops']);
        $lists = self::lists($ready, $grouping, $options)->map(function ($plan) use ($warehouse, $attributes, $ready) {
            $only = $plan['orders'] === 1 ? $plan['items'][0]['order_uuid'] : null;
            $list = PickList::create(array_merge([
                'company_uuid'     => session('company'), 'warehouse_uuid' => $warehouse->uuid, 'sales_order_uuid' => $only, 'pick_list_number' => Fulfilment::next('PL-', 'pallet_pick_lists', 'pick_list_number'), 'type' => 'discrete', 'priority' => 5, 'zone' => $plan['zone']['uuid'] ?? null,
                'assigned_to_uuid' => $plan['picker']['uuid'] ?? null, 'status' => $plan['picker'] ? 'assigned' : 'pending', 'station' => self::station(),
            ], array_filter($attributes, fn ($value) => $value !== null)));
            foreach ($plan['items'] as $at => $stop) {
                self::stop($list, InventoryReservation::where('uuid', $stop['hold_uuid'])->lockForUpdate()->firstOrFail(), $stop['item_uuid'], $at + 1);
            }

            return $list->refresh();
        });
        foreach ($ready as $row) {
            $order = $orders->firstWhere('uuid', $row['uuid']);
            in_array($order->status, ['pending', 'confirmed', 'allocated'], true) && $order->fresh()->update(['status' => 'processing']);
            Selling::log($order, 'Picking started', 'stock', ['lists' => $lists->filter(fn ($list) => $list->items->contains('sales_order_uuid', $row['uuid']))->pluck('pick_list_number')->values()->all(), 'units' => $row['units'], 'wave' => $for]);
        }

        return ['lists' => $lists, 'orders' => $ready->pluck('uuid')->all(), 'units' => (int) $ready->sum('units'), 'skipped' => $skipped];
    }

    /** One stop of a list: the units a hold keeps, at the place they are. */
    public static function stop(PickList $list, InventoryReservation $hold, ?string $item, int $at, array $more = []): PickListItem
    {
        $row = Inventory::with(['batch', 'binLocation'])->where('uuid', $hold->inventory_uuid)->firstOrFail();
        $hold->fill(['pick_list_uuid' => $list->uuid, 'allocated_at' => now(), 'sales_order_item_uuid' => $hold->sales_order_item_uuid ?: $item])->save();

        return PickListItem::create($more + [
            'company_uuid'       => $list->company_uuid, 'pick_list_uuid' => $list->uuid, 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'bin_location_uuid' => $row->bin_location_uuid, 'sales_order_uuid' => $hold->sales_order_uuid, 'sales_order_item_uuid' => $item ?: $hold->sales_order_item_uuid,
            'reservation_uuid'   => $hold->uuid, 'quantity_requested' => (int) $hold->quantity, 'sequence_number' => $at, 'lot_number' => StockControl::lot($row), 'serial_number' => $row->serial_number, 'status' => 'pending', 'meta' => ['reservation_uuid' => $hold->uuid],
        ]);
    }

    /** The pack station work goes to unless somebody says another. */
    public static function station(): ?string
    {
        return PalletSettings::get('fulfilment.stations')[0] ?? null;
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function state(Wave $wave, ?array $sum = null): string
    {
        $sum ??= self::sums([$wave->uuid])[$wave->uuid] ?? null;

        return match (true) {
            in_array($wave->status, Fulfilment::GONE_LISTS, true)                                                    => 'cancelled',
            $wave->status === 'pending'                                                                              => data_get($wave->options, 'orders') || ($sum['lists'] ?? 0) ? 'pending' : 'empty',
            !($sum['units'] ?? 0)                                                                                    => 'empty',
            $wave->status === 'completed'                                                                            => 'done',
            $wave->status === 'in_progress' || ($sum['picked'] ?? 0) > 0 || ($sum['started'] ?? 0)                   => 'in_progress',
            default                                                                                                  => 'released',
        };
    }

    /** Lists, orders and units of waves. @return Collection<string, array> */
    public static function sums(array $waves): Collection
    {
        return DB::table('pallet_pick_lists as l')->leftJoin('pallet_pick_list_items as i', fn ($join) => $join->on('i.pick_list_uuid', '=', 'l.uuid')->whereNull('i.deleted_at'))->whereNull('l.deleted_at')->whereNotIn('l.status', Fulfilment::GONE_LISTS)->whereIn('l.wave_uuid', $waves)
            ->get(['l.wave_uuid', 'l.uuid', 'l.status', 'l.sales_order_uuid as list_order', 'i.sales_order_uuid', 'i.quantity_requested', 'i.quantity_picked', 'i.quantity_short', 'i.replaces_uuid'])->groupBy('wave_uuid')
            ->map(fn ($rows) => [
                'lists' => $rows->unique('uuid')->count(), 'done' => $rows->whereIn('status', Fulfilment::DONE_LISTS)->unique('uuid')->count(), 'started' => $rows->where('status', 'in_progress')->count(), 'orders' => $rows->map(fn ($row) => $row->sales_order_uuid ?? $row->list_order)->filter()->unique()->count(),
                // units found somewhere else are on a stop of their own, so what was short there is not counted twice
                'units' => (int) $rows->sum('quantity_requested') - (int) $rows->whereNotNull('replaces_uuid')->sum('quantity_requested'), 'picked' => (int) $rows->sum('quantity_picked'), 'short' => (int) $rows->sum('quantity_short'), 'replaced' => (int) $rows->whereNotNull('replaces_uuid')->sum('quantity_requested'),
            ]);
    }

    public static function row(Wave $wave, ?array $sum): array
    {
        $saved = collect((array) data_get($wave->options, 'orders'));

        return [
            'uuid'   => $wave->uuid, 'public_id' => $wave->public_id, 'number' => $wave->wave_number, 'name' => $wave->name, 'warehouse' => $wave->warehouse?->name, 'state' => self::state($wave, $sum ?? ['lists' => 0, 'units' => 0, 'picked' => 0, 'started' => 0]),
            'orders' => $sum['orders'] ?? $saved->count(), 'lists' => $sum['lists'] ?? 0, 'units' => $sum['units'] ?? (int) $saved->sum('units'), 'picked' => $sum['picked'] ?? 0, 'created_at' => StockControl::at($wave->created_at),
        ];
    }

    public static function show(Wave $wave): array
    {
        $sum    = self::sums([$wave->uuid])[$wave->uuid] ?? null;
        $lists  = PickList::withOnly(['items.product', 'items.binLocation', 'items.variant'])->where('wave_uuid', $wave->uuid)->orderBy('id')->get();
        $saved  = collect((array) data_get($wave->options, 'orders'));
        $ids    = $lists->whereNotIn('status', Fulfilment::GONE_LISTS)->flatMap(fn ($list) => $list->items->pluck('sales_order_uuid')->push($list->sales_order_uuid))->filter()->unique();
        $orders = SalesOrder::withOnly(['customer'])->whereIn('uuid', $ids->concat($saved->pluck('uuid'))->unique())->get();
        $stages = Fulfilment::progress($orders);
        $mine   = Fulfilment::pickedLines($orders->pluck('uuid')->all())->whereIn('list_uuid', $lists->pluck('uuid'))->groupBy('order_uuid');

        return self::row($wave, $sum) + [
            'warehouse_uuid' => $wave->warehouse_uuid, 'grouping' => $wave->grouping, 'scheduled_at' => StockControl::at($wave->scheduled_at), 'cut_off_at' => StockControl::at($wave->cut_off_at), 'cut_off_note' => $wave->notes, 'released_at' => StockControl::at($wave->released_at), 'released_by' => StockControl::person($wave->released_by_uuid)['name'] ?? null, 'started_at' => StockControl::at($wave->started_at),
            'completed_at'   => StockControl::at($wave->completed_at), 'created_by' => StockControl::person($wave->created_by_uuid)['name'] ?? null, 'rules' => (array) $wave->rules, 'options' => array_intersect_key((array) $wave->options, array_flip(['max_orders', 'max_units', 'pickers'])), 'left_out' => count((array) data_get($wave->options, 'dropped')) ?: (int) data_get($wave->options, 'left_out'),
            'done'           => $sum['done'] ?? 0, 'short' => $sum['short'] ?? 0, 'replaced' => $sum['replaced'] ?? 0, 'pick_lists' => $lists->map(fn ($list) => Picking::row($list))->values()->all(),
            'sales_orders'   => $orders->map(fn ($order) => Fulfilment::order($order) + ['stage' => $stages[$order->uuid]['stage'] ?? null, 'units' => (int) ($mine[$order->uuid] ?? collect())->whereNotIn('uuid', $lists->flatMap->items->whereNotNull('replaces_uuid')->pluck('uuid'))->sum('quantity_requested') ?: (int) ($saved->firstWhere('uuid', $order->uuid)['units'] ?? 0), 'picked' => (int) ($mine[$order->uuid] ?? collect())->sum('quantity_picked'), 'is_dropped' => !$ids->contains($order->uuid) && $wave->status !== 'pending'])->values()->all(),
            'exceptions'     => Picking::exceptions($lists), 'refusal' => Fulfilment::refusal('update wave'), 'trail' => StockControl::trail($wave->uuid, Wave::class),
        ];
    }

    /** Over once every list is. */
    public static function complete(Wave $wave): Wave
    {
        Fulfilment::allow('update wave');
        $open = PickList::withOnly([])->where('wave_uuid', $wave->uuid)->whereIn('status', Fulfilment::OPEN_LISTS)->count();
        if ($open) {
            throw new \RuntimeException($open === 1 ? 'One pick list is not done yet.' : "{$open} pick lists are not done yet.");
        }
        if (!in_array($wave->status, ['released', 'in_progress'], true)) {
            throw new \RuntimeException("{$wave->wave_number} is not being picked.");
        }
        $wave->fill(['status' => 'completed', 'completed_at' => now()])->save();
        $wave->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Wave Completed', 'completed');

        return $wave;
    }

    /** Called off before anything was picked: its orders keep what they hold. */
    public static function cancel(Wave $wave): Wave
    {
        Fulfilment::allow('update wave');

        return DB::transaction(function () use ($wave) {
            $lists = PickList::withOnly([])->where('wave_uuid', $wave->uuid)->lockForUpdate()->get();
            if (PickListItem::whereIn('pick_list_uuid', $lists->pluck('uuid'))->where('quantity_picked', '>', 0)->exists()) {
                throw new \RuntimeException("Units on {$wave->wave_number} have been picked, so its pick lists are finished one by one.");
            }
            foreach ($lists->whereIn('status', Fulfilment::OPEN_LISTS) as $list) {
                Picking::drop($list);
            }
            $wave->fill(['status' => 'cancelled'])->save();
            $wave->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Wave Cancelled', 'cancelled');

            return $wave;
        });
    }
}
