<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PackageItem;
use Fleetbase\Pallet\Models\Packing as PackingRecord;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Packed cartons leaving. A shipment is made first and posted second: posting takes every unit
 * out of stock in one transaction, from the hold it was picked for, and writes nothing at all
 * when one of them is not there. What stopped it stays on the shipment until somebody decides.
 */
class Shipping
{
    /** A shipment can be taken back for this long after it posted. */
    public const UNDO_MINUTES = 10;

    public static function find(string $id): Shipment
    {
        return Shipment::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }

    /* ── The sheet ────────────────────────────────────────────────────── */

    /** Cartons of an order that are packed and on no shipment. */
    public static function ready(SalesOrder $order): Collection
    {
        return PackingRecord::where('sales_order_uuid', $order->uuid)->value('status') === 'finished' ? Packing::packages($order)->where('status', 'closed')->values() : collect();
    }

    public static function refusal(SalesOrder $order): ?string
    {
        return match (true) {
            in_array($order->status, ['draft', 'cancelled'], true)  => "{$order->order_number} is " . ($order->status === 'draft' ? 'a draft.' : 'cancelled.'),
            $order->on_hold_at !== null                             => "{$order->order_number} is on hold. Take it off hold first.",
            self::ready($order)->isEmpty()                          => "{$order->order_number} has nothing packed to ship.",
            default                                                 => Fulfilment::refusal('ship sales-order'),
        };
    }

    public static function sheet(SalesOrder $order): array
    {
        $order->loadMissing(['customer', 'warehouse.place', 'items']);
        $packages = self::ready($order);
        $address  = (array) $order->ship_to;
        $contact  = Backorders::contact($order);
        $units    = $packages->flatMap->items;
        $sizes    = $packages->map(fn ($package) => Fulfilment::box($package)['volume']);

        return [
            'order'     => Fulfilment::order($order) + ['ship_to' => ['name' => $address['name'] ?? $order->customer?->name, 'line' => Fulfilment::place($address), 'phone' => $address['phone'] ?? $contact['phone'] ?? null, 'point' => self::point($address)], 'contact' => $contact, 'warehouse' => Fulfilment::warehouse($order->warehouse), 'currency' => $order->currency ?: PalletSettings::currency(), 'shipping' => $order->shipping],
            'packages'  => $packages->map(fn ($package) => Packing::package($package, $order))->all(), 'units' => (int) $units->sum('quantity'), 'weight' => round((float) $packages->sum('weight'), 3), 'volume' => $sizes->contains(null) ? null : round($sizes->sum(), 3),
            'methods'   => Delivery::isOn() ? Selling::METHODS : array_values(array_diff(Selling::METHODS, ['own_fleet'])), 'carriers' => CarrierShipping::forSheet($order), 'docks' => self::docks($order->warehouse), 'stock_leaves' => PalletSettings::get('fulfilment.stock_leaves', 'collection'),
            'movements' => $units->groupBy(fn ($item) => $item->variant?->sku ?: $item->product?->sku ?: $item->product?->name)->map(fn ($same, $sku) => ['sku' => $sku, 'units' => (int) $same->sum('quantity')])->values()->all(), 'holds' => $units->pluck('reservation_uuid')->filter()->unique()->count(),
            'writes'    => Extensions::collect(Extensions::SHIPPING_WRITES, $order, null)->values()->all(), 'near' => Delivery::isOn() ? self::near($order) : [], 'fleet_refusal' => Delivery::isOn() ? Delivery::refusal($order) : null, 'fleet' => Delivery::isOn() ? Delivery::preview($order) : null, 'refusal' => self::refusal($order),
            'left'      => (int) $order->items->sum(fn ($item) => OrderAllocation::outstanding($item)) - (int) $units->sum('quantity'),
        ];
    }

    private static function point(array $address): ?array
    {
        return is_numeric($address['lat'] ?? null) && is_numeric($address['lng'] ?? null) ? ['lat' => (float) $address['lat'], 'lng' => (float) $address['lng']] : null;
    }

    /** Docks a van can be sent to. */
    private static function docks(?Warehouse $warehouse): array
    {
        return $warehouse ? $warehouse->docks()->orderBy('dock_number')->pluck('dock_number')->filter()->values()->all() : [];
    }

