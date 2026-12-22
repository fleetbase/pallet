<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\Wave;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Walking a pick list: scanning, picking, finding a stop short, handing over, finishing.
 *
 * Picking moves no stock. The hold a stop was made from keeps its units until the shipment posts;
 * a short stop lets go of what was not found and holds the same number somewhere else, or nothing.
 */
class Picking
{
    public const REASONS = ['not_at_location', 'damaged', 'wrong_lot', 'expired', 'other'];

    public static function find(string $id): PickList
    {
        return PickList::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('pick_list_number', $id))->firstOrFail();
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function state(PickList $list): string
    {
        $items = $list->items;
        $short = $items->sum('quantity_short') - $items->whereNotNull('replaces_uuid')->sum('quantity_requested');

        return match (true) {
            in_array($list->status, Fulfilment::GONE_LISTS, true)                           => 'cancelled',
            $items->isEmpty()                                                               => 'empty',
            in_array($list->status, Fulfilment::DONE_LISTS, true)                           => $short > 0 || $items->contains(fn ($item) => $item->status === 'short' && !$item->quantity_short) ? 'short' : 'done',
            $items->contains('status', 'asked')                                             => 'asked',
            $list->status === 'in_progress'                                                 => $list->paused_at ? 'paused' : 'in_progress',
            default                                                                         => 'to_pick',
        };
    }

    /** Lists of one view of the list screen. */
    public static function only($query, ?string $view)
    {
        $items = fn ($where) => $where->selectRaw('1')->from('pallet_pick_list_items as i')->whereColumn('i.pick_list_uuid', 'pallet_pick_lists.uuid')->whereNull('i.deleted_at');
        // short for good: units that were not found and have no stop of their own
        $short = '(select coalesce(sum(i.quantity_short), 0) - coalesce(sum(case when i.replaces_uuid is null then 0 else i.quantity_requested end), 0) from pallet_pick_list_items i where i.pick_list_uuid = pallet_pick_lists.uuid and i.deleted_at is null)';
        $asked = fn ($where) => $items($where)->where('i.status', 'asked');

        return match ($view) {
            'to_pick'     => $query->whereIn('status', ['pending', 'released', 'assigned'])->whereExists($items),
            'in_progress' => $query->where('status', 'in_progress')->whereExists($items)->whereNotExists($asked),
            'short'       => $query->where(fn ($where) => $where->where(fn ($done) => $done->whereIn('status', Fulfilment::DONE_LISTS)->whereRaw("{$short} > 0"))->orWhere(fn ($open) => $open->where('status', 'in_progress')->whereExists($asked))),
            'done'        => $query->whereIn('status', Fulfilment::DONE_LISTS)->whereExists($items)->whereRaw("{$short} <= 0"),
            'empty'       => $query->whereNotIn('status', Fulfilment::GONE_LISTS)->whereNotExists($items),
            default       => $query->whereNotIn('status', Fulfilment::GONE_LISTS),
        };
    }

    public static function row(PickList $list): array
    {
        $items = $list->items;
        $extra = $items->whereNotNull('replaces_uuid');

        return [
            'uuid'  => $list->uuid, 'public_id' => $list->public_id, 'number' => $list->pick_list_number, 'state' => self::state($list), 'wave' => ($wave = $list->wave_uuid ? Wave::withOnly([])->where('uuid', $list->wave_uuid)->first() : null) ? ['id' => $wave->public_id, 'number' => $wave->wave_number, 'name' => $wave->name, 'cut_off_at' => StockControl::at($wave->cut_off_at), 'note' => $wave->notes] : null,
            'zone'  => self::zone($list), 'stops' => $items->count(), 'units' => (int) $items->sum('quantity_requested') - (int) $extra->sum('quantity_requested'), 'picked' => (int) $items->sum('quantity_picked'), 'short' => (int) $items->sum('quantity_short'), 'replaced' => (int) $extra->sum('quantity_requested'),
            'done'  => $items->whereNotNull('picked_at')->count(), 'picker' => StockControl::person($list->assigned_to_uuid), 'orders' => $items->pluck('sales_order_uuid')->push($list->sales_order_uuid)->filter()->unique()->count(), 'asked' => $items->where('status', 'asked')->count(), 'created_at' => StockControl::at($list->created_at),
        ];
    }

