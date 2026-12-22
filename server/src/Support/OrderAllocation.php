<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who gets the free stock, and holding it for them.
 *
 * Open sales orders are served oldest first: each line's outstanding quantity takes first
 * what its own order already holds (active reservations), then what is free at the order's
 * warehouse after every earlier order has taken its share. What is left uncovered is short;
 * open purchase orders for the product cover the shortfall by expected date.
 *
 * `forCompany()` is that one computation, shared by the sales order list, the document, the
 * short lines and whatever picks or ships. `plan()` says which rows an order would hold and
 * why; `allocate()` holds them.
 */
class OrderAllocation
{
    public const OPEN = ['pending', 'confirmed', 'allocated', 'processing', 'partial', 'partially_fulfilled'];

    /**
     * @return Collection<int, array> one entry per open order, oldest first
     */
    public static function forCompany(string $companyUuid): Collection
    {
        $orders = SalesOrder::withOnly(['items' => fn ($query) => $query->whereNull('deleted_at')])
            ->where('company_uuid', $companyUuid)
            ->whereIn('status', self::OPEN)
            ->whereNull('on_hold_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Free stock per product and warehouse: available already excludes holds.
        $free = Inventory::where('company_uuid', $companyUuid)->whereIn('status', ['active', 'available'])
            ->tap(fn ($query) => Locations::allowing($query, 'picking'))
            ->selectRaw('product_uuid, variant_uuid, warehouse_uuid, sum(available_quantity) as free')
            ->groupBy('product_uuid', 'variant_uuid', 'warehouse_uuid')->get()
            ->mapWithKeys(fn ($row) => [self::key($row->product_uuid, $row->variant_uuid, $row->warehouse_uuid) => (int) $row->free])
            ->all();

        $held     = InventoryReservation::withOnly([])->where('company_uuid', $companyUuid)->where('status', 'active')->whereNotNull('sales_order_uuid')->get()->groupBy('sales_order_uuid');
        $incoming = self::incoming($companyUuid);

        return $orders->map(function ($order) use (&$free, $held, &$incoming) {
            $share = self::share($order->items, $held[$order->uuid] ?? collect());
            $lines = $order->items->map(function ($item) use ($order, &$free, $share, &$incoming) {
                $outstanding = self::outstanding($item);
                $warehouse   = $item->warehouse_uuid ?? $order->warehouse_uuid;
                $own         = $share[$item->uuid];
                $fromHold    = min($outstanding, $own['held']);
                $key         = self::key($item->product_uuid, $item->variant_uuid, $warehouse);
                // a substitute the customer has not agreed to takes nothing yet
                $isAsked     = data_get($item->decision, 'substitute.status') === 'asked';
                $moving      = min($outstanding - $fromHold, self::moving($item));
                $fromFree    = $isAsked ? 0 : min($outstanding - $fromHold - $moving, max(0, $free[$key] ?? 0));
                $free[$key]  = ($free[$key] ?? 0) - $fromFree;
                $short       = $isAsked ? 0 : $outstanding - $fromHold - $moving - $fromFree;

                $cover = [];
                if ($short > 0) {
                    $productKey = $item->product_uuid . '|' . $item->variant_uuid;
                    foreach ($incoming[$productKey] ?? [] as $i => $po) {
                        if ($short - array_sum(array_column($cover, 'quantity')) <= 0) {
                            break;
                        }
                        $take = min($po['quantity'], $short - array_sum(array_column($cover, 'quantity')));
                        if ($take > 0) {
                            $cover[] = ['order' => $po['order'], 'id' => $po['id'], 'quantity' => $take, 'expected' => $po['expected'] ? Carbon::parse($po['expected'])->format('Y-m-d') : null];
                            $incoming[$productKey][$i]['quantity'] -= $take;
                        }
                    }
                }

                return [
                    'item_uuid'      => $item->uuid,
                    'product_uuid'   => $item->product_uuid,
                    'variant_uuid'   => $item->variant_uuid,
                    'warehouse_uuid' => $warehouse,
                    'ordered'        => (int) $item->quantity,
                    'fulfilled'      => (int) $item->quantity_fulfilled,
                    'closed'         => self::closed($item),
                    'outstanding'    => $outstanding,
                    'held'           => $fromHold,
                    'firm'           => min($outstanding, $own['firm']),
                    'elsewhere'      => $own['elsewhere'],
                    'moving'         => $moving,
                    'asked'          => $isAsked ? $outstanding - $fromHold : 0,
                    'free'           => $fromFree,
                    'can_ship'       => $fromHold + $fromFree,
                    'short'          => $short,
                    'cover'          => $cover,
                    'uncovered'      => $short - array_sum(array_column($cover, 'quantity')),
                    'decision'       => $item->decision,
                ];
            })->values();

            return [
                'uuid'         => $order->uuid,
                'id'           => $order->public_id,
                'order_number' => $order->order_number,
                'status'       => $order->status,
                'created_at'   => $order->created_at,
                'outstanding'  => $lines->sum('outstanding'),
                'held'         => $lines->sum('held'),
                'firm'         => $lines->sum('firm'),
                'can_ship'     => $lines->sum('can_ship'),
                'short'        => $lines->sum('short'),
                'lines'        => $lines,
            ];
        });
    }

    /** One order's allocation, with the lots and locations it comes from: what it holds first, then free stock, FEFO. */
    public static function forOrder(SalesOrder $order): ?array
    {
        $entry = self::forCompany($order->company_uuid)->firstWhere('uuid', $order->uuid);
        if (!$entry) {
            return null;
        }

        $share          = self::share($order->items, self::holdsOf($order));
        $entry['lines'] = collect($entry['lines'])->map(function ($line) use ($share) {
            $need = $line['can_ship'];
            $lots = [];
            $mine = collect($share[$line['item_uuid']]['holds'] ?? [])->groupBy('inventory_uuid')->map(fn ($holds) => (int) $holds->sum('quantity'));
            if ($need > 0) {
                $rows = Inventory::with(['batch:uuid,batch_number', 'binLocation:uuid,bin_number'])
                    ->where('product_uuid', $line['product_uuid'])
                    ->when($line['variant_uuid'], fn ($query, $variant) => $query->where('variant_uuid', $variant), fn ($query) => $query->whereNull('variant_uuid'))
                    ->when($line['warehouse_uuid'], fn ($query, $warehouse) => $query->where('warehouse_uuid', $warehouse))
                    ->whereIn('status', ['active', 'available'])->where('quantity', '>', 0)
                    ->tap(fn ($query) => Locations::allowing($query, 'picking'))
                    ->tap(fn ($query) => Lots::order($query, $line['product_uuid'], $line['warehouse_uuid']))->get();
                // each row gives what this order holds on it, then what is free; units held for others stay
                $gives = [];
                foreach ($rows as $row) {
                    $gives[$row->uuid] = min($need, (int) ($mine[$row->uuid] ?? 0));
                    $need -= $gives[$row->uuid];
                }
                foreach ($rows as $row) {
                    $more = min(max(0, $need), max(0, (int) $row->available_quantity));
                    $gives[$row->uuid] += $more;
                    $need -= $more;
                }
                foreach ($rows as $row) {
                    if (!$take = $gives[$row->uuid]) {
                        continue;
                    }
                    $lots[] = ['inventory_uuid' => $row->uuid, 'lot' => $row->batch?->batch_number ?? $row->lot_number, 'location' => $row->binLocation?->bin_number, 'expiry' => $row->expiry_date_at, 'quantity' => $take];
                }
            }
            $line['lots'] = $lots;

            return $line;
        })->values();

        return $entry;
    }

    /* ── Reading a line ─────────────────────────────────────────────────── */

    /** Units taken off a line: cancelled, or closed because they were short. */
    public static function closed(SalesOrderItem $item): int
    {
        return (int) data_get($item->meta, 'closed_short', 0);
    }

    /** Units a line still has to ship. */
    public static function outstanding(SalesOrderItem $item): int
    {
        return max(0, (int) $item->quantity - (int) $item->quantity_fulfilled - self::closed($item));
    }

    /** Holds no pick list uses until it is firm: a reserve for a draft or a quote runs out. */
    public static function isSoft(InventoryReservation $hold): bool
    {
        return $hold->type === 'soft' && $hold->expires_at !== null;
    }

    /** Units of a line on their way from another warehouse. */
    private static function moving(SalesOrderItem $item): int
    {
        $transfer = data_get($item->decision, 'transfer.uuid');
        if (!$transfer || data_get($item->decision, 'transfer.status') === 'arrived') {
            return 0;
        }

        // while it waits for approval the order still holds the units itself
        return in_array(StockTransfer::withOnly([])->where('uuid', $transfer)->value('status'), ['approved', 'in_transit', 'shipped'], true) ? (int) data_get($item->decision, 'transfer.units') : 0;
    }

    /**
     * What an order's holds are for, per line. A hold that names its line counts there; one
     * made before holds did goes to the lines for its product, first line first.
     *
     * @return array<string, array{held: int, firm: int, elsewhere: int, holds: array<int, InventoryReservation>}>
     */
    public static function share(Collection $items, Collection $holds): array
    {
        $share = $items->mapWithKeys(fn ($item) => [$item->uuid => ['held' => 0, 'firm' => 0, 'elsewhere' => 0, 'holds' => []]])->all();
        $room  = $items->mapWithKeys(fn ($item) => [$item->uuid => self::outstanding($item)])->all();
        $give  = function ($item, $hold, $units) use (&$share, &$room) {
            $share[$item->uuid]['held'] += $units;
            $share[$item->uuid]['firm'] += self::isSoft($hold) ? 0 : $units;
            $away = $item->warehouse_uuid && $hold->warehouse_uuid !== $item->warehouse_uuid && data_get($hold->meta, 'ships_from') !== 'there';
            $share[$item->uuid]['elsewhere'] += $away ? $units : 0;
            $share[$item->uuid]['holds'][] = $hold;
            $room[$item->uuid] -= $units;
        };
        foreach ($holds->sortBy('id') as $hold) {
            $named = $hold->sales_order_item_uuid ? $items->firstWhere('uuid', $hold->sales_order_item_uuid) : null;
            if ($named) {
                $give($named, $hold, (int) $hold->quantity);
                continue;
            }
            $left = (int) $hold->quantity;
            $same = $items->filter(fn ($item) => $item->product_uuid === $hold->product_uuid && $item->variant_uuid === $hold->variant_uuid)->values();
            foreach ($same as $index => $item) {
                $units = $index === $same->count() - 1 ? $left : min($left, max(0, $room[$item->uuid]));
                if ($units > 0) {
                    $give($item, $hold, $units);
                    $left -= $units;
                }
            }
        }

        return $share;
    }

    public static function holdsOf(SalesOrder $order): Collection
    {
        return InventoryReservation::withOnly([])->where('sales_order_uuid', $order->uuid)->where('status', 'active')->orderBy('id')->get();
    }

    /* ── What an order would hold ───────────────────────────────────────── */

    /** The days a lot must have left after the order ships: the order's own, the customer's, or the company's. */
    public static function shelfDays(SalesOrder $order): int
    {
        return (int) ($order->min_shelf_days ?? max((int) PalletSettings::get('sales.min_shelf_days', 30), (int) Selling::terms($order->customer_uuid)?->min_shelf_days));
    }

    /**
     * Which rows an order would hold, line by line, and why each is taken or passed over.
     *
     * @param array{rule?: string, min_shelf_days?: ?int, respect_earlier?: bool, use_others?: bool, again?: bool, takes?: array<string, array<string, int>>, anyway?: string[], lines?: string[]} $with
     *                                                                                                                                                                                                   `takes` (by hand): units per stock row, per line; `anyway`: rows to hold although a count froze
     *                                                                                                                                                                                                   them; `again`: let the order's own holds go first and start over
     */
    public static function plan(SalesOrder $order, array $with = [], bool $lock = false): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'warehouse']);
        $rule     = in_array($with['rule'] ?? null, ['fefo', 'fifo', 'hand'], true) ? $with['rule'] : ($order->allocation_rule ?: 'fefo');
        $days     = max(0, (int) ($with['min_shelf_days'] ?? self::shelfDays($order)));
        $ships    = ($order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at) : now())->startOfDay()->max(now()->startOfDay());
        $customer = (int) Selling::terms($order->customer_uuid)?->min_shelf_days;
        $respect  = (bool) ($with['respect_earlier'] ?? true);
        $others   = (bool) ($with['use_others'] ?? false);
        $entries  = self::forCompany($order->company_uuid);
        $mine     = $entries->firstWhere('uuid', $order->uuid);
        $earlier  = [];
        foreach ($entries as $entry) {
            if ($entry['uuid'] === $order->uuid || ($order->created_at && $entry['created_at'] && $entry['created_at']->gt($order->created_at))) {
                break;
            }
            foreach ($entry['lines'] as $line) {
                $key           = self::key($line['product_uuid'], $line['variant_uuid'], $line['warehouse_uuid']);
                $earlier[$key] = ($earlier[$key] ?? 0) + $line['free'];
            }
        }
        $holds = self::holdsOf($order);
        // units that come free when the order is allocated: its soft holds, and all it can let go when it starts over
        $goes  = $holds->filter(fn ($hold) => self::isSoft($hold) || (!empty($with['again']) && !$hold->pick_list_uuid && !data_get($hold->meta, 'transfer_uuid')));
        $back  = $goes->groupBy('inventory_uuid')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
        $share = self::share($order->items, $holds->whereNotIn('uuid', $goes->pluck('uuid')));
        $used  = [];
        $names = Warehouse::withOnly([])->where('company_uuid', $order->company_uuid)->whereNotIn('status', ['closed', 'inactive'])->pluck('name', 'uuid');
        $state = compact('rule', 'days', 'ships', 'customer', 'respect', 'names', 'back', 'lock');

        $lines = $order->items->filter(fn ($item) => self::outstanding($item) > 0 && (empty($with['lines']) || in_array($item->uuid, $with['lines'], true)))->values()->map(function ($item) use ($order, $with, $others, $share, $mine, $state, &$used, &$earlier) {
            $need = max(0, self::outstanding($item) - $share[$item->uuid]['firm'] - self::moving($item));
            $line = [
                'uuid' => $item->uuid, 'name' => $item->product?->name ?? $item->sku ?? 'A line', 'variant' => $item->variant?->name, 'sku' => $item->variant?->sku ?: ($item->product?->sku ?? $item->sku), 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid,
                'need' => $need, 'held' => $share[$item->uuid]['firm'], 'rows' => [], 'short' => 0, 'take' => 0, 'basis' => 'none', 'is_asked' => data_get($item->decision, 'substitute.status') === 'asked', 'cover' => collect($mine['lines'] ?? [])->firstWhere('item_uuid', $item->uuid)['cover'] ?? [],
            ];
            if ($need < 1 || $line['is_asked'] || !$item->product) {
                return $line;
            }
            $takes = $state['rule'] === 'hand' ? (array) data_get($with, "takes.{$item->uuid}", []) : null;
            $house = $item->warehouse_uuid ?? $order->warehouse_uuid;
            $left  = $need;
            $kind  = data_get($item->decision, 'kind');
            $rows  = $house ? self::candidates($item, $house, $state) : [];
            $left  = self::take($rows, $left, $item, $house, $state, $used, $earlier, $takes, (array) ($with['anyway'] ?? []));
            if ($takes === null && $left > 0) {
                // a soft hold of somebody else makes room for a firm one
                foreach ($rows as &$row) {
                    $id   = 'soft:' . $row['inventory_uuid'];
                    $soft = min($left, max(0, $row['soft'] - ($used[$id] ?? 0)));
                    if ($row['usable'] && $soft > 0) {
                        $used[$id] = ($used[$id] ?? 0) + $soft;
                        $row['take'] += $soft;
                        $row['gives_way'] = $soft;
                        $row['why']       = 'gives_way';
                        $left -= $soft;
                    }
                }
                unset($row);
            }
            if ($others || in_array($kind, ['transfer', 'second'], true)) {
                $elsewhere = $state['names']->except([$house])->keys();
                if (in_array($kind, ['transfer', 'second'], true) && ($from = data_get($item->decision, 'warehouse_uuid'))) {
                    $elsewhere = $others ? $elsewhere->sortBy(fn ($uuid) => $uuid === $from ? 0 : 1) : collect([$from]);
                }
                foreach ($elsewhere as $uuid) {
                    if ($left < 1 && $takes === null) {
                        break;
                    }
                    $there = self::candidates($item, $uuid, $state);
                    $left  = self::take($there, $left, $item, $uuid, $state, $used, $earlier, $takes, (array) ($with['anyway'] ?? []));
                    foreach ($there as $row) {
                        if ($row['take'] > 0 || ($takes !== null && $row['usable'])) {
                            $rows[] = array_merge($row, ['why' => $row['take'] > 0 ? ($kind === 'second' ? 'second' : 'transfer') : $row['why'], 'is_elsewhere' => true]);
                        }
                    }
                }
            }
            $line['rows']  = array_values($rows);
            $line['short'] = max(0, $left);
            $line['take']  = (int) array_sum(array_column($rows, 'take'));
            $line['basis'] = match (true) {
                !$rows || !collect($rows)->contains('usable', true)             => 'none',
                $state['rule'] === 'fifo'                                       => 'fifo',
                collect($rows)->contains(fn ($row) => $row['expires'] !== null) => 'fefo',
                default                                                         => 'fifo_no_expiry',
            };

            return $line;
        });

        return [
            'rule'     => $rule, 'min_shelf_days' => $days, 'customer_days' => $customer ?: null, 'ships_at' => $ships->format('Y-m-d'), 'respect_earlier' => $respect, 'use_others' => $others,
            'lines'    => $lines->all(), 'need' => (int) $lines->sum('need'), 'to_hold' => (int) $lines->sum('take'), 'short' => (int) $lines->sum('short'), 'already' => (int) $lines->sum('held'),
            'holds'    => (int) $lines->sum(fn ($line) => collect($line['rows'])->where('take', '>', 0)->count()),
            'issues'   => $lines->flatMap(fn ($line) => self::issues($line, $days, $customer))->values()->all(),
            'customer' => $order->customer?->name,
        ];
    }

    /** Every row of a line's product at one warehouse, in the order they would be taken, with what stops the rest. */
    private static function candidates(SalesOrderItem $item, string $warehouse, array $state): array
    {
        $base   = fn () => Inventory::with(['binLocation', 'batch'])->where('company_uuid', session('company'))->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->where('warehouse_uuid', $warehouse)->where('quantity', '>', 0);
        $query  = $base()->whereIn('status', StockControl::USABLE)->tap(fn ($where) => Locations::allowing($where, 'picking'))->tap(fn ($where) => Lots::order($where, $item->product_uuid, $warehouse));
        $state['rule'] === 'fifo' && $query->reorder()->orderBy('received_at')->orderBy('id');
        $usable = ($state['lock'] ? $query->lockForUpdate() : $query)->get();
        $passed = $base()->whereNotIn('uuid', $usable->pluck('uuid'))->orderBy('received_at')->get();
        $soft   = InventoryReservation::withOnly([])->whereIn('inventory_uuid', $usable->pluck('uuid'))->where('status', 'active')->where('type', 'soft')->whereNull('allocated_at')->whereNull('pick_list_uuid')->get()->reject(fn ($hold) => isset($state['back'][$hold->inventory_uuid]))->groupBy('inventory_uuid')->map->sum('quantity');
        $until  = $state['ships']->copy()->addDays($state['days']);

        return $usable->concat($passed)->values()->map(function ($row, $at) use ($usable, $soft, $until, $state, $item, $warehouse) {
            $expires = $row->expiry_date_at ? Carbon::parse($row->expiry_date_at)->startOfDay() : null;
            $isOpen  = $at < $usable->count();
            $shelf   = Lots::shelf($expires, $item->product);
            $stop    = $row->binLocation ? Locations::stop($row->binLocation, 'picking') : null;
            $count   = !$isOpen && $stop && in_array($row->status, StockControl::USABLE, true) && $row->binLocation?->blocked_at ? self::countOf($row->bin_location_uuid) : null;
            $isShort = $expires && $expires->lt($until);
            $free    = $isOpen || $count ? max(0, (int) $row->available_quantity) + ($state['back'][$row->uuid] ?? 0) : 0;

            return [
                'inventory_uuid' => $row->uuid, 'lot' => StockControl::lot($row), 'batch_uuid' => $row->batch_uuid, 'location' => $row->binLocation?->bin_number, 'location_uuid' => $row->bin_location_uuid, 'warehouse_uuid' => $warehouse, 'warehouse' => $state['names'][$warehouse] ?? null,
                'expires'        => $expires?->format('Y-m-d'), 'days_left' => $expires ? (int) $state['ships']->diffInDays($expires, false) : null, 'received' => $row->received_at ? Carbon::parse($row->received_at)->format('Y-m-d') : null,
                'on_hand'        => (int) $row->quantity, 'held' => max(0, (int) $row->reserved_quantity - ($state['back'][$row->uuid] ?? 0)), 'free' => $free, 'soft' => (int) ($soft[$row->uuid] ?? 0), 'take' => 0, 'is_elsewhere' => false, 'gives_way' => 0, 'count' => $count,
                'usable'         => $isOpen && !$isShort,
                'why'            => match (true) {
                    $isOpen && $isShort                                 => 'skipped',
                    $isOpen                                             => null,
                    $count !== null                                     => 'counted',
                    !in_array($row->status, StockControl::USABLE, true) => 'quarantined',
                    $shelf['state'] === 'expired'                       => 'expired',
                    $stop !== null                                      => 'blocked',
                    default                                             => 'stopped',
                },
            ];
        })->all();
    }

    /** Gives a line its units from these rows, or the units somebody chose by hand. Returns how many are still missing. */
    private static function take(array &$rows, int $left, SalesOrderItem $item, string $warehouse, array $state, array &$used, array &$earlier, ?array $takes, array $anyway): int
    {
        $key   = self::key($item->product_uuid, $item->variant_uuid, $warehouse);
        $first = true;
        foreach ($rows as &$row) {
            $id          = $row['inventory_uuid'];
            $row['free'] = max(0, $row['free'] - ($used[$id] ?? 0));
            if ($takes !== null) {
                $row['anyway'] = $row['why'] === 'counted' && in_array($id, $anyway, true);
                $row['take']   = max(0, (int) ($takes[$id] ?? 0));
                $row['why'] ??= $row['expires'] ? ($first ? 'first' : 'next') : ($first ? 'oldest' : 'next');
                $first = $first && !$row['usable'];
                $left -= $row['take'];
                $used[$id] = ($used[$id] ?? 0) + $row['take'];
                continue;
            }
            if (!$row['usable']) {
                continue;
            }
            $kept          = $state['respect'] ? min($row['free'], max(0, $earlier[$key] ?? 0)) : 0;
            $earlier[$key] = ($earlier[$key] ?? 0) - $kept;
            $row['kept']   = $kept;
            $row['take']   = min($left, $row['free'] - $kept);
            $row['why']    = match (true) {
                $row['take'] > 0                                     => $first ? ($row['expires'] && $state['rule'] !== 'fifo' ? 'first' : 'oldest') : 'next',
                $kept > 0 && $kept === $row['free'] && $left > 0     => 'earlier',
                $row['free'] < 1                                     => 'held',
                default                                              => 'not_needed',
            };
            $first = $first && $row['take'] < 1;
            $left -= $row['take'];
            $used[$id] = ($used[$id] ?? 0) + $row['take'];
        }

        return $left;
    }

    /** What stops a plan from being written: units chosen by hand that cannot be held. */
    private static function issues(array $line, int $days, int $customer): array
    {
        $issues = [];
        if ($line['take'] > $line['need']) {
            $issues[] = ['line' => $line['uuid'], 'kind' => 'over', 'message' => "{$line['name']} needs {$line['need']}; {$line['take']} are chosen."];
        }
        foreach ($line['rows'] as $row) {
            if ($row['take'] < 1) {
                continue;
            }
            $lot  = $row['lot'] ?? $row['location'] ?? 'This row';
            $kind = match (true) {
                $row['why'] === 'counted' && empty($row['anyway'])                                    => 'counted',
                in_array($row['why'], ['quarantined', 'expired', 'blocked', 'stopped'], true)         => 'stopped',
                $row['take'] - $row['gives_way'] > $row['free']                                       => 'free',
                $customer > 0 && $row['days_left'] !== null && $row['days_left'] < $customer          => 'customer',
                $row['days_left'] !== null && $row['days_left'] < $days                               => 'shelf',
                default                                                                               => null,
            };
            if ($kind) {
                $issues[] = ['line' => $line['uuid'], 'row' => $row['inventory_uuid'], 'kind' => $kind, 'message' => match ($kind) {
                    'counted'  => "{$lot} sits in {$row['location']}, which is being counted.",
                    'stopped'  => "{$lot} cannot be picked.",
                    'free'     => "Only {$row['free']} of {$lot} are free.",
                    'customer' => "{$lot} is below the customer’s {$customer} days.",
                    default    => "{$lot} has under {$days} days left when the order ships.",
                }];
            }
        }

        return $issues;
    }

    /** The count that froze a location, and when. */
    private static function countOf(?string $bin): ?array
    {
        $count = $bin ? CycleCount::withOnly([])->where('company_uuid', session('company'))->whereIn('status', ['in_progress', 'counted', 'review'])->get()->first(fn ($count) => in_array($bin, (array) data_get($count->meta, 'frozen', []), true)) : null;

        return $count ? ['number' => $count->count_number, 'id' => $count->public_id, 'at' => StockControl::at($count->started_at ?? $count->updated_at)] : null;
    }

    /* ── Holding it ─────────────────────────────────────────────────────── */

    /** Why this order cannot be allocated now, or null. */
    public static function refusal(SalesOrder $order): ?string
    {
        return match (true) {
            $order->on_hold_at !== null                         => "{$order->order_number} is on hold. Take it off hold first.",
            $order->status === 'draft'                          => "{$order->order_number} is a draft. Place it first.",
            !in_array($order->status, self::OPEN, true)         => "{$order->order_number} is {$order->status}, so there is nothing to allocate.",
            !$order->warehouse_uuid                             => "Say which warehouse {$order->order_number} ships from first.",
            default                                             => null,
        };
    }

    /**
     * Hold the stock for an order: one reservation per row, all of them or none. Holds for a
     * sales order are firm and do not run out.
     *
     * @param array $with what plan() takes, and: expected?: int (units the person was shown), short?: 'ask'|'backorder'|'cancel', from?: string
     *
     * @return array{held: int, holds: int, short: int, decided: int, numbers: string[]}
     */
    public static function allocate(SalesOrder $order, array $with = []): array
    {
        return DB::transaction(function () use ($order, $with) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order)) {
                throw new \RuntimeException($why);
            }
            $plan = self::plan($order, $with, true);
            if ($plan['issues']) {
                throw new \RuntimeException($plan['issues'][0]['message']);
            }
            if (isset($with['expected']) && (int) $with['expected'] > $plan['to_hold']) {
                throw new StaleOrder("Free stock changed while you were looking: {$plan['to_hold']} can be held now, not {$with['expected']}.");
            }
            foreach (self::holdsOf($order) as $hold) {
                if (self::isSoft($hold)) {
                    Holds::release($hold, null, 'Became a firm hold');
                } elseif (!empty($with['again']) && !$hold->pick_list_uuid && !data_get($hold->meta, 'transfer_uuid')) {
                    Holds::release($hold, null, 'Allocated again');
                }
            }
            foreach ($plan['lines'] as $line) {
                $gives = (int) array_sum(array_column($line['rows'], 'gives_way'));
                $gives > 0 && Holds::giveWay($line['product_uuid'], $line['variant_uuid'], $order->items->firstWhere('uuid', $line['uuid'])->warehouse_uuid ?? $order->warehouse_uuid, $gives, $order->order_number);
            }
            // what was let go may have come free on other rows than it was counted on
            $shown = $plan['to_hold'];
            $plan  = self::plan($order->unsetRelations(), array_diff_key($with, ['again' => 1]), true);
            if ($plan['to_hold'] - array_sum(array_map(fn ($line) => array_sum(array_column($line['rows'], 'gives_way')), $plan['lines'])) < $shown) {
                throw new StaleOrder('Free stock changed while this was being allocated. Look again and retry.');
            }
            $made = [];
            foreach ($plan['lines'] as $line) {
                foreach ($line['rows'] as $row) {
                    $row['take'] -= $row['gives_way'];
                    if ($row['take'] > 0) {
                        $made[] = self::hold($order, $line, $row);
                    }
                }
            }
            $holds = collect($made);
            $short = collect($plan['lines'])->where('short', '>', 0);
            if ($holds->isNotEmpty()) {
                Selling::log($order, 'Allocated', 'stock', array_filter(['units' => (int) $holds->sum('quantity'), 'holds' => $holds->count(), 'short' => (int) $short->sum('short'), 'rule' => $plan['rule'], 'from' => $with['from'] ?? null]));
            }
            $decided = 0;
            $answer  = $with['short'] ?? ($order->short_rule ?: PalletSettings::get('sales.short_rule', 'ask'));
            foreach ($short as $line) {
                $item = SalesOrderItem::where('uuid', $line['uuid'])->first();
                if ($answer !== 'ask' && !data_get($item->decision, 'kind')) {
                    Backorders::decide($order, $item, ['kind' => $answer === 'cancel' ? 'cancel' : 'partial', 'by_default' => true]);
                    $decided += $line['short'];
                }
            }

            return ['held' => (int) $holds->sum('quantity'), 'holds' => $holds->count(), 'short' => (int) $short->sum('short'), 'decided' => $decided, 'numbers' => $holds->pluck('number')->all(), 'elsewhere' => (int) $holds->where('warehouse_uuid', '!=', $order->warehouse_uuid)->sum('quantity')];
        });
    }

    private static function hold(SalesOrder $order, array $line, array $row): InventoryReservation
    {
        $stock = Inventory::where('uuid', $row['inventory_uuid'])->lockForUpdate()->firstOrFail();
        $hold  = InventoryReservation::create([
            'company_uuid'     => $order->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $stock->product_uuid, 'variant_uuid' => $stock->variant_uuid, 'inventory_uuid' => $stock->uuid, 'warehouse_uuid' => $stock->warehouse_uuid, 'batch_uuid' => $stock->batch_uuid,
            'sales_order_uuid' => $order->uuid, 'sales_order_item_uuid' => $line['uuid'], 'customer_uuid' => $order->customer_uuid, 'customer_type' => $order->customer_type, 'quantity' => $row['take'], 'status' => 'active', 'type' => 'hard',
            'meta'             => array_filter(['source' => 'pallet', 'never_expires' => true, 'ships_from' => $row['why'] === 'second' ? 'there' : null, 'after_count' => !empty($row['anyway']) ? data_get($row, 'count.number') : null]),
        ]);
        Holds::reserve($stock, (int) $row['take'], Holds::reference($hold) + ['reason' => "For {$order->order_number}", 'sales_order' => $order->order_number, 'sales_order_item_uuid' => $line['uuid'], 'available_after' => (int) $stock->available_quantity - (int) $row['take']]);
        $hold->logAuditEvent(AuditEventType::RESERVATION, 'Hold Created', 'created', null, ['units' => (int) $row['take'], 'type' => 'hard', 'sales_order' => $order->order_number]);

        return $hold;
    }

    /**
     * Stock came in: give it to the lines that were waiting for it, oldest order first.
     *
     * @param string[] $products
     *
     * @return array<int, array{order: string, held: int}>
     */
    public static function serveWaiting(string $company, array $products, ?string $from = null): array
    {
        $was    = session('company');
        $served = [];
        session(['company' => $company]);
        try {
            foreach (self::forCompany($company) as $entry) {
                $lines = collect($entry['lines'])->filter(fn ($line) => in_array($line['product_uuid'], $products, true) && $line['free'] > 0 && in_array(data_get($line['decision'], 'kind'), ['partial', 'complete', 'transfer'], true))->pluck('item_uuid')->all();
                if (!$lines) {
                    continue;
                }
                try {
                    $done                          = self::allocate(SalesOrder::where('uuid', $entry['uuid'])->firstOrFail(), ['lines' => $lines, 'short' => 'ask', 'from' => $from]);
                    $done['held'] > 0 && $served[] = ['order' => $entry['order_number'], 'held' => $done['held']];
                } catch (\RuntimeException $failed) {
                    // one order that cannot be served does not keep the others waiting
                    report($failed);
                }
            }
        } finally {
            session(['company' => $was]);
        }

        return $served;
    }

    /** Open purchase-order quantities per product, by expected date. */
    public static function incoming(string $companyUuid): array
    {
        $orders = PurchaseOrder::withOnly([])->where('company_uuid', $companyUuid)->whereIn('status', Warehouses::INCOMING_PURCHASE)->where('is_incoming', true)
            ->orderByRaw('expected_delivery_at is null, expected_delivery_at asc')->get(['uuid', 'public_id', 'order_number', 'expected_delivery_at']);
        $items  = PurchaseOrderItem::withOnly([])->whereIn('purchase_order_uuid', $orders->pluck('uuid'))->whereNull('deleted_at')->get(['purchase_order_uuid', 'product_uuid', 'variant_uuid', 'quantity', 'quantity_received', 'closed_short'])->groupBy('purchase_order_uuid');
        $result = [];
        foreach ($orders as $po) {
            foreach ($items[$po->uuid] ?? [] as $item) {
                $left = $item->outstanding_quantity;
                if ($left > 0) {
                    $result[$item->product_uuid . '|' . $item->variant_uuid][] = ['order' => $po->order_number, 'id' => $po->public_id, 'quantity' => $left, 'expected' => $po->expected_delivery_at];
                }
            }
        }

        return $result;
    }

    private static function key(?string $product, ?string $variant, ?string $warehouse): string
    {
        return "{$product}|{$variant}|{$warehouse}";
    }
}