    /** Other packed orders that go out with our own drivers to the same part of town. */
    private static function near(SalesOrder $order): array
    {
        $mine = (array) $order->ship_to;
        $code = substr((string) ($mine['postcode'] ?? ''), 0, 2);
        if (!$code && empty($mine['city'])) {
            return [];
        }
        $ids = PackingRecord::where('company_uuid', session('company'))->where('status', 'finished')->where('sales_order_uuid', '!=', $order->uuid)->pluck('sales_order_uuid');

        return SalesOrder::withOnly(['customer'])->whereIn('uuid', $ids)->whereIn('status', OrderAllocation::OPEN)->where('warehouse_uuid', $order->warehouse_uuid)->whereNull('on_hold_at')->where(fn ($where) => $where->where('delivery_method', 'own_fleet')->orWhereNull('delivery_method'))->get()
            ->filter(fn ($other) => $code ? str_starts_with((string) data_get($other->ship_to, 'postcode'), $code) : strcasecmp((string) data_get($other->ship_to, 'city'), $mine['city']) === 0)->filter(fn ($other) => self::ready($other)->isNotEmpty())->take(5)
            ->map(fn ($other) => Fulfilment::order($other) + ['cartons' => self::ready($other)->count()])->values()->all();
    }

    /* ── Shipping ─────────────────────────────────────────────────────── */

    /**
     * Makes the shipment and posts it, unless our own driver still has to collect it. With `rate` (one that
     * CarrierShipping::rates() gave) the carrier is booked first, outside any transaction: when it refuses, the
     * shipment is taken back, the cartons wait packed, and nothing has left stock.
     *
     * @param array{method: string, rate?: ?string, carrier?: ?string, service?: ?string, price?: ?float, tracking_number?: ?string, tracking_url?: ?string, insured?: ?float, ship_on?: ?string, expected_at?: ?string, window_start?: ?string, window_end?: ?string, dock?: ?string, post_at?: ?string, pod?: ?string, with?: string[], packages?: string[]} $data
     */
    public static function ship(SalesOrder $order, array $data): Shipment
    {
        if ($why = self::refusal($order)) {
            throw new \RuntimeException($why);
        }
        $method = $data['method'] ?? null;
        if (!in_array($method, Selling::METHODS, true) || ($method === 'own_fleet' && !Delivery::isOn())) {
            throw new \RuntimeException('Choose how it goes out.');
        }
        $shipment = DB::transaction(fn () => self::make($order, $data));
        if ($shipment->carrier_state === 'booking') {
            try {
                $shipment = CarrierShipping::book($shipment);
            } catch (CarrierUnanswered $unanswered) {
                // the carrier may have it: the shipment stays, waiting, to be booked again under the same reference
                Selling::log($order, 'Carrier did not answer', 'status', ['shipment' => $shipment->number, 'carrier' => $shipment->carrier], $unanswered->getMessage());
                throw $unanswered;
            } catch (\RuntimeException $refused) {
                DB::transaction(fn () => self::loose($shipment->fill(['carrier_state' => 'failed'])));
                Selling::log($order, 'Carrier booking failed', 'status', ['shipment' => $shipment->number, 'carrier' => $shipment->carrier], $refused->getMessage());
                throw $refused;
            }
        }
        foreach ($method === 'own_fleet' ? (array) ($data['with'] ?? []) : [] as $id) {
            $other = Selling::find($id);
            self::refusal($other) === null && self::leave(DB::transaction(fn () => self::make($other, array_diff_key($data, ['packages' => 1]))));
        }

        return self::leave($shipment);
    }

    /** Posts what leaves now. A delivery that was there already can be on its way, or done. */
    private static function leave(Shipment $shipment): Shipment
    {
        if ($shipment->post_at === 'now') {
            return self::post($shipment);
        }
        if (Delivery::isShared($shipment) && ($fleet = Delivery::find($shipment->fleetops_order_uuid)) && ($fleet->started || $fleet->status === 'completed')) {
            Delivery::changed($fleet);
        }

        return $shipment->refresh();
    }