    private static function zone(PickList $list): ?array
    {
        $zone = Warehouses::zoneOf($list->zone) ?? (($all = $list->items->map(fn ($item) => $item->binLocation?->zone_uuid)->unique())->count() === 1 ? Warehouses::zoneOf($all->first()) : null);

        return $zone ? ['uuid' => $zone->uuid, 'code' => $zone->code ?: $zone->name, 'name' => $zone->name] : null;
    }

    /** A list with its route, for the document and for the screen it is walked from. */
    public static function show(PickList $list): array
    {
        $list->loadMissing(['items.product', 'items.variant', 'items.binLocation', 'items.inventory.batch', 'warehouse']);
        $items  = $list->items->sortBy([['sequence_number', 'asc'], ['id', 'asc']])->values();
        $orders = SalesOrder::withOnly(['customer'])->whereIn('uuid', $items->pluck('sales_order_uuid')->push($list->sales_order_uuid)->filter()->unique())->get()->keyBy('uuid');
        $aisles = $items->map(fn ($item) => $item->binLocation ? data_get(\Fleetbase\Pallet\Models\BinLocation::positionFor($item->binLocation), 'aisle') : null);

        return self::row($list) + [
            'status'         => $list->status, 'type' => $list->type, 'grouping' => ['zone' => 'zone', 'discrete' => 'order', 'batch' => 'batch'][$list->type] ?? $list->type, 'priority' => (int) $list->priority, 'tote' => $list->tote, 'station' => $list->station, 'notes' => $list->notes, 'warehouse' => ['uuid' => $list->warehouse_uuid, 'name' => $list->warehouse?->name],
            'started_at'     => StockControl::at($list->started_at), 'completed_at' => StockControl::at($list->completed_at), 'paused_at' => StockControl::at($list->paused_at), 'aisles' => $aisles->filter()->unique()->values()->all(),
            'sales_orders'   => $orders->values()->map(fn ($order) => Fulfilment::order($order))->all(),
            'route'          => $items->map(fn ($item, $at) => self::stop($item, $at + 1, $orders[$item->sales_order_uuid ?? $list->sales_order_uuid] ?? null))->all(),
            'exceptions'     => self::exceptions(collect([$list])), 'stations' => array_values((array) PalletSettings::get('fulfilment.stations')),
            'refusal'        => Fulfilment::refusal('pick sales-order'), 'edit_refusal' => Fulfilment::refusal('update pick-list'), 'decide_refusal' => Fulfilment::refusal('approve sales-order'),
        ];
    }

