<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Company;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PackageItem;
use Fleetbase\Pallet\Models\Packing as PackingRecord;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Putting picked units in cartons. Nothing here moves stock: a unit in a carton is still held
 * for its order where it was picked, and leaves when the shipment posts.
 */
class Packing
{
    /* ── Finding ──────────────────────────────────────────────────────── */

    /** Orders with picked units that are not packed, soonest first. */
    public static function waiting(?string $warehouse = null): Collection
    {
        $ids    = DB::table('pallet_pick_list_items as i')->join('pallet_pick_lists as l', 'l.uuid', '=', 'i.pick_list_uuid')->whereNull('i.deleted_at')->whereNull('l.deleted_at')->where('l.company_uuid', session('company'))->when($warehouse, fn ($query) => $query->where('l.warehouse_uuid', $warehouse))
            ->whereIn('l.status', ['completed', 'picked'])->where('i.quantity_picked', '>', 0)->selectRaw('distinct coalesce(i.sales_order_uuid, l.sales_order_uuid) as id')->pluck('id')->filter();
        $orders = SalesOrder::withOnly(['customer'])->whereIn('uuid', $ids)->whereIn('status', OrderAllocation::OPEN)->orderByRaw('expected_delivery_at is null')->orderBy('expected_delivery_at')->orderBy('id')->get();
        $stages = Fulfilment::progress($orders);

        return $orders->filter(fn ($order) => $stages[$order->uuid]['stage'] === 'to_pack')->map(fn ($order) => Fulfilment::order($order) + ['units' => $stages[$order->uuid]['picked'], 'packed' => $stages[$order->uuid]['packed'], 'totes' => self::totes($order)])->values();
    }

    /** The order behind what was scanned: its number, the tote or list it was picked in, a carton of it, or a product only one waiting order has. */
    public static function find(string $code): ?SalesOrder
    {
        $code  = trim($code);
        $order = SalesOrder::where('company_uuid', session('company'))->where(fn ($where) => $where->where('order_number', $code)->orWhere('public_id', $code)->orWhere('uuid', $code)->orWhere('channel_reference', $code))->first();
        if (!$order && preg_match('/^(.+)-\d+$/', $code, $part)) {
            $order = SalesOrder::where('company_uuid', session('company'))->where('order_number', $part[1])->first();
        }
        if ($order) {
            return $order;
        }
        $lists   = PickList::withOnly(['items'])->where('company_uuid', session('company'))->where(fn ($where) => $where->where('tote', $code)->orWhere('pick_list_number', $code)->orWhere('public_id', $code))->orderByDesc('completed_at')->orderByDesc('id')->limit(5)->get();
        $waiting = self::waiting();
        foreach ($lists as $list) {
            $mine = $list->items->pluck('sales_order_uuid')->push($list->sales_order_uuid)->filter()->unique();
            if ($found = $waiting->first(fn ($row) => $mine->contains($row['uuid'])) ?? ($mine->isNotEmpty() ? ['uuid' => $mine->first()] : null)) {
                return SalesOrder::where('uuid', $found['uuid'])->first();
            }
        }
        $thing = self::product($code, null);
        $with  = $thing ? $waiting->filter(fn ($row) => Fulfilment::pickedLines([$row['uuid']])->contains(fn ($line) => $line->product_uuid === $thing['product'] && (!$thing['variant'] || $line->variant_uuid === $thing['variant']))) : collect();

        return $with->isNotEmpty() ? SalesOrder::where('uuid', $with->first()['uuid'])->first() : null;
    }

    private static function totes(SalesOrder $order): array
    {
        return PickList::withOnly([])->whereIn('uuid', Fulfilment::pickedLines([$order->uuid])->pluck('list_uuid'))->whereNotNull('tote')->orderBy('id')->pluck('tote')->unique()->values()->all();
    }