    private static function make(SalesOrder $order, array $data): Shipment
    {
        $order    = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
        $packages = self::ready($order)->when(!empty($data['packages']), fn ($all) => $all->whereIn('uuid', $data['packages']));
        if ($packages->isEmpty()) {
            throw new \RuntimeException("{$order->order_number} has nothing packed to ship.");
        }
        $text     = fn ($key) => trim((string) ($data[$key] ?? '')) ?: null;
        $number   = fn ($key) => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        $date     = fn ($key) => $text($key) ? Carbon::parse($data[$key]) : null;
        $method   = $data['method'];
        // a rate of a connected carrier, as it was quoted; without one the carrier is typed
        $booked   = $method === 'carrier' && is_string($data['rate'] ?? null) && $data['rate'] !== '' ? CarrierShipping::chosen($data['rate'], $order, $packages) : null;
        $carrier  = $booked ? CarrierShipping::fields($booked) : [];
        // a courier comes for it: until then it waits, unless stock is set to leave at once
        $waits    = $method === 'own_fleet' ? ($data['post_at'] ?? null) !== 'now' : ($booked && $booked['profile']->isCourier() && PalletSettings::get('fulfilment.stock_leaves', 'collection') !== 'now');
        if ($method === 'carrier' && !$booked && !$text('carrier')) {
            throw new \RuntimeException('Say which carrier takes it.');
        }
        $shipment = Shipment::create([
            'company_uuid'    => $order->company_uuid, 'number' => Fulfilment::next('SHP-', 'pallet_shipments'), 'sales_order_uuid' => $order->uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'customer_uuid' => $order->customer_uuid, 'status' => 'waiting', 'method' => $method, 'post_at' => $waits ? 'collection' : 'now',
            'carrier'         => $method === 'carrier' ? ($booked ? $carrier['carrier'] : $text('carrier')) : null, 'service' => $method === 'carrier' ? ($booked ? $carrier['service'] : $text('service')) : null, 'price' => $method === 'carrier' ? ($booked ? $carrier['price'] : $number('price')) : null, 'currency' => $booked ? $carrier['currency'] : ($order->currency ?: PalletSettings::currency()), 'insured' => $number('insured'),
            'tracking_number' => $booked ? null : $text('tracking_number'), 'tracking_url' => $booked ? null : $text('tracking_url'),
            'ship_on'         => $date('ship_on') ?? now(), 'expected_at' => ($booked['arrives_at'] ?? null) ? Carbon::parse($booked['arrives_at']) : $date('expected_at'), 'window_start' => $date('window_start'), 'window_end' => $date('window_end'), 'dock' => $text('dock'), 'units' => (int) $packages->flatMap->items->sum('quantity'), 'created_by_uuid' => session('user'),
            'meta'            => array_filter(['pod' => $text('pod')]),
        ] + ($booked ? array_diff_key($carrier, ['carrier' => 1, 'service' => 1, 'price' => 1, 'currency' => 1]) : []));
        Package::whereIn('uuid', $packages->pluck('uuid'))->update(['shipment_uuid' => $shipment->uuid]);
        if ($method === 'own_fleet') {
            $shipment->update(['fleetops_order_uuid' => Delivery::create($order, $shipment, $packages)->uuid]);
        }
        if ($shipment->post_at === 'collection' && !$booked) {
            Selling::log($order, 'Handed over', 'status', ['shipment' => $shipment->number, 'units' => $shipment->units]);
        }

        return $shipment->refresh();
    }

    /* ── Posting ──────────────────────────────────────────────────────── */

    /**
     * Takes a shipment's units out of stock. What is missing is written on the shipment, which
     * then waits; nothing else is changed.
     *
     * @param array{from?: array<string, string>, anyway?: bool} $how `from`: another row per package item; `anyway`: put the missing units back on first
     */
    public static function post(Shipment $shipment, array $how = []): Shipment
    {
        if ($shipment->posted_at) {
            return $shipment;
        }
        if ($shipment->status === 'cancelled') {
            throw new \RuntimeException("{$shipment->number} was cancelled.");
        }
        $gaps = [];
        try {
            DB::transaction(function () use ($shipment, $how, &$gaps) {
                $shipment = Shipment::whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
                if ($shipment->posted_at) {
                    return;
                }
                $order = SalesOrder::where('uuid', $shipment->sales_order_uuid)->lockForUpdate()->firstOrFail();
                $items = PackageItem::with(['package', 'product', 'variant'])->whereIn('package_uuid', Package::where('shipment_uuid', $shipment->uuid)->pluck('uuid'))->orderBy('id')->get();
                foreach ($items as $item) {
                    $gap            = self::take($order, $shipment, $item, $how);
                    $gap && $gaps[] = $gap;
                }
                if ($gaps) {
                    // undoes what was taken already
                    throw new \RuntimeException('gap');
                }
                self::count($order, $items, 1);
                $shipment->fill(['status' => 'shipped', 'posted_at' => now(), 'posted_by_uuid' => session('user'), 'problem' => null, 'approval' => $shipment->approval ? ['status' => 'done'] + (array) $shipment->approval : null])->save();
                Selling::log($order, 'Shipped', 'stock', ['shipment' => $shipment->number, 'units' => $shipment->units, 'method' => $shipment->method, 'carrier' => $shipment->carrier]);
            });
        } catch (\RuntimeException $stopped) {
            if (!$gaps) {
                throw $stopped;
            }
            $shipment->refresh()->fill(['status' => 'held', 'problem' => ['at' => now()->toIso8601String(), 'gaps' => $gaps]])->save();
            Selling::log($shipment->salesOrder, 'Could not post', 'stock', ['shipment' => $shipment->number, 'gaps' => count($gaps)]);

            return $shipment;
        }
        $shipment->refresh();
        self::tell($shipment, 'shipped');

        return $shipment;
    }