    private static function stop(PickListItem $item, int $at, ?SalesOrder $order): array
    {
        $place = $item->binLocation ? \Fleetbase\Pallet\Models\BinLocation::positionFor($item->binLocation) : null;

        return [
            'uuid'       => $item->uuid, 'at' => $at, 'state' => $item->status, 'is_done' => $item->picked_at !== null, 'is_skipped' => $item->skipped_at !== null, 'location' => StockControl::bin($item->binLocation), 'aisle' => $place['aisle'] ?? null, 'rack' => $place['rack'] ?? null, 'product' => Fulfilment::thing($item->product, $item->variant), 'lot' => $item->lot_number,
            'quantity'   => (int) $item->quantity_requested, 'picked' => (int) $item->quantity_picked, 'short' => (int) $item->quantity_short, 'reason' => $item->short_reason, 'is_added' => $item->replaces_uuid !== null, 'located_at' => StockControl::at($item->located_at), 'scanned_at' => StockControl::at($item->scanned_at), 'picked_at' => StockControl::at($item->picked_at),
            'picked_by'  => StockControl::person($item->picked_by_uuid)['name'] ?? null, 'order' => $order ? ['uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number, 'customer' => $order->customer?->name, 'on_hold' => $order->on_hold_at !== null] : null, 'asked' => data_get($item->meta, 'asked'),
            // the stock row, for the few who compare with what the system has there
            'there'      => (int) $item->inventory?->quantity,
        ];
    }

    /** What went wrong on lists, newest first. */
    public static function exceptions(Collection $lists): array
    {
        return $lists->flatMap(fn ($list) => $list->items->filter(fn ($item) => $item->quantity_short > 0 || $item->status === 'asked')->map(function ($item) use ($list) {
            $found = $list->items->where('replaces_uuid', $item->uuid);

            return [
                'uuid'     => $item->uuid, 'kind' => $item->status === 'asked' ? 'asked' : 'short', 'list' => $list->pick_list_number, 'list_id' => $list->public_id, 'units' => $item->status === 'asked' ? (int) $item->quantity_requested - (int) data_get($item->meta, 'asked.found') : (int) $item->quantity_short, 'sku' => $item->variant?->sku ?: $item->product?->sku, 'product' => $item->product?->name, 'location' => $item->binLocation?->bin_number,
                'reason'   => $item->short_reason ?: data_get($item->meta, 'asked.reason'), 'at' => StockControl::at($item->picked_at ?? data_get($item->meta, 'asked.at')), 'by' => StockControl::person($item->picked_by_uuid ?? data_get($item->meta, 'asked.by'))['name'] ?? null,
                'replaced' => $found->map(fn ($stop) => ['units' => (int) $stop->quantity_requested, 'location' => $stop->binLocation?->bin_number])->values()->all(), 'count' => data_get($item->meta, 'count'),
            ];
        }))->sortByDesc('at')->values()->all();
    }

    /* ── Making and giving out ────────────────────────────────────────── */

    /**
     * Pick lists without a wave: one per order and warehouse, from what it holds or can have.
     *
     * @return array{lists: array, skipped: array}
     */
    public static function make(array $orders, array $options = []): array
    {
        Fulfilment::allow('create pick-list');

        return DB::transaction(function () use ($orders, $options) {
            $made    = collect();
            $skipped = [];
            $found   = SalesOrder::where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $orders)->orWhereIn('public_id', $orders))->get();
            foreach ($found as $order) {
                $houses = $order->items->map(fn ($item) => $item->warehouse_uuid ?? $order->warehouse_uuid)->concat(OrderAllocation::holdsOf($order)->filter(fn ($hold) => data_get($hold->meta, 'ships_from') === 'there')->pluck('warehouse_uuid'))->filter()->unique();
                $lists  = $houses->flatMap(function ($uuid) use ($order, $options, &$skipped) {
                    $house   = Warehouses::find($uuid);
                    $built   = Waves::build($house, [$order->uuid], in_array($options['grouping'] ?? null, Waves::GROUPINGS, true) ? $options['grouping'] : 'order', ['pickers' => array_filter([$options['assigned_to_uuid'] ?? null])], ['priority' => $options['priority'] ?? null]);
                    $skipped = array_merge($skipped, $built['skipped']);

                    return $built['lists'];
                });
                $lists->isEmpty() && !collect($skipped)->contains('number', $order->order_number) && $skipped[] = ['number' => $order->order_number, 'why' => "Nothing on {$order->order_number} can be picked now."];
                $made                                                                                           = $made->concat($lists);
            }
            if ($made->isEmpty()) {
                throw new \RuntimeException($skipped ? implode(' ', array_column($skipped, 'why')) : 'Choose the orders to pick.');
            }

            return ['lists' => $made->map(fn ($list) => self::row($list))->values()->all(), 'skipped' => $skipped];
        });
    }

    /** Who walks it, the tote its units go in, and where it goes then. */
    public static function edit(PickList $list, array $data): PickList
    {
        Fulfilment::allow('update pick-list');
        if (!in_array($list->status, Fulfilment::OPEN_LISTS, true)) {
            throw new \RuntimeException("{$list->pick_list_number} is done.");
        }
        if (array_key_exists('assigned_to_uuid', $data)) {
            self::give($list, $data['assigned_to_uuid'] ?: null);
        }
        foreach (['tote', 'station'] as $field) {
            array_key_exists($field, $data) && $list->{$field} = trim((string) $data[$field]) ?: null;
        }
        is_numeric($data['priority'] ?? null) && $list->priority = min(10, max(1, (int) $data['priority']));
        $list->save();

        return $list;
    }

    private static function give(PickList $list, ?string $to): void
    {
        if ($to && !StockControl::staff()->contains('uuid', $to)) {
            throw new \RuntimeException('Choose somebody who works here.');
        }
        $was                    = StockControl::person($list->assigned_to_uuid)['name'] ?? null;
        $list->assigned_to_uuid = $to;
        $list->status           = $list->status === 'in_progress' ? 'in_progress' : ($to ? 'assigned' : 'pending');
        $list->save();
        $list->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Picker Changed', 'assigned', null, ['from' => $was, 'to' => StockControl::person($to)['name'] ?? null]);
    }

    public static function handOver(PickList $list, string $to): PickList
    {
        self::ready($list);
        self::give($list, $to);

        return $list;
    }

    private static function ready(PickList $list): void
    {
        Fulfilment::allow('pick sales-order');
        if ($list->status !== 'in_progress') {
            throw new \RuntimeException(in_array($list->status, Fulfilment::DONE_LISTS, true) ? "{$list->pick_list_number} is done." : "Start {$list->pick_list_number} first.");
        }
    }

    public static function start(PickList $list, array $data = []): PickList
    {
        Fulfilment::allow('pick sales-order');

        return DB::transaction(function () use ($list, $data) {
            $list = PickList::whereKey($list->getKey())->lockForUpdate()->firstOrFail();
            if ($list->status === 'in_progress') {
                $list->fill(['paused_at' => null])->save();

                return $list;
            }
            $list->status === 'released' && $list->status = 'assigned';
            $list->assigned_to_uuid ??= session('user');
            isset($data['tote']) && $list->tote = trim((string) $data['tote']) ?: $list->tote;
            $list->start();
            $list->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Picking Started', 'started');
            $wave = $list->wave_uuid ? Wave::where('uuid', $list->wave_uuid)->where('status', 'released')->first() : null;
            $wave?->fill(['status' => 'in_progress', 'started_at' => now()])->save();

            return $list;
        });
    }

    public static function pause(PickList $list): PickList
    {
        self::ready($list);
        $list->fill(['paused_at' => now()])->save();

        return $list;
    }

    /** Called off with nothing picked. Its orders keep their holds, which wait for another list. */
    public static function drop(PickList $list): void
    {
        $items = PickListItem::withOnly([])->where('pick_list_uuid', $list->uuid)->get();
        if ($items->sum('quantity_picked') > 0) {
            throw new \RuntimeException("Units on {$list->pick_list_number} have been picked, so it has to be finished.");
        }
        InventoryReservation::where('pick_list_uuid', $list->uuid)->where('status', 'active')->update(['pick_list_uuid' => null, 'allocated_at' => null]);
        $list->fill(['status' => 'cancelled'])->save();
        $list->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Pick List Cancelled', 'cancelled');
    }

    /* ── One stop ─────────────────────────────────────────────────────── */

    private static function item(PickList $list, string $id, bool $isOpen = true): PickListItem
    {
        $item = PickListItem::where('pick_list_uuid', $list->uuid)->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->lockForUpdate()->firstOrFail();
        if ($isOpen && $item->picked_at) {
            throw new \RuntimeException('This stop is done already.');
        }

        return $item;
    }

    /**
     * What a scan at a stop means. Only a right one is written down.
     *
     * @return array{result: string} `location`, `product`, `wrong_location`, `wrong_product`, `wrong_lot`, `location_first` or `unknown`
     */
    public static function scan(PickList $list, string $stop, string $code): array
    {
        self::ready($list);
        $item  = self::item($list, $stop);
        $item->loadMissing(['product', 'variant', 'binLocation']);
        $gs    = Gs1::read($code);
        $found = null;
        foreach ($gs && $gs['gtin'] ? Gs1::barcodes($gs['gtin']) : [$code] as $one) {
            $found = Scan::resolve($one, $list->warehouse_uuid);
            if ($found['kind']) {
                break;
            }
        }
        $record = $found['record'];
        if ($found['kind'] === 'location') {
            if ($record['uuid'] === $item->bin_location_uuid) {
                $item->fill(['located_at' => now()])->save();

                return ['result' => 'location', 'name' => $record['name'], 'stop' => $item->uuid];
            }
            $other = PickListItem::with('binLocation')->where('pick_list_uuid', $list->uuid)->whereNull('picked_at')->where('bin_location_uuid', $record['uuid'])->orderBy('sequence_number')->first();

            return ['result' => 'wrong_location', 'name' => $record['name'], 'wants' => $item->binLocation?->bin_number, 'stop' => $other?->uuid];
        }
        if (!in_array($found['kind'], ['product', 'variant', 'lot', 'stock'], true)) {
            return ['result' => 'unknown', 'code' => $code];
        }
        $product = $found['kind'] === 'product' ? $record['uuid'] : data_get($record, 'product.uuid');
        $variant = $found['kind'] === 'variant' ? $record['uuid'] : null;
        $lot     = $gs['lot'] ?? ($found['kind'] === 'lot' ? $record['name'] : null);
        $scanned = ['name' => $found['kind'] === 'product' ? $record['name'] : data_get($record, 'product.name'), 'sku' => $found['kind'] === 'variant' ? $record['sku'] : ($found['kind'] === 'product' ? $record['sku'] : data_get($record, 'product.sku')), 'lot' => $lot];
        $wants   = ['name' => $item->product?->name, 'sku' => $item->variant?->sku ?: $item->product?->sku, 'lot' => $item->lot_number];
        if ($product !== $item->product_uuid || ($found['kind'] === 'variant' && $variant !== $item->variant_uuid) || ($found['kind'] === 'product' && $item->variant_uuid)) {
            return ['result' => 'wrong_product', 'scanned' => $scanned, 'wants' => $wants, 'belongs' => self::belongs($list, $item, $product, $variant, $lot)];
        }
        if ($lot && $item->lot_number && $lot !== $item->lot_number) {
            return ['result' => 'wrong_lot', 'scanned' => $scanned, 'wants' => $wants, 'belongs' => self::belongs($list, $item, $product, $variant, $lot)];
        }
        if ($item->bin_location_uuid && !$item->located_at) {
            return ['result' => 'location_first', 'wants' => $item->binLocation?->bin_number];
        }
        $item->scanned_at || $item->fill(['scanned_at' => now(), 'meta' => array_merge((array) $item->meta, ['scanned' => $code])])->save();

        return ['result' => 'product', 'sku' => $wants['sku'], 'units' => $gs['count'] ?? 1];
    }

    /** Where something scanned by mistake goes: the open stop that wants it, here or on another list, else where it is kept. */
    private static function belongs(PickList $list, PickListItem $except, ?string $product, ?string $variant, ?string $lot): ?array
    {
        $open = PickListItem::with(['binLocation', 'pickList'])->where('product_uuid', $product)->when($variant, fn ($query) => $query->where('variant_uuid', $variant))->when($lot, fn ($query) => $query->where('lot_number', $lot))->where('uuid', '!=', $except->uuid)->whereNull('picked_at')
            ->whereHas('pickList', fn ($query) => $query->where('company_uuid', session('company'))->where('warehouse_uuid', $list->warehouse_uuid)->whereIn('status', Fulfilment::OPEN_LISTS))->orderByRaw('case when pick_list_uuid = ? then 0 else 1 end', [$list->uuid])->orderBy('sequence_number')->first();
        if ($open) {
            return ['stop' => (int) $open->sequence_number, 'is_here' => $open->pick_list_uuid === $list->uuid, 'list' => $open->pickList->pick_list_number, 'picker' => StockControl::person($open->pickList->assigned_to_uuid)['name'] ?? null, 'zone' => $open->binLocation?->zone?->code, 'location' => $open->binLocation?->bin_number];
        }
        $row = Inventory::with(['binLocation', 'batch'])->where('company_uuid', session('company'))->where('warehouse_uuid', $list->warehouse_uuid)->where('product_uuid', $product)->when($variant, fn ($query) => $query->where('variant_uuid', $variant))->where('quantity', '>', 0)->get()->first(fn ($row) => !$lot || StockControl::lot($row) === $lot);

        return $row?->binLocation ? ['stop' => null, 'location' => $row->binLocation->bin_number] : null;
    }

    public static function pick(PickList $list, string $stop, int $units): PickList
    {
        self::ready($list);

        return DB::transaction(function () use ($list, $stop, $units) {
            $item = self::item($list, $stop);
            if (!$item->scanned_at) {
                throw new \RuntimeException('Scan the product first, or type its SKU.');
            }
            if ($units !== (int) $item->quantity_requested) {
                throw new \RuntimeException($units > (int) $item->quantity_requested ? "This stop wants {$item->quantity_requested}. Put the rest back." : "This stop wants {$item->quantity_requested}. Choose Short when there are fewer.");
            }
            $item->fill(['quantity_picked' => $units, 'status' => 'picked', 'picked_at' => now(), 'picked_by_uuid' => session('user'), 'skipped_at' => null])->save();

            return $list;
        });
    }

    /** Leaves a stop for the end of the round. */
    public static function skip(PickList $list, string $stop): PickList
    {
        self::ready($list);
        self::item($list, $stop)->fill(['skipped_at' => now(), 'located_at' => null, 'scanned_at' => null])->save();

        return $list;
    }

    /* ── Short ────────────────────────────────────────────────────────── */

    /** Other rows the missing units could come from, after what earlier orders still need. */
    public static function elsewhere(PickList $list, PickListItem $item, int $units): array
    {
        $rows   = Holds::rows($item->product_uuid, $item->variant_uuid, $list->warehouse_uuid)->reject(fn ($row) => $row->uuid === $item->inventory_uuid)->load(['binLocation.zone', 'batch'])->values();
        $order  = $item->sales_order_uuid ?? $list->sales_order_uuid;
        $wanted = 0;
        foreach (OrderAllocation::forCompany(session('company')) as $entry) {
            if ($entry['uuid'] === $order) {
                break;
            }
            $wanted += (int) collect($entry['lines'])->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->where('warehouse_uuid', $list->warehouse_uuid)->sum('free');
        }
        // the rows at the end are left to the earlier orders, which take from the front
        $free  = max(0, (int) $rows->sum('available_quantity') - $wanted);
        $aisle = $item->binLocation ? \Fleetbase\Pallet\Models\BinLocation::positionFor($item->binLocation)['aisle'] : null;

        return $rows->map(function ($row) use (&$free, $units, $item, $aisle) {
            $take = min($units, (int) $row->available_quantity, $free);
            $near = $row->binLocation ? \Fleetbase\Pallet\Models\BinLocation::positionFor($row->binLocation)['aisle'] : null;

            return ['inventory_uuid' => $row->uuid, 'location' => $row->binLocation?->bin_number, 'lot' => StockControl::lot($row), 'is_same_lot' => StockControl::lot($row) === $item->lot_number, 'is_near' => $aisle !== null && $near === $aisle, 'free' => (int) $row->available_quantity, 'take' => $take, 'is_wanted' => $take < 1];
        })->sortByDesc(fn ($row) => ($row['take'] >= $units ? 4 : 0) + ($row['is_same_lot'] ? 2 : 0) + ($row['is_near'] ? 1 : 0))->take(4)->values()->all();
    }

    /** What the short dialog shows before anything is written. */
    public static function shortPlan(PickList $list, string $stop, int $found): array
    {
        $item    = PickListItem::with(['product', 'variant', 'binLocation'])->where('pick_list_uuid', $list->uuid)->where('uuid', $stop)->firstOrFail();
        $missing = max(0, (int) $item->quantity_requested - $found);
        $order   = SalesOrder::withOnly([])->where('uuid', $item->sales_order_uuid ?? $list->sales_order_uuid)->first();

        return ['wants' => (int) $item->quantity_requested, 'missing' => $missing, 'rows' => $missing ? self::elsewhere($list, $item, $missing) : [], 'order' => $order?->order_number, 'count' => StockMoves::openCounts(array_filter([$item->inventory_uuid]))[0]['number'] ?? null, 'can_ask' => count(Fulfilment::people('approve sales-order')) > 0, 'refusal' => Fulfilment::refusal('pick sales-order')];
    }

    /**
     * A stop with fewer units than it wants.
     *
     * @param array{found: int, reason: string, then: 'replace'|'leave'|'ask', from?: ?string, note?: ?string} $data
     */
    public static function short(PickList $list, string $stop, array $data): PickList
    {
        self::ready($list);

        return DB::transaction(function () use ($list, $stop, $data) {
            $item    = self::item($list, $stop);
            $found   = (int) ($data['found'] ?? -1);
            $reason  = $data['reason'] ?? null;
            $then    = $data['then'] ?? null;
            $missing = (int) $item->quantity_requested - $found;
            if ($found < 0 || $missing < 1) {
                throw new \RuntimeException("Enter fewer than {$item->quantity_requested}: that is what this stop wants.");
            }
            if (!in_array($reason, self::REASONS, true)) {
                throw new \RuntimeException('Say why it is short.');
            }
            if ($then === 'ask') {
                $item->fill(['status' => 'asked', 'meta' => array_merge((array) $item->meta, ['asked' => ['found' => $found, 'reason' => $reason, 'note' => trim((string) ($data['note'] ?? '')) ?: null, 'at' => now()->toIso8601String(), 'by' => session('user'), 'name' => StockControl::person(session('user'))['name'] ?? null]])])->save();
                Fulfilment::ask("Short stop · {$list->pick_list_number}", (StockControl::person(session('user'))['name'] ?? 'A picker') . " found {$found} of {$item->quantity_requested} {$item->product?->name} at " . ($item->binLocation?->bin_number ?? 'no location') . ' and asks what to do.', $list->public_id, 'console.pallet.operations.pick-lists.details');

                return $list;
            }
            if (!in_array($then, ['replace', 'leave'], true)) {
                throw new \RuntimeException('Say where the other ' . $missing . ' come from.');
            }
            // a stop somebody asked about is decided by whoever may approve sales orders
            $item->status === 'asked' && Fulfilment::allow('approve sales-order');
            $choice = $then === 'replace' ? collect(self::elsewhere($list, $item, $missing))->firstWhere('inventory_uuid', $data['from'] ?? null) : null;
            if ($then === 'replace' && (!$choice || $choice['take'] < 1)) {
                throw new \RuntimeException('Those units were taken meanwhile. Choose another location.');
            }
            $item->fill(['quantity_picked' => $found, 'quantity_short' => $missing, 'short_reason' => $reason, 'status' => 'short', 'picked_at' => now(), 'picked_by_uuid' => session('user'), 'skipped_at' => null, 'meta' => array_merge((array) $item->meta, ['short_reason' => $reason, 'short_by' => $missing])])->save();
            $hold  = InventoryReservation::where('uuid', $item->reservation_uuid ?? data_get($item->meta, 'reservation_uuid'))->where('status', 'active')->lockForUpdate()->first();
            $freed = $hold ? Holds::release($hold, min($missing, (int) $hold->quantity), "Short on {$list->pick_list_number}")['freed'] : 0;
            $count = self::count($list, $item);
            $freed > 0 && self::setAside($list, $item, $freed, $reason, $count);
            $count && $item->fill(['meta' => array_merge((array) $item->meta, ['count' => ['id' => $count->public_id, 'number' => $count->count_number]])])->save();
            $order = SalesOrder::where('uuid', $item->sales_order_uuid ?? $list->sales_order_uuid)->first();
            $take  = $choice ? (int) $choice['take'] : 0;
            if ($take) {
                self::replace($list, $item, $order, $choice['inventory_uuid'], $take);
            }
            $order && Selling::log($order, 'Short at picking', 'stock', ['list' => $list->pick_list_number, 'product' => $item->product?->name, 'units' => $missing, 'reason' => $reason, 'location' => $item->binLocation?->bin_number, 'replaced' => $take ?: null, 'from' => $choice['location'] ?? null]);
            if ($order && $missing > $take && ($line = SalesOrderItem::where('uuid', $item->sales_order_item_uuid)->first()) && !$line->decision) {
                $line->update(['decision' => ['kind' => 'partial', 'units' => $missing - $take, 'at' => now()->toIso8601String(), 'by' => session('user')]]);
            }

            return $list;
        });
    }

    /** Units that are not what they should be leave available: spoilt ones into quality control, missing ones on hold until the count says. */
    public static function setAside(PickList $list, PickListItem $item, int $units, string $reason, ?CycleCount $count): void
    {
        $row = Inventory::where('uuid', $item->inventory_uuid)->lockForUpdate()->first();
        if (!$row || ($units = min($units, (int) $row->available_quantity)) < 1) {
            return;
        }
        if (in_array($reason, ['damaged', 'expired'], true)) {
            Lots::quarantine($row, $units, ($reason === 'damaged' ? 'Damaged' : 'Expired') . ", found on {$list->pick_list_number}");
        } elseif ($count) {
            $hold = InventoryReservation::create(['company_uuid' => $list->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'quantity' => $units, 'status' => 'active', 'type' => 'hard', 'held_for' => "Not found, count {$count->count_number}", 'meta' => ['source' => 'pallet', 'never_expires' => true, 'count_uuid' => $count->uuid]]);
            Holds::reserve($row, $units, Holds::reference($hold) + ['reason' => "Not found on {$list->pick_list_number}"]);
        }
    }

    /** A count of the place, unless one is open already. A place that cannot be counted now does not stop the picker. */
    public static function count(PickList $list, PickListItem $item): ?CycleCount
    {
        if ($open = StockMoves::openCounts(array_filter([$item->inventory_uuid]))[0] ?? null) {
            return Counts::find($open['id']);
        }
        try {
            return DB::transaction(fn () => Counts::plan($list->warehouse, $item->bin_location_uuid ? ['kind' => 'locations', 'locations' => [$item->bin_location_uuid], 'source' => 'picking'] : ['kind' => 'products', 'products' => [$item->product_uuid], 'source' => 'picking'], [], ['type' => 'spot', 'due_at' => now()->addDay(), 'notes' => "Short on {$list->pick_list_number}"]));
        } catch (\Illuminate\Database\QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $cannot) {
            return null;
        }
    }

    /** Holds the units somewhere else for the same order and adds the stop, right after this one. */
    private static function replace(PickList $list, PickListItem $item, ?SalesOrder $order, string $from, int $units): PickListItem
    {
        $row  = Inventory::where('company_uuid', session('company'))->where('uuid', $from)->lockForUpdate()->firstOrFail();
        $hold = InventoryReservation::create([
            'company_uuid'     => $list->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'batch_uuid' => $row->batch_uuid, 'sales_order_uuid' => $order?->uuid, 'sales_order_item_uuid' => $item->sales_order_item_uuid,
            'customer_uuid'    => $order?->customer_uuid, 'customer_type' => $order?->customer_type, 'quantity' => $units, 'status' => 'active', 'type' => 'hard', 'meta' => ['source' => 'pallet', 'never_expires' => true],
        ]);
        Holds::reserve($row, $units, Holds::reference($hold) + ['reason' => "Instead of {$item->binLocation?->bin_number}, {$list->pick_list_number}"]);
        $at = (int) $item->sequence_number;
        PickListItem::where('pick_list_uuid', $list->uuid)->where('sequence_number', '>', $at)->increment('sequence_number');

        return Waves::stop($list, $hold, $item->sales_order_item_uuid, $at + 1, ['replaces_uuid' => $item->uuid]);
    }

    /** Counts that are over let go of what was kept aside for them: the figures say what is there. */
    public static function counted(CycleCount $count): void
    {
        if (in_array($count->status, ['completed', 'rejected', 'cancelled'], true)) {
            InventoryReservation::where('company_uuid', $count->company_uuid)->where('status', 'active')->where('meta->count_uuid', $count->uuid)->get()->each(fn ($hold) => Holds::release($hold, null, "Counted on {$count->count_number}"));
        }
    }

    /* ── Finishing ────────────────────────────────────────────────────── */

    public static function complete(PickList $list): PickList
    {
        self::ready($list);

        return DB::transaction(function () use ($list) {
            $list = PickList::whereKey($list->getKey())->lockForUpdate()->firstOrFail();
            if ($open = $list->items()->whereNull('picked_at')->count()) {
                throw new \RuntimeException($open === 1 ? 'One stop is not done yet.' : "{$open} stops are not done yet.");
            }
            $list->complete();
            $list->logAuditEvent(AuditEventType::WAVE_RELEASED, 'Picking Finished', 'completed', null, ['units' => (int) $list->items()->sum('quantity_picked')]);
            $orders = SalesOrder::whereIn('uuid', $list->items()->pluck('sales_order_uuid')->push($list->sales_order_uuid)->filter()->unique())->get();
            foreach (Fulfilment::progress($orders) as $uuid => $now) {
                $now['stage'] === 'to_pack' && Selling::log($orders->firstWhere('uuid', $uuid), 'Picked', 'stock', ['list' => $list->pick_list_number, 'units' => $now['picked']]);
            }

            return $list;
        });
    }

    /** What finishing it changed, and what is next for this person. */
    public static function summary(PickList $list): array
    {
        $show   = self::show($list);
        $orders = SalesOrder::withOnly(['customer'])->whereIn('uuid', array_column($show['sales_orders'], 'uuid'))->get();
        $stages = Fulfilment::progress($orders);
        $here   = $list->items->groupBy(fn ($item) => $item->sales_order_uuid ?? $list->sales_order_uuid)->map->sum('quantity_picked');
        $next   = PickList::withOnly([])->where('company_uuid', session('company'))->where('warehouse_uuid', $list->warehouse_uuid)->whereIn('status', Fulfilment::OPEN_LISTS)->has('items')->where(fn ($query) => $query->where('assigned_to_uuid', session('user'))->orWhereNull('assigned_to_uuid'))
            ->orderByRaw('case when assigned_to_uuid is null then 1 else 0 end')->orderByDesc('priority')->orderBy('id')->first();

        return $show + [
            'minutes' => $list->started_at && $list->completed_at ? max(1, (int) round(abs($list->started_at->diffInSeconds($list->completed_at)) / 60)) : null, 'added' => $list->items->whereNotNull('replaces_uuid')->count(),
            'counts'  => $list->items->map(fn ($item) => data_get($item->meta, 'count'))->filter()->unique('number')->values()->all(), 'next' => $next ? ['id' => $next->public_id, 'number' => $next->pick_list_number] : null,
            'ready'   => $orders->map(fn ($order) => Fulfilment::order($order) + ['stage' => $stages[$order->uuid]['stage'], 'units' => (int) ($here[$order->uuid] ?? 0)])->values()->all(),
        ];
    }
}