    /** @return ?array{product: string, variant: ?string, lot: ?string, units: int, name: string, sku: ?string} */
    private static function product(string $code, ?string $warehouse): ?array
    {
        $gs = Gs1::read($code);
        foreach ($gs && $gs['gtin'] ? Gs1::barcodes($gs['gtin']) : [$code] as $one) {
            $found = Scan::resolve($one, $warehouse);
            if (!in_array($found['kind'], ['product', 'variant', 'lot', 'stock'], true)) {
                continue;
            }
            $record = $found['record'];

            return [
                'product' => $found['kind'] === 'product' ? $record['uuid'] : data_get($record, 'product.uuid'), 'variant' => $found['kind'] === 'variant' ? $record['uuid'] : data_get($record, 'variant_uuid'), 'lot' => $gs['lot'] ?? ($found['kind'] === 'lot' ? $record['name'] : null), 'units' => $gs['count'] ?? 1,
                'name'    => $found['kind'] === 'product' ? $record['name'] : trim(data_get($record, 'product.name') . ($found['kind'] === 'variant' ? " · {$record['name']}" : '')), 'sku' => in_array($found['kind'], ['product', 'variant'], true) ? $record['sku'] : data_get($record, 'product.sku'),
            ];
        }

        return null;
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    /** Picked units of an order that did not ship, with how many of each are in a carton. */
    private static function units(SalesOrder $order): Collection
    {
        $lines = Fulfilment::pickedLines([$order->uuid])->where('quantity_picked', '>', 0);
        $in    = PackageItem::whereIn('pick_list_item_uuid', $lines->pluck('uuid'))->get()->groupBy('pick_list_item_uuid');
        $gone  = Package::where('sales_order_uuid', $order->uuid)->whereNotNull('shipment_uuid')->pluck('uuid')->all();

        return $lines->map(function ($line) use ($in, $gone) {
            $items         = $in[$line->uuid] ?? collect();
            $line->shipped = (int) $items->whereIn('package_uuid', $gone)->sum('quantity');
            $line->packed  = (int) $items->whereNotIn('package_uuid', $gone)->sum('quantity');
            $line->left    = (int) $line->quantity_picked - $line->shipped - $line->packed;

            return $line;
        })->filter(fn ($line) => $line->quantity_picked > $line->shipped)->values();
    }

    public static function packages(SalesOrder $order, bool $isOpen = true): Collection
    {
        return Package::with(['items.product', 'items.variant'])->where('sales_order_uuid', $order->uuid)->when($isOpen, fn ($query) => $query->whereNull('shipment_uuid'))->orderBy('number')->get();
    }

    public static function show(SalesOrder $order): array
    {
        $order->loadMissing(['customer', 'warehouse']);
        $packing  = PackingRecord::where('sales_order_uuid', $order->uuid)->first();
        $packages = self::packages($order);
        $names    = $packages->pluck('number', 'uuid');
        $items    = $packages->flatMap->items->groupBy('pick_list_item_uuid');
        $units    = self::units($order);
        $products = \Fleetbase\Pallet\Models\Product::withOnly([])->whereIn('uuid', $units->pluck('product_uuid')->unique())->get()->keyBy('uuid');
        $variants = \Fleetbase\Pallet\Models\ProductVariant::withOnly([])->whereIn('uuid', $units->pluck('variant_uuid')->filter()->unique())->get()->keyBy('uuid');
        $lines    = $units->groupBy(fn ($line) => implode('|', [$line->product_uuid, $line->variant_uuid, $line->lot_number]))->map(fn ($group, $key) => [
            'key'     => $key, 'product' => Fulfilment::thing($products[$group[0]->product_uuid] ?? null, $variants[$group[0]->variant_uuid] ?? null), 'lot' => $group[0]->lot_number, 'picked' => (int) $group->sum(fn ($line) => $line->quantity_picked - $line->shipped), 'packed' => (int) $group->sum('packed'),
            'cartons' => $group->flatMap(fn ($line) => ($items[$line->uuid] ?? collect())->map(fn ($item) => $names[$item->package_uuid]))->unique()->sort()->values()->all(),
        ])->sortBy('product.name')->values();
        $picking  = Fulfilment::pickedLines([$order->uuid])->filter(fn ($line) => in_array($line->list_status, Fulfilment::OPEN_LISTS, true))->pluck('list')->unique()->values();
        $extras   = collect((array) $packing?->extras)->where('status', 'open')->values();
        $cartons  = $packages->map(fn ($package) => self::package($package, $order))->values();
        $address  = (array) $order->ship_to;

        return [
            'order'    => Fulfilment::order($order) + ['placed_on' => StockControl::at($order->placed_at ?? $order->created_at), 'totes' => self::totes($order), 'ship_to' => ['name' => $address['name'] ?? $order->customer?->name, 'lines' => self::lines($address)], 'warehouse' => Fulfilment::warehouse($order->warehouse), 'note' => $order->customer_note],
            'stage'    => Fulfilment::progress([$order])[$order->uuid]['stage'], 'status' => $packing?->status ?? 'new', 'station' => $packing?->station, 'hide_prices' => (bool) $packing?->hide_prices, 'slip_printed_at' => StockControl::at($packing?->slip_printed_at), 'finished_at' => StockControl::at($packing?->finished_at), 'finished_by' => StockControl::person($packing?->finished_by_uuid)['name'] ?? null,
            'lines'    => $lines->all(), 'picked' => (int) $lines->sum('picked'), 'packed' => (int) $lines->sum('packed'), 'extras' => $extras->all(), 'cartons' => $cartons->all(), 'weight' => $cartons->every(fn ($carton) => $carton['weight'] !== null) ? round((float) $cartons->sum('weight'), 3) : null,
            'issues'   => self::issues($order, $lines, $cartons, $extras, $picking), 'picking' => $picking->all(), 'tolerance' => (float) PalletSettings::get('fulfilment.weight_tolerance', 5), 'boxes' => array_values((array) PalletSettings::get('fulfilment.boxes')), 'stations' => array_values((array) PalletSettings::get('fulfilment.stations')),
            'refusal'  => Fulfilment::refusal('pack sales-order'), 'accept_refusal' => Fulfilment::refusal('approve sales-order'), 'slip' => self::slip($order, $packages),
        ];
    }

    private static function lines(array $address): array
    {
        return array_values(array_filter([$address['line'] ?? null, $address['line2'] ?? null, trim(($address['city'] ?? '') . ' ' . ($address['postcode'] ?? '')), $address['country'] ?? null]));
    }

    /** What is printed in the box: prices only when they are not hidden. */
    private static function slip(SalesOrder $order, Collection $packages): array
    {
        $company = Company::where('uuid', $order->company_uuid)->first();
        // a line of a wave's list does not say which line of the order it is for
        $price   = fn ($item) => ($order->items->firstWhere('uuid', $item->sales_order_item_uuid) ?? $order->items->first(fn ($line) => $line->product_uuid === $item->product_uuid && $line->variant_uuid === $item->variant_uuid))?->unit_price;

        return [
            'company'     => PalletSettings::get('purchasing.pdf.company_name') ?: $company?->name, 'currency' => $order->currency ?: PalletSettings::currency(), 'return_days' => (int) PalletSettings::get('fulfilment.return_days', 30), 'note' => PalletSettings::get('fulfilment.slip_note'),
            'lines'       => $packages->flatMap(fn ($package) => $package->items->map(fn ($item) => ['key' => implode('|', [$item->product_uuid, $item->variant_uuid, $item->lot_number, $package->number]), 'name' => Fulfilment::thing($item->product, $item->variant)['name'], 'sku' => $item->variant?->sku ?: $item->product?->sku, 'lot' => $item->lot_number, 'quantity' => (int) $item->quantity, 'carton' => $package->number, 'price' => ($at = $price($item)) === null ? null : (float) $at]))
                ->groupBy('key')->map(fn ($same) => ['quantity' => $same->sum('quantity')] + $same[0])->values()->all(),
        ];
    }

    public static function package(Package $package, SalesOrder $order): array
    {
        $expected = self::expected($package);
        $off      = $package->weight !== null && $expected ? round((float) $package->weight - $expected, 3) : null;
        $limit    = (float) PalletSettings::get('fulfilment.weight_tolerance', 5);
        $isOff    = $off !== null && abs($off) > $expected * $limit / 100;

        return [
            'uuid'       => $package->uuid, 'id' => $package->public_id, 'number' => $package->number, 'name' => "CTN-{$package->number}", 'code' => "{$order->order_number}-{$package->number}", 'status' => $package->status, 'box' => Fulfilment::box($package), 'weight' => $package->weight === null ? null : (float) $package->weight, 'expected' => $expected, 'variance' => $off,
            'is_off'     => $isOff && !$package->accepted_by_uuid, 'accepted_by' => StockControl::person($package->accepted_by_uuid)['name'] ?? null, 'likely' => $isOff ? self::likely($package, $order, $off) : null, 'units' => (int) $package->items->sum('quantity'), 'label_printed_at' => StockControl::at($package->label_printed_at),
            'items'      => $package->items->groupBy(fn ($item) => implode('|', [$item->product_uuid, $item->variant_uuid, $item->lot_number]))->map(fn ($same, $key) => ['key' => $key, 'name' => Fulfilment::thing($same[0]->product, $same[0]->variant)['name'], 'sku' => $same[0]->variant?->sku ?: $same[0]->product?->sku, 'lot' => $same[0]->lot_number, 'quantity' => (int) $same->sum('quantity')])->values()->all(),
            'shipment'   => $package->shipment_uuid,
        ];
    }

    /** What it should weigh, box included, or null when a product in it has no weight. */
    private static function expected(Package $package): ?float
    {
        $sum = (float) (collect((array) PalletSettings::get('fulfilment.boxes'))->firstWhere('name', $package->box)['weight'] ?? 0);
        foreach ($package->items as $item) {
            if (($one = Fulfilment::kilos($item->product, $item->variant)) === null) {
                return null;
            }
            $sum += $one * $item->quantity;
        }

        return $package->items->isEmpty() ? null : round($sum, 3);
    }

    /** The product whose weight explains a carton that is too light or too heavy, with how many. */
    private static function likely(Package $package, SalesOrder $order, float $off): ?array
    {
        return $package->items->unique(fn ($item) => $item->product_uuid . $item->variant_uuid)->map(function ($item) use ($off) {
            $one   = Fulfilment::kilos($item->product, $item->variant);
            $units = $one ? max(1, (int) round(abs($off) / $one)) : 0;

            return $one && ($off > 0 || $units <= $item->quantity) ? ['name' => Fulfilment::thing($item->product, $item->variant)['name'], 'each' => round($one, 3), 'units' => $units, 'left' => abs(abs($off) - $units * $one)] : null;
        })->filter(fn ($row) => $row && $row['left'] <= abs($off) * 0.35)->sortBy('left')->first();
    }

    /** What keeps an order from being finished, as kinds the screen puts in words. */
    private static function issues(SalesOrder $order, Collection $lines, Collection $cartons, Collection $extras, Collection $picking): array
    {
        $filled = $cartons->where('units', '>', 0);

        return array_values(array_filter([
            $picking->isNotEmpty() ? ['kind' => 'picking', 'count' => $picking->count()] : null,
            ($left = (int) $lines->sum(fn ($line) => max(0, $line['picked'] - $line['packed']))) ? ['kind' => 'left', 'count' => $left] : null,
            // units cancelled after they were packed
            ($over = (int) $lines->sum(fn ($line) => max(0, $line['packed'] - $line['picked']))) ? ['kind' => 'over', 'count' => $over] : null,
            $extras->isNotEmpty() ? ['kind' => 'extra', 'count' => $extras->count()] : null,
            ($off = $filled->where('is_off', true)->count()) ? ['kind' => 'weight', 'count' => $off] : null,
            ($open = $filled->where('status', 'open')->count()) ? ['kind' => 'open', 'count' => $open] : null,
            $filled->isEmpty() ? ['kind' => 'empty', 'count' => 0] : null,
        ]));
    }

    /* ── Changing ─────────────────────────────────────────────────────── */

    /** Runs a change on an order that can be packed, with its packing open. */
    private static function change(SalesOrder $order, callable $do): SalesOrder
    {
        Fulfilment::allow('pack sales-order');

        return DB::transaction(function () use ($order, $do) {
            $order   = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $packing = PackingRecord::where('sales_order_uuid', $order->uuid)->lockForUpdate()->first();
            if (!$packing) {
                $packing = PackingRecord::create(['company_uuid' => $order->company_uuid, 'sales_order_uuid' => $order->uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'status' => 'open', 'station' => Waves::station(), 'started_by_uuid' => session('user')]);
            }
            $do($order, $packing);

            return $order;
        });
    }

    /** Opens an order at a station, with a first carton when it has none. */
    public static function start(SalesOrder $order, ?string $station = null): SalesOrder
    {
        $units = self::units($order);
        if ($units->isEmpty()) {
            throw new \RuntimeException("Nothing picked for {$order->order_number} waits to be packed.");
        }

        return self::change($order, function ($order, $packing) use ($station, $units) {
            $station && $packing->station = $station;
            if ($packing->status === 'finished' && $units->sum('left') > 0) {
                self::reopened($order, $packing);
            }
            $packing->save();
            self::packages($order)->isEmpty() && self::carton($order, $packing);
        });
    }

    private static function reopened(SalesOrder $order, PackingRecord $packing): void
    {
        $packing->fill(['status' => 'open', 'finished_at' => null, 'finished_by_uuid' => null]);
        PickList::whereIn('uuid', Fulfilment::pickedLines([$order->uuid])->pluck('list_uuid'))->where('status', 'packed')->update(['status' => 'completed']);
    }

    private static function carton(SalesOrder $order, PackingRecord $packing): Package
    {
        $box = array_values((array) PalletSettings::get('fulfilment.boxes'))[0] ?? [];

        return Package::create([
            'company_uuid' => $order->company_uuid, 'sales_order_uuid' => $order->uuid, 'packing_uuid' => $packing->uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'number' => 1 + (int) Package::where('sales_order_uuid', $order->uuid)->max('number'), 'status' => 'open',
            'box'          => $box['name'] ?? null, 'length' => $box['length'] ?? null, 'width' => $box['width'] ?? null, 'height' => $box['height'] ?? null,
        ]);
    }

    public static function addCarton(SalesOrder $order): SalesOrder
    {
        return self::change($order, fn ($order, $packing) => self::carton($order, $packing));
    }

    private static function one(SalesOrder $order, string $id): Package
    {
        $package = Package::with('items')->where('sales_order_uuid', $order->uuid)->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->lockForUpdate()->firstOrFail();
        if ($package->shipment_uuid) {
            throw new \RuntimeException("CTN-{$package->number} is on a shipment already.");
        }

        return $package;
    }

    /** The carton scans go in: the one asked for, else the open one that was touched last. */
    private static function open(SalesOrder $order, PackingRecord $packing, ?string $id = null): Package
    {
        $package = $id ? self::one($order, $id) : self::packages($order)->where('status', 'open')->sortByDesc('updated_at')->first();
        if ($package?->status === 'closed') {
            throw new \RuntimeException("CTN-{$package->number} is closed. Open it first.");
        }

        return $package ?? self::carton($order, $packing);
    }

    /**
     * One scan at the station.
     *
     * @return array{result: string} `order` another order, `packed` units went in, `full` all of it is packed already, `extra` not on the order, or `unknown`
     */
    public static function scan(?SalesOrder $order, string $code, ?string $package = null): array
    {
        if ($order) {
            $thing = self::product($code, $order->warehouse_uuid);
            if ($thing) {
                return self::put($order, $thing, $package, $code);
            }
        }
        if ($found = self::find($code)) {
            return ['result' => 'order', 'id' => $found->public_id, 'number' => $found->order_number];
        }

        return ['result' => 'unknown', 'code' => $code];
    }

    private static function put(SalesOrder $order, array $thing, ?string $package, string $code): array
    {
        $result = [];
        self::change($order, function ($order, $packing) use ($thing, $package, $code, &$result) {
            $mine = self::units($order)->filter(fn ($line) => $line->product_uuid === $thing['product'] && (!$thing['variant'] || $line->variant_uuid === $thing['variant']) && (!$thing['lot'] || !$line->lot_number || $line->lot_number === $thing['lot']));
            if ($mine->isEmpty()) {
                $packing->extras = array_merge((array) $packing->extras, [['id' => (string) \Illuminate\Support\Str::uuid(), 'product_uuid' => $thing['product'], 'variant_uuid' => $thing['variant'], 'name' => $thing['name'], 'sku' => $thing['sku'], 'lot' => $thing['lot'], 'code' => $code, 'units' => $thing['units'], 'status' => 'open', 'at' => now()->toIso8601String(), 'by' => session('user')]]);
                $packing->save();
                $result = ['result' => 'extra'] + $thing;

                return;
            }
            $take = min($thing['units'], (int) $mine->sum('left'));
            if ($take < 1) {
                $result = ['result' => 'full', 'units' => (int) $mine->sum('packed')] + $thing;

                return;
            }
            $into = self::open($order, $packing, $package);
            self::fill($into, $mine, $take);
            $result = ['result' => 'packed', 'units' => $take, 'carton' => $into->number, 'left' => (int) $mine->sum('left') - $take] + $thing;
        });

        return $result;
    }

    /** Puts units of pick lines in a carton. */
    private static function fill(Package $package, Collection $lines, int $units): void
    {
        foreach ($lines as $line) {
            $take = min($units, $line->left);
            if ($take < 1) {
                continue;
            }
            $item = PackageItem::firstOrNew(['package_uuid' => $package->uuid, 'pick_list_item_uuid' => $line->uuid]);
            $item->fill(['company_uuid' => $package->company_uuid, 'sales_order_uuid' => $package->sales_order_uuid, 'sales_order_item_uuid' => $line->sales_order_item_uuid, 'reservation_uuid' => $line->reservation_uuid, 'inventory_uuid' => $line->inventory_uuid, 'product_uuid' => $line->product_uuid, 'variant_uuid' => $line->variant_uuid, 'lot_number' => $line->lot_number, 'quantity' => (int) $item->quantity + $take])->save();
            $units -= $take;
        }
        $package->fill(['weight' => null, 'accepted_by_uuid' => null])->touch();
        $package->save();
    }

    /** Sets how many of one thing a carton holds: typed instead of scanned, or taken out again. */
    public static function set(SalesOrder $order, string $package, string $key, int $units): SalesOrder
    {
        return self::change($order, function ($order, $packing) use ($package, $key, $units) {
            $into  = self::open($order, $packing, $package);
            $of    = fn ($line) => implode('|', [$line->product_uuid, $line->variant_uuid, $line->lot_number]) === $key;
            $there = (int) $into->items->filter($of)->sum('quantity');
            if ($units > $there) {
                $mine = self::units($order)->filter($of);
                if ($units - $there > $mine->sum('left')) {
                    throw new \RuntimeException("Only {$mine->sum('left')} more were picked.");
                }
                self::fill($into, $mine, $units - $there);

                return;
            }
            $off = $there - max(0, $units);
            foreach ($into->items->filter($of)->sortByDesc('id') as $item) {
                $take           = min($off, (int) $item->quantity);
                $item->quantity = (int) $item->quantity - $take;
                $item->quantity > 0 ? $item->save() : $item->delete();
                $off -= $take;
            }
            $into->fill(['weight' => null, 'accepted_by_uuid' => null])->save();
        });
    }

    /**
     * A carton's box, weight and whether it is closed or gone.
     *
     * @param array{box?: ?string, length?: ?float, width?: ?float, height?: ?float, weight?: ?float, status?: 'open'|'closed'|'removed', accept?: bool} $data
     */
    public static function edit(SalesOrder $order, string $id, array $data): SalesOrder
    {
        return self::change($order, function ($order, $packing) use ($id, $data) {
            $package = self::one($order, $id);
            $status  = $data['status'] ?? null;
            if ($packing->status === 'finished' && $status !== 'open') {
                throw new \RuntimeException("{$order->order_number} is packed. Open a carton to change it.");
            }
            if ($status === 'removed') {
                if ($package->items->isNotEmpty()) {
                    throw new \RuntimeException("CTN-{$package->number} still holds units. Take them out first.");
                }
                $package->delete();

                return;
            }
            if (array_key_exists('box', $data)) {
                $box = collect((array) PalletSettings::get('fulfilment.boxes'))->firstWhere('name', $data['box']);
                $package->fill($box ? ['box' => $box['name'], 'length' => $box['length'], 'width' => $box['width'], 'height' => $box['height']] : ['box' => trim((string) $data['box']) ?: null, 'length' => null, 'width' => null, 'height' => null]);
            }
            foreach (['length', 'width', 'height', 'weight'] as $field) {
                if (array_key_exists($field, $data)) {
                    if ($data[$field] !== null && $data[$field] !== '' && (!is_numeric($data[$field]) || $data[$field] <= 0)) {
                        throw new \RuntimeException($field === 'weight' ? 'Enter what it weighs, in kilograms.' : 'Enter its size in centimetres.');
                    }
                    $package->{$field} = $data[$field] === '' ? null : $data[$field];
                    $field === 'weight' && $package->accepted_by_uuid = null;
                }
            }
            if (!empty($data['accept'])) {
                Fulfilment::allow('approve sales-order');
                $package->accepted_by_uuid = session('user');
            }
            if ($status === 'open') {
                $package->fill(['status' => 'open', 'closed_at' => null, 'closed_by_uuid' => null, 'weight' => null, 'accepted_by_uuid' => null]);
                $packing->status === 'finished' && self::reopened($order, $packing);
                $packing->save();
            } elseif ($status === 'closed') {
                if ($package->items->isEmpty()) {
                    throw new \RuntimeException("CTN-{$package->number} is empty.");
                }
                if ($package->weight === null) {
                    throw new \RuntimeException("Weigh CTN-{$package->number} first.");
                }
                $package->load(['items.product', 'items.variant']);
                if (self::package($package, $order)['is_off']) {
                    throw new \RuntimeException("CTN-{$package->number} is outside the weight tolerance. Recheck it, or have the weight accepted.");
                }
                $package->fill(['status' => 'closed', 'closed_at' => now(), 'closed_by_uuid' => session('user')]);
            }
            $package->expected_weight = self::expected($package->load(['items.product', 'items.variant']));
            $package->save();
        });
    }

    /** Something that does not belong was taken off the table. */
    public static function setAside(SalesOrder $order, string $id): SalesOrder
    {
        return self::change($order, function ($order, $packing) use ($id) {
            $packing->extras = collect((array) $packing->extras)->map(fn ($extra) => $extra['id'] === $id ? array_merge($extra, ['status' => 'aside', 'aside_at' => now()->toIso8601String(), 'aside_by' => session('user')]) : $extra)->values()->all();
            $packing->save();
        });
    }

    /**
     * Units that were picked and are not on the table: `back` sends somebody for them, `ship` goes without.
     */
    public static function short(SalesOrder $order, string $key, int $units, string $then): SalesOrder
    {
        return self::change($order, function ($order) use ($key, $units, $then) {
            $lines = self::units($order)->filter(fn ($line) => $line->left > 0 && implode('|', [$line->product_uuid, $line->variant_uuid, $line->lot_number]) === $key)->values();
            $most  = (int) $lines->sum('left');
            if ($units < 1 || $units > $most) {
                throw new \RuntimeException($most ? "Enter between 1 and {$most}." : 'All of these are packed.');
            }
            $list  = null;
            $at    = 0;
            $total = $units;
            $name  = null;
            foreach ($lines as $line) {
                $take = min($units, $line->left);
                if ($take < 1) {
                    break;
                }
                $units -= $take;
                $item = PickListItem::with(['pickList.warehouse', 'product', 'binLocation'])->where('uuid', $line->uuid)->lockForUpdate()->firstOrFail();
                $name = $item->product?->name;
                $hold = InventoryReservation::where('uuid', $item->reservation_uuid ?? data_get($item->meta, 'reservation_uuid'))->where('status', 'active')->lockForUpdate()->first();
                if ($then === 'back') {
                    if (!$hold) {
                        throw new \RuntimeException('These units are not held any more, so nobody can be sent for them. Ship without them.');
                    }
                    $item->quantity_picked = (int) $item->quantity_picked - $take;
                    $item->quantity_requested = (int) $item->quantity_requested - $take;
                    $item->quantity_requested > 0 ? $item->save() : $item->delete();
                    $list ??= PickList::create(['company_uuid' => $order->company_uuid, 'warehouse_uuid' => $item->pickList->warehouse_uuid, 'sales_order_uuid' => $order->uuid, 'wave_uuid' => null, 'pick_list_number' => Fulfilment::next('PL-', 'pallet_pick_lists', 'pick_list_number'), 'type' => 'discrete', 'priority' => 10, 'status' => 'pending', 'station' => Waves::station(), 'notes' => "Not found at packing, from {$item->pickList->pick_list_number}"]);
                    if ($take < (int) $hold->quantity) {
                        $rest = $hold->replicate(['uuid', 'public_id', 'number', 'id']);
                        $hold->update(['quantity' => (int) $hold->quantity - $take]);
                        $rest->fill(['quantity' => $take])->save();
                        $hold = $rest;
                    }
                    Waves::stop($list, $hold, $item->sales_order_item_uuid, ++$at);
                } else {
                    $item->fill(['quantity_picked' => (int) $item->quantity_picked - $take, 'quantity_short' => (int) $item->quantity_short + $take, 'short_reason' => $item->short_reason ?: 'not_at_location'])->save();
                    $freed = $hold ? Holds::release($hold, min($take, (int) $hold->quantity), "Not found at packing {$order->order_number}")['freed'] : 0;
                    $count = Picking::count($item->pickList, $item);
                    $freed && Picking::setAside($item->pickList, $item, $freed, 'not_at_location', $count);
                    $row = SalesOrderItem::where('uuid', $item->sales_order_item_uuid)->first();
                    $row && !$row->decision && $row->update(['decision' => ['kind' => 'partial', 'units' => $take, 'at' => now()->toIso8601String(), 'by' => session('user')]]);
                }
            }
            Selling::log($order, $then === 'back' ? 'Sent back to pick' : 'Packed short', 'stock', ['product' => $name, 'units' => $total, 'list' => $list?->pick_list_number]);
        });
    }

    /** Where it is packed, whether the slip shows prices, and what was printed. */
    public static function note(SalesOrder $order, array $data): SalesOrder
    {
        return self::change($order, function ($order, $packing) use ($data) {
            isset($data['station']) && $packing->station = $data['station'];
            isset($data['hide_prices']) && $packing->hide_prices = (bool) $data['hide_prices'];
            !empty($data['slip_printed']) && $packing->slip_printed_at = now();
            !empty($data['labels_printed']) && Package::where('sales_order_uuid', $order->uuid)->whereIn('uuid', (array) $data['labels_printed'])->update(['label_printed_at' => now()]);
            $packing->save();
        });
    }

    public static function finish(SalesOrder $order): SalesOrder
    {
        return self::change($order, function ($order, $packing) {
            $show  = self::show($order);
            $first = $show['issues'][0] ?? null;
            if ($first) {
                throw new \RuntimeException(match ($first['kind']) {
                    'picking' => "{$order->order_number} is still being picked.",
                    'left'    => $first['count'] === 1 ? 'One unit is not packed.' : "{$first['count']} units are not packed.",
                    'over'    => "{$first['count']} packed units were cancelled. Take them out.",
                    'extra'   => 'Something on the table is not on this order. Set it aside first.',
                    'weight'  => 'A carton is outside the weight tolerance.',
                    'open'    => $first['count'] === 1 ? 'One carton is still open.' : "{$first['count']} cartons are still open.",
                    default   => 'Nothing is packed yet.',
                });
            }
            Package::where('sales_order_uuid', $order->uuid)->whereNull('shipment_uuid')->doesntHave('items')->get()->each->delete();
            $packing->fill(['status' => 'finished', 'finished_at' => now(), 'finished_by_uuid' => session('user')])->save();
            self::close($order);
            Selling::log($order, 'Packed', 'stock', ['cartons' => count($show['cartons']), 'units' => $show['packed'], 'weight' => $show['weight']]);
        });
    }

    /** Pick lists are packed once every order on them is. */
    private static function close(SalesOrder $order): void
    {
        foreach (PickList::withOnly(['items'])->whereIn('uuid', Fulfilment::pickedLines([$order->uuid])->pluck('list_uuid')->unique())->whereIn('status', ['completed', 'picked'])->get() as $list) {
            $orders = $list->items->where('quantity_picked', '>', 0)->pluck('sales_order_uuid')->push($list->sales_order_uuid)->filter()->unique();
            $done   = PackingRecord::whereIn('sales_order_uuid', $orders)->where('status', 'finished')->count();
            $done >= $orders->count() && $list->update(['status' => 'packed']);
        }
    }
}