    /** One carton line out of stock, or what is missing for it. */
    private static function take(SalesOrder $order, Shipment $shipment, PackageItem $item, array $how): ?array
    {
        $need  = (int) $item->quantity;
        $meta  = ['reference_type' => 'sales_order', 'reference' => $order->public_id, 'reference_number' => $order->order_number ?: $order->public_id, 'sales_order_uuid' => $order->uuid, 'sales_order_item_uuid' => $item->sales_order_item_uuid, 'shipment_uuid' => $shipment->uuid, 'shipment' => $shipment->number, 'package' => $item->package?->number];
        $moves = [];
        $row   = Inventory::where('uuid', $item->inventory_uuid)->lockForUpdate()->first();
        $hold  = $item->reservation_uuid ? InventoryReservation::where('uuid', $item->reservation_uuid)->where('status', 'active')->lockForUpdate()->first() : null;
        $take  = function (Inventory $from, int $units, ?InventoryReservation $by) use (&$moves, $meta) {
            if ($units < 1) {
                return;
            }
            $was = $by ? ['hold' => $by->uuid, 'held' => (int) $by->quantity] : [];
            if ($by ? !$from->commitReserved($units, $meta) : !$from->deduct($units, 'fulfilled', $meta)) {
                throw new \RuntimeException("{$from->product?->name} at " . ($from->binLocation?->bin_number ?? 'no location') . ' changed while this posted. Try again.');
            }
            $by?->consume($units);
            $moves[] = ['row' => $from->uuid, 'units' => $units] + $was;
        };
        $held = $row && $hold ? min($need, (int) $hold->quantity, Holds::backing($hold, $row), (int) $row->quantity) : 0;
        $held > 0 && $take($row, $held, $hold);
        $left = $need - $held;
        // a list made before stops kept their hold: whatever this order holds of it, then what is free
        if ($left > 0 && !$item->reservation_uuid && ($line = SalesOrderItem::where('uuid', $item->sales_order_item_uuid)->first() ?? $order->items->first(fn ($one) => $one->product_uuid === $item->product_uuid && $one->variant_uuid === $item->variant_uuid))) {
            $plan = OrderFulfilment::plan($order, $line, $left, $item->inventory_uuid);
            foreach ($plan->isCovered() ? $plan->steps : [] as $step) {
                $step['hold'] || !$step['reserved'] ? $take($step['inventory'], $step['quantity'], $step['hold']) : $step['inventory']->commitReserved($step['quantity'], $meta);
                $left -= $step['quantity'];
            }
        }
        $other = $how['from'][$item->uuid] ?? null;
        if ($left > 0 && $other) {
            $from = Inventory::where('company_uuid', $order->company_uuid)->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->where('uuid', $other)->lockForUpdate()->first();
            if ($from && (int) $from->available_quantity >= $left) {
                $take($from, $left, null);
                $left = 0;
            }
        }
        if ($left > 0 && !empty($how['anyway']) && $row) {
            // the units are in the carton, so what the system has there is wrong: put it right, then ship
            StockControl::change($row, $left, 'adjusted', ['reason' => "In the carton of {$shipment->number}, missing here", 'reference_number' => $shipment->number, 'shipment_uuid' => $shipment->uuid]);
            $take($row, $left, null);
            $moves[array_key_last($moves)]['added'] = $left;
            $left                                   = 0;
        }
        if ($left > 0) {
            return self::gap($order, $item, $row, $need, $left);
        }
        $item->fill(['movement' => 'shipped', 'meta' => array_merge((array) $item->meta, ['moves' => $moves])])->save();

        return null;
    }

    /** Why units in a carton are not there any more: the movement that took them, and where else there are some. */
    private static function gap(SalesOrder $order, PackageItem $item, ?Inventory $row, int $need, int $gap): array
    {
        $picked = PickListItem::with('pickList')->where('uuid', $item->pick_list_item_uuid)->first();
        $cause  = $row ? StockTransaction::withOnly([])->where('inventory_uuid', $row->uuid)->where(fn ($query) => $query->where('quantity', '<', 0)->orWhere('transaction_type', 'released'))->when($picked?->picked_at, fn ($query, $at) => $query->where('created_at', '>=', $at))->orderByDesc('id')->limit(5)->get()->first(fn ($row) => data_get($row->meta, 'shipment_uuid') !== $item->package?->shipment_uuid) : null;
        $rows   = Holds::rows($item->product_uuid, $item->variant_uuid, $row?->warehouse_uuid ?? $order->warehouse_uuid)->reject(fn ($other) => $other->uuid === $row?->uuid || (int) $other->available_quantity < $gap)->load(['binLocation', 'batch'])->sortByDesc(fn ($other) => StockControl::lot($other) === $item->lot_number ? 1 : 0)->take(3);

        return [
            'item'      => $item->uuid, 'name' => Fulfilment::thing($item->product, $item->variant)['name'], 'product_id' => $item->product?->public_id, 'sku' => $item->variant?->sku ?: $item->product?->sku, 'lot' => $item->lot_number, 'location' => StockControl::bin($row?->binLocation), 'carton' => $item->package?->number, 'packed' => $need, 'there' => $need - $gap, 'gap' => $gap,
            'picked_at' => StockControl::at($picked?->picked_at), 'list' => $picked?->pickList?->pick_list_number, 'cause' => $cause ? ['type' => $cause->transaction_type, 'at' => StockControl::at($cause->created_at), 'reference' => data_get($cause->meta, 'reference_number') ?? data_get($cause->meta, 'reason'), 'by' => StockControl::person($cause->created_by_uuid)['name'] ?? null] : null,
            'rows'      => $rows->map(fn ($other) => ['inventory_uuid' => $other->uuid, 'location' => $other->binLocation?->bin_number, 'lot' => StockControl::lot($other), 'is_same_lot' => StockControl::lot($other) === $item->lot_number, 'free' => (int) $other->available_quantity])->values()->all(),
        ];
    }

    /** What the order's lines and status become when units ship, or (`-1`) when they come back. */
    private static function count(SalesOrder $order, Collection $items, int $way): void
    {
        $order->load('items');
        $done = [];
        foreach ($items->groupBy(fn ($item) => $item->sales_order_item_uuid ?? $order->items->first(fn ($one) => $one->product_uuid === $item->product_uuid && $one->variant_uuid === $item->variant_uuid)?->uuid) as $uuid => $same) {
            $line = $order->items->firstWhere('uuid', $uuid);
            if (!$line) {
                continue;
            }
            $units                    = (int) $same->sum('quantity');
            $line->quantity_fulfilled = max(0, (int) $line->quantity_fulfilled + $way * $units);
            $line->fulfilled_at       = $line->quantity_fulfilled > 0 ? now() : null;
            $line->inventory_uuid     = $same[0]->inventory_uuid;
            $line->status             = OrderAllocation::outstanding($line) === 0 ? 'fulfilled' : ($line->quantity_fulfilled > 0 ? 'partial' : 'pending');
            $line->save();
            $done[] = ['item_uuid' => $line->uuid, 'quantity_fulfilled' => $units, 'inventory_uuid' => $line->inventory_uuid, 'status' => $line->status];
        }
        if ($way < 0) {
            $order->update(['status' => $order->items->sum('quantity_fulfilled') > 0 ? 'partial' : 'processing']);
        } elseif ($order->items->every(fn ($line) => OrderAllocation::outstanding($line) === 0)) {
            $order->markAsFulfilled($done);
        } else {
            $order->markAsPartiallyFulfilled($done);
        }
    }

    /** Tells other extensions: `shipped`, `delivered` or `undone` after stock was written; `booked`, `voided` and `tracking` when a carrier's booking changed. */
    public static function tell(Shipment $shipment, string $event): void
    {
        foreach (Extensions::all(Extensions::SHIPMENT_EVENTS) as $listener) {
            try {
                $listener($shipment, $event);
            } catch (\Throwable $failed) {
                report($failed);
            }
        }
    }

    /* ── When it could not post ───────────────────────────────────────── */

    /**
     * @param array{then: 'another'|'anyway'|'hold'|'ask', from?: array<string, string>, note?: ?string} $data
     */
    public static function settle(Shipment $shipment, array $data): Shipment
    {
        Fulfilment::allow('ship sales-order');
        if ($shipment->posted_at) {
            throw new \RuntimeException("{$shipment->number} has posted.");
        }
        switch ($data['then'] ?? null) {
            case 'another':
                return self::post($shipment, ['from' => (array) ($data['from'] ?? [])]);
            case 'anyway':
                Fulfilment::allow('approve sales-order');
                $rows     = PackageItem::whereIn('uuid', array_column((array) data_get($shipment->problem, 'gaps'), 'item'))->get();
                $shipment = self::post($shipment, ['anyway' => true]);
                $shipment->posted_at && self::recount($shipment, $rows);

                return $shipment;
            case 'ask':
                $shipment->update(['approval' => ['status' => 'asked', 'at' => now()->toIso8601String(), 'by' => session('user'), 'name' => $name = StockControl::person(session('user'))['name'] ?? null, 'note' => trim((string) ($data['note'] ?? '')) ?: null]]);
                $order = $shipment->salesOrder;
                Fulfilment::ask("Shipment cannot post · {$order->order_number}", ($name ?? 'Somebody') . " asks you to post {$shipment->number} although Pallet misses some of its units.", $order->public_id, 'console.pallet.orders.sales-orders.details');
                Selling::log($order, 'Approval asked', 'status', ['kind' => 'shipment', 'shipment' => $shipment->number], data_get($shipment->approval, 'note'));

                return $shipment;
            case 'retry':
                return self::post($shipment);
            case 'hold':
                return $shipment;
        }
        throw new \RuntimeException('Choose what to do.');
    }

    private static function recount(Shipment $shipment, Collection $items): void
    {
        $rows = Inventory::whereIn('uuid', $items->pluck('inventory_uuid'))->get();
        $bins = $rows->pluck('bin_location_uuid')->filter()->unique()->values()->all();
        if (!$shipment->warehouse || $rows->isEmpty() || StockMoves::openCounts($rows->pluck('uuid')->all())) {
            return;
        }
        try {
            $count = DB::transaction(fn () => Counts::plan($shipment->warehouse, $bins ? ['kind' => 'locations', 'locations' => $bins, 'source' => 'shipping'] : ['kind' => 'products', 'products' => $rows->pluck('product_uuid')->unique()->all(), 'source' => 'shipping'], [], ['type' => 'spot', 'due_at' => now()->addDay(), 'notes' => "Units missing for {$shipment->number}"]));
            $shipment->update(['meta' => array_merge((array) $shipment->meta, ['count' => $count instanceof CycleCount ? ['id' => $count->public_id, 'number' => $count->count_number] : null])]);
        } catch (\Illuminate\Database\QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException) {
            // the place cannot be counted now; the shipment is out either way
        }
    }

    /* ── Afterwards ───────────────────────────────────────────────────── */

    /** The driver has it. */
    public static function collected(Shipment $shipment): Shipment
    {
        Fulfilment::allow('ship sales-order');

        return self::post($shipment);
    }

    public static function delivered(Shipment $shipment, bool $isChecked = true): Shipment
    {
        $isChecked && Fulfilment::allow('ship sales-order');
        if (!$shipment->posted_at) {
            throw new \RuntimeException("{$shipment->number} has not left yet.");
        }
        if (!$shipment->delivered_at) {
            $shipment->fill(['status' => 'delivered', 'delivered_at' => now()])->save();
            Selling::log($shipment->salesOrder, 'Delivered', 'status', ['shipment' => $shipment->number]);
            self::tell($shipment, 'delivered');
        }

        return $shipment;
    }

    public static function undoRefusal(Shipment $shipment): ?string
    {
        return match (true) {
            !$shipment->posted_at                                                           => "{$shipment->number} has not posted.",
            $shipment->delivered_at !== null                                                => "{$shipment->number} was delivered.",
            CarrierShipping::isBooked($shipment)                                            => "It is booked with {$shipment->carrier}. Void that booking first.",
            $shipment->posted_at->lt(now()->subMinutes(self::UNDO_MINUTES))                 => 'It is too late to undo this. Units that come back are a return.',
            $shipment->fleetops_order_uuid && Delivery::isMoving($shipment)                 => 'Its Fleet-Ops order is under way.',
            default                                                                         => Fulfilment::refusal('ship sales-order'),
        };
    }

    /** Puts units back where they were taken from, with the hold they were taken by. */
    public static function undo(Shipment $shipment): Shipment
    {
        $shipment = DB::transaction(function () use ($shipment) {
            $shipment = Shipment::whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            if ($why = self::undoRefusal($shipment)) {
                throw new \RuntimeException($why);
            }
            $order = SalesOrder::where('uuid', $shipment->sales_order_uuid)->lockForUpdate()->firstOrFail();
            $items = PackageItem::with('package')->whereIn('package_uuid', Package::where('shipment_uuid', $shipment->uuid)->pluck('uuid'))->get();
            foreach ($items as $item) {
                foreach ((array) data_get($item->meta, 'moves') as $move) {
                    $row   = Inventory::where('uuid', $move['row'])->lockForUpdate()->firstOrFail();
                    $units = (int) $move['units'];
                    StockControl::change($row, $units, isset($move['hold']) ? 'fulfilled_reserved' : 'fulfilled', ['reason' => "{$shipment->number} undone", 'reference_number' => $order->order_number, 'sales_order_uuid' => $order->uuid, 'shipment_uuid' => $shipment->uuid]);
                    if (!empty($move['added'])) {
                        StockControl::change($row, -1 * (int) $move['added'], 'adjusted', ['reason' => "{$shipment->number} undone", 'shipment_uuid' => $shipment->uuid]);
                    }
                    $hold = isset($move['hold']) ? InventoryReservation::where('uuid', $move['hold'])->lockForUpdate()->first() : null;
                    if ($hold) {
                        $row->reserved_quantity += $units;
                        $row->syncAvailableQuantity();
                        $row->save();
                        $hold->fill($hold->status === 'fulfilled' ? ['status' => 'active', 'quantity' => $units] : ['quantity' => (int) $hold->quantity + $units])->save();
                    }
                }
                $item->fill(['movement' => null, 'meta' => array_diff_key((array) $item->meta, ['moves' => 1])])->save();
            }
            self::count($order, $items, -1);
            self::loose($shipment);
            Selling::log($order, 'Shipment undone', 'stock', ['shipment' => $shipment->number, 'units' => $shipment->units]);

            return $shipment;
        });
        self::tell($shipment, 'undone');

        return $shipment;
    }

    /** The cartons wait for another shipment. */
    private static function loose(Shipment $shipment): void
    {
        $shipment->fleetops_order_uuid && Delivery::cancel($shipment);
        Package::where('shipment_uuid', $shipment->uuid)->update(['shipment_uuid' => null]);
        $shipment->fill(['status' => 'cancelled'])->save();
    }

    public static function cancel(Shipment $shipment): Shipment
    {
        Fulfilment::allow('ship sales-order');

        return DB::transaction(function () use ($shipment) {
            $shipment = Shipment::whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            if ($shipment->posted_at || $shipment->status === 'cancelled') {
                throw new \RuntimeException("{$shipment->number} " . ($shipment->posted_at ? 'has left already.' : 'is cancelled already.'));
            }
            if ($shipment->fleetops_order_uuid && Delivery::isMoving($shipment)) {
                throw new \RuntimeException('A driver is on the way for it. Cancel the order in Fleet-Ops first.');
            }
            if (CarrierShipping::isBooked($shipment)) {
                throw new \RuntimeException("It is booked with {$shipment->carrier}. Void that booking first.");
            }
            self::loose($shipment);
            Selling::log($shipment->salesOrder, 'Shipment cancelled', 'status', ['shipment' => $shipment->number]);

            return $shipment;
        });
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function show(Shipment $shipment): array
    {
        $packages = Package::with(['items.product', 'items.variant'])->where('shipment_uuid', $shipment->uuid)->orderBy('number')->get();
        $order    = $shipment->salesOrder;

        return [
            'uuid'         => $shipment->uuid, 'id' => $shipment->public_id, 'number' => $shipment->number, 'status' => $shipment->status, 'method' => $shipment->method, 'post_at' => $shipment->post_at, 'carrier' => $shipment->carrier, 'service' => $shipment->service, 'tracking_number' => $shipment->tracking_number, 'tracking_url' => $shipment->tracking_url, 'booking' => CarrierShipping::shown($shipment), 'book_refusal' => $shipment->method === 'carrier' ? CarrierShipping::bookRefusal($shipment) : null, 'is_abroad' => $shipment->method === 'carrier' && CarrierShipping::isAbroad($order),
            'price'        => $shipment->price === null ? null : (float) $shipment->price, 'insured' => $shipment->insured === null ? null : (float) $shipment->insured, 'currency' => $shipment->currency, 'ship_on' => StockControl::at($shipment->ship_on), 'expected_at' => StockControl::at($shipment->expected_at), 'window' => [StockControl::at($shipment->window_start), StockControl::at($shipment->window_end)], 'dock' => $shipment->dock, 'units' => (int) $shipment->units,
            'created_at'   => StockControl::at($shipment->created_at), 'posted_at' => StockControl::at($shipment->posted_at), 'posted_by' => StockControl::person($shipment->posted_by_uuid)['name'] ?? null, 'delivered_at' => StockControl::at($shipment->delivered_at), 'problem' => $shipment->problem, 'approval' => $shipment->approval, 'count' => data_get($shipment->meta, 'count'), 'order' => Fulfilment::order($order),
            'packages'     => $packages->map(fn ($package) => Packing::package($package, $order))->all(), 'weight' => $packages->contains(fn ($package) => $package->weight === null) ? null : round((float) $packages->sum('weight'), 3), 'fleet' => $shipment->fleetops_order_uuid && Delivery::isOn() ? Delivery::shown($shipment) : null,
            'posted'       => $shipment->posted_at ? ['units' => (int) $shipment->units, 'movements' => self::ledgerOf($shipment)->count(), 'holds' => $packages->flatMap->items->pluck('reservation_uuid')->filter()->unique()->count(), 'holds_left' => OrderAllocation::holdsOf($order)->count(), 'writes' => Extensions::collect(Extensions::SHIPPING_WRITES, $order, $shipment)->values()->all()] : null,
            'undo_refusal' => self::undoRefusal($shipment), 'approve_refusal' => Fulfilment::refusal('approve sales-order'), 'approvers' => $shipment->status === 'held' ? array_column(Fulfilment::people('approve sales-order'), 'name') : [], 'refusal' => Fulfilment::refusal('ship sales-order'),
        ];
    }

    private static function ledgerOf(Shipment $shipment)
    {
        return StockTransaction::query()->where('company_uuid', $shipment->company_uuid)->where('meta->shipment_uuid', $shipment->uuid)->whereIn('transaction_type', ['fulfilled_reserved', 'fulfilled']);
    }

    /** The Fulfilment tab: every shipment of an order, the steps it went through, and its ledger. */
    public static function tab(SalesOrder $order): array
    {
        $now    = Fulfilment::progress([$order])[$order->uuid];
        $ships  = Shipment::where('sales_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->orderByDesc('id')->get();
        $posted = $ships->whereNotNull('posted_at');

        return [
            'stage'            => $now, 'steps' => ['created' => true, 'allocated' => $now['stage'] !== null || OrderAllocation::holdsOf($order)->isNotEmpty() || $now['shipped'] > 0, 'picked' => $now['picked'] > 0 && !$now['lists'] || $now['shipped'] > 0, 'packed' => $now['is_packed'] || $now['shipped'] > 0, 'shipped' => $now['shipped'] > 0 && $now['shipped'] >= $now['ordered'], 'delivered' => $now['stage'] === 'delivered'],
            'carrier_accounts' => CarrierAccounts::usable($order->warehouse_uuid, \Fleetbase\Carriers\Capability::BOOK)->count(),
            'shipments'        => $ships->map(fn ($shipment) => self::show($shipment))->values()->all(), 'ledger' => self::movements($order), 'ship_refusal' => $now['stage'] === 'packed' ? self::refusal($order) : null, 'fleetops' => Delivery::isOn(), 'is_open' => $posted->isEmpty() || $now['stage'] !== 'delivered',
        ];
    }

    /** Stock that left and came back for an order, newest first. */
    public static function movements(SalesOrder $order, array $types = ['fulfilled_reserved', 'fulfilled', 'adjusted']): array
    {
        return StockTransaction::with(['product', 'variant', 'binLocation'])->where('company_uuid', $order->company_uuid)->whereIn('transaction_type', $types)->where(fn ($query) => $query->where('meta->sales_order_uuid', $order->uuid)->orWhereIn('meta->shipment_uuid', Shipment::where('sales_order_uuid', $order->uuid)->pluck('uuid')->all() ?: ['-']))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($row) => ['id' => $row->public_id, 'at' => StockControl::at($row->transaction_created_at ?? $row->created_at), 'type' => $row->transaction_type, 'name' => Fulfilment::thing($row->product, $row->variant)['name'], 'product_id' => $row->product?->public_id, 'sku' => $row->variant?->sku ?: $row->product?->sku, 'lot' => $row->lot_number, 'location' => $row->binLocation?->bin_number, 'units' => (int) $row->quantity, 'after' => $row->balance_after, 'reason' => data_get($row->meta, 'reason'), 'disposition' => data_get($row->meta, 'disposition')])->values()->all();
    }
}
