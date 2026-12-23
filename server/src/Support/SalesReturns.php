<?php

namespace Fleetbase\Pallet\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Fleetbase\Models\Company;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PackageItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\SalesReturnLine;
use Fleetbase\Pallet\Models\Shipment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Goods customers send back. Receiving puts them in the returns bay, held, so nobody picks them;
 * inspecting moves each unit where it belongs, and only what is restocked is available again;
 * crediting works out what the customer gets.
 */
class SalesReturns
{
    public const METHODS      = ['drop_off', 'fleetops', 'carrier'];
    public const SETTLE       = ['credit_note', 'refund', 'replace'];
    public const REASONS      = ['not_needed', 'damaged_in_transit', 'faulty', 'wrong_item', 'late', 'other'];
    public const CONDITIONS   = ['unopened', 'opened', 'damaged', 'leaking', 'unknown'];
    public const GRADES       = ['A', 'B', 'C'];
    public const DISPOSITIONS = ['restock', 'quarantine', 'scrap', 'supplier'];
    public const VIEWS        = ['expected', 'received', 'inspecting', 'to_credit', 'closed'];

    public static function find(string $id): SalesReturn
    {
        return SalesReturn::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }

    /* ── What can come back ───────────────────────────────────────────── */

    /** Shipped units of an order by line and lot, less what is on a return already. */
    public static function returnable(SalesOrder $order): Collection
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $sent = PackageItem::whereIn('package_uuid', Package::whereIn('shipment_uuid', Shipment::where('sales_order_uuid', $order->uuid)->whereNotNull('posted_at')->where('status', '!=', 'cancelled')->pluck('uuid'))->pluck('uuid'))->get();
        $back = SalesReturnLine::whereIn('sales_return_uuid', SalesReturn::where('sales_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->pluck('uuid'))->get();

        return $order->items->where('quantity_fulfilled', '>', 0)->flatMap(function ($item) use ($order, $sent, $back) {
            $mine = $sent->filter(fn ($one) => $one->sales_order_item_uuid ? $one->sales_order_item_uuid === $item->uuid : $one->product_uuid === $item->product_uuid && $one->variant_uuid === $item->variant_uuid && $order->items->first(fn ($other) => $other->product_uuid === $one->product_uuid && $other->variant_uuid === $one->variant_uuid)?->uuid === $item->uuid);
            $lots = $mine->groupBy(fn ($one) => (string) $one->lot_number)->map(fn ($same) => ['units' => (int) $same->sum('quantity'), 'inventory' => $same[0]->inventory_uuid]);
            // shipped before there were cartons: the line says how many and the row it was taken from
            if (($rest = (int) $item->quantity_fulfilled - (int) $lots->sum('units')) > 0) {
                $row = $item->inventory_uuid ? Inventory::withTrashed()->with('batch')->where('uuid', $item->inventory_uuid)->first() : null;
                $lot = (string) StockControl::lot($row);
                $lots->put($lot, ['units' => ($lots[$lot]['units'] ?? 0) + $rest, 'inventory' => $lots[$lot]['inventory'] ?? $row?->uuid]);
            }

            return $lots->map(function ($of, $lot) use ($item, $back) {
                $gone = (int) $back->filter(fn ($line) => $line->sales_order_item_uuid === $item->uuid && (string) $line->lot_number === (string) $lot)->sum(fn ($line) => max((int) $line->expected - (int) $line->closed_short, (int) $line->received));

                return ['key' => "{$item->uuid}|{$lot}", 'item_uuid' => $item->uuid, 'lot' => $lot === '' ? null : (string) $lot, 'product' => Fulfilment::thing($item->product, $item->variant), 'shipped' => $of['units'], 'returned' => $gone, 'can' => max(0, $of['units'] - $gone), 'unit_price' => self::price($item), 'inventory_uuid' => $of['inventory']];
            })->values();
        })->values();
    }

    /** What the customer paid for one, after the line's discount and before tax. */
    private static function price($item): ?float
    {
        return $item->unit_price === null ? null : round((float) $item->unit_price * (1 - min(100, max(0, (float) $item->discount)) / 100), 4);
    }

    /** @return array{delivered_at: ?string, is_delivered: bool, days: int, until: ?string, is_open: bool} */
    public static function window(SalesOrder $order): array
    {
        $last = Shipment::where('sales_order_uuid', $order->uuid)->whereNotNull('posted_at')->where('status', '!=', 'cancelled')->orderByDesc('id')->first();
        $at   = $last?->delivered_at ?? $last?->posted_at ?? (($done = $order->items->max('fulfilled_at')) ? Carbon::parse($done) : null);
        $days = (int) PalletSettings::get('fulfilment.return_days', 30);
        $end  = $at?->copy()->addDays($days)->endOfDay();

        return ['delivered_at' => StockControl::at($at), 'is_delivered' => $last?->delivered_at !== null, 'days' => $days, 'until' => StockControl::at($end), 'is_open' => $end === null || $end->isFuture()];
    }

    public static function form(SalesOrder $order): array
    {
        $order->loadMissing(['customer', 'warehouse']);
        $lines = self::returnable($order);

        return [
            'order'    => Fulfilment::order($order) + ['currency' => $order->currency ?: PalletSettings::currency(), 'contact' => Backorders::contact($order), 'address' => Fulfilment::place($order->ship_to)], 'window' => self::window($order), 'lines' => $lines->map(fn ($line) => array_diff_key($line, ['inventory_uuid' => 1]))->all(),
            'number'   => Fulfilment::next('RMA-', 'pallet_sales_returns'), 'warehouse' => $order->warehouse ? ['uuid' => $order->warehouse->uuid, 'name' => $order->warehouse->name] : null, 'fee_percent' => (float) PalletSettings::get('fulfilment.restocking_fee', 0), 'settle_as' => PalletSettings::get('fulfilment.settle_as', 'credit_note'), 'fleetops' => Delivery::isOn(),
            'refusal'  => $lines->sum('can') < 1 ? ($lines->isEmpty() ? "Nothing on {$order->order_number} has shipped, so nothing can come back." : "Everything that shipped on {$order->order_number} is on a return already.") : Fulfilment::refusal('return sales-order'), 'late_refusal' => Fulfilment::refusal('approve sales-order'),
        ];
    }

    /**
     * @param array{lines: array, method?: string, window_start?: ?string, window_end?: ?string, warehouse_uuid?: ?string, settle_as?: string, fee_percent?: ?float, files?: string[], note?: ?string, tell?: bool} $data
     *                                                                                                                                                                                                                    lines: item_uuid, lot, quantity, reason, condition
     */
    public static function create(SalesOrder $order, array $data): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        $return = DB::transaction(function () use ($order, $data) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (!self::window($order)['is_open']) {
                Fulfilment::allow('approve sales-order');
            }
            $method = in_array($data['method'] ?? null, self::METHODS, true) ? $data['method'] : 'drop_off';
            $house  = Warehouses::find($data['warehouse_uuid'] ?? $order->warehouse_uuid);
            $can    = self::returnable($order)->keyBy(fn ($line) => $line['item_uuid'] . '|' . $line['lot']);
            $return = SalesReturn::create([
                'company_uuid' => $order->company_uuid, 'number' => Fulfilment::next('RMA-', 'pallet_sales_returns'), 'sales_order_uuid' => $order->uuid, 'customer_uuid' => $order->customer_uuid, 'warehouse_uuid' => $house->uuid, 'status' => 'expected', 'method' => $method, 'window_start' => ($data['window_start'] ?? null) ? Carbon::parse($data['window_start']) : null, 'window_end' => ($data['window_end'] ?? null) ? Carbon::parse($data['window_end']) : null,
                'settle_as'    => in_array($data['settle_as'] ?? null, self::SETTLE, true) ? $data['settle_as'] : 'credit_note', 'fee_percent' => min(100, max(0, (float) ($data['fee_percent'] ?? 0))), 'currency' => $order->currency ?: PalletSettings::currency(), 'created_by_uuid' => session('user'), 'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'meta'         => array_filter(['files' => array_values(array_filter((array) ($data['files'] ?? []), 'is_string')), 'carrier' => trim((string) ($data['carrier'] ?? '')) ?: null, 'tracking_number' => trim((string) ($data['tracking_number'] ?? '')) ?: null]),
            ]);
            $units  = 0;
            foreach ((array) ($data['lines'] ?? []) as $line) {
                $quantity = (int) data_get($line, 'quantity');
                if ($quantity < 1) {
                    continue;
                }
                $of = $can[data_get($line, 'item_uuid') . '|' . data_get($line, 'lot')] ?? throw new \RuntimeException('A line of this return did not ship.');
                if ($quantity > $of['can']) {
                    throw new \RuntimeException("{$of['product']['name']}: only {$of['can']} can come back.");
                }
                if (!in_array(data_get($line, 'reason'), self::REASONS, true)) {
                    throw new \RuntimeException("Say why {$of['product']['name']} comes back.");
                }
                $row = $of['inventory_uuid'] ? Inventory::withTrashed()->where('uuid', $of['inventory_uuid'])->first() : null;
                SalesReturnLine::create([
                    'company_uuid' => $order->company_uuid, 'sales_return_uuid' => $return->uuid, 'sales_order_item_uuid' => $of['item_uuid'], 'product_uuid' => $of['product']['uuid'], 'variant_uuid' => $of['product']['variant_uuid'], 'lot_number' => $of['lot'], 'batch_uuid' => $row?->batch_uuid, 'shipped' => $of['shipped'], 'expected' => $quantity, 'received' => 0, 'closed_short' => 0,
                    'reason'       => $line['reason'], 'condition' => in_array($line['condition'] ?? null, self::CONDITIONS, true) ? $line['condition'] : 'unknown', 'unit_price' => $of['unit_price'], 'unit_cost' => StockControl::cost($row, $row ? null : Product::withOnly([])->where('uuid', $of['product']['uuid'])->first()),
                ]);
                $units += $quantity;
            }
            if ($units < 1) {
                throw new \RuntimeException('Say how many units come back.');
            }
            $return->update(['units' => $units]);
            if ($method === 'fleetops') {
                if (!Delivery::isOn()) {
                    throw new \RuntimeException('Fleet-Ops is not installed, so no driver can fetch it.');
                }
                $return->load(['lines.product', 'lines.variant'])->update(['fleetops_order_uuid' => Delivery::fetch($return, $order, $house)->uuid]);
            }
            Selling::log($order, 'Return created', 'status', ['return' => $return->number, 'units' => $units, 'method' => $method]);

            return $return->refresh();
        });
        !empty($data['tell']) && self::mail($return, 'created');

        return $return;
    }

    /* ── Receiving ────────────────────────────────────────────────────── */

    /** A scan at the returns desk: the return itself, or a product on it, or one that is not. */
    public static function scan(SalesReturn $return, string $code): array
    {
        $gs = Gs1::read($code);
        foreach ($gs && $gs['gtin'] ? Gs1::barcodes($gs['gtin']) : [$code] as $one) {
            $found = Scan::resolve($one, $return->warehouse_uuid);
            if (!in_array($found['kind'], ['product', 'variant', 'lot', 'stock'], true)) {
                continue;
            }
            $record  = $found['record'];
            $product = $found['kind'] === 'product' ? $record['uuid'] : data_get($record, 'product.uuid');
            $variant = $found['kind'] === 'variant' ? $record['uuid'] : null;
            $lot     = $gs['lot'] ?? ($found['kind'] === 'lot' ? $record['name'] : null);
            $line    = $return->lines->first(fn ($line) => $line->product_uuid === $product && (!$variant || $line->variant_uuid === $variant) && (!$lot || !$line->lot_number || $line->lot_number === $lot));
            if ($line) {
                return ['result' => 'line', 'line' => $line->uuid, 'units' => $gs['count'] ?? 1];
            }
            $thing = Fulfilment::thing(Product::withOnly([])->where('uuid', $product)->first(), $variant ? \Fleetbase\Pallet\Models\ProductVariant::withOnly([])->where('uuid', $variant)->first() : null);
            $sold  = DB::table('pallet_sales_order_items as i')->join('pallet_sales_orders as o', 'o.uuid', '=', 'i.sales_order_uuid')->where('o.company_uuid', session('company'))->where('o.customer_uuid', $return->customer_uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->where('i.product_uuid', $product)->where('i.variant_uuid', $variant)->where('i.quantity_fulfilled', '>', 0)->orderByDesc('o.id')->value('o.order_number');

            return ['result' => 'extra', 'product' => $thing, 'lot' => $lot, 'units' => $gs['count'] ?? 1, 'sold_on' => $return->customer_uuid ? $sold : null];
        }
        $other = SalesReturn::where('company_uuid', session('company'))->where(fn ($where) => $where->where('number', $code)->orWhere('public_id', $code)->orWhereIn('sales_order_uuid', SalesOrder::where('company_uuid', session('company'))->where('order_number', $code)->select('uuid')))->orderByDesc('id')->first();

        return $other ? ['result' => 'return', 'id' => $other->public_id, 'number' => $other->number] : ['result' => 'unknown', 'code' => $code];
    }

    private static function open(SalesReturnLine $line): int
    {
        return max(0, (int) $line->expected - (int) $line->received - (int) $line->closed_short);
    }

    /** Units of a line that are in the returns bay and wait for somebody to look at them. */
    private static function waiting(SalesReturnLine $line): int
    {
        return max(0, (int) $line->received - (int) collect((array) $line->results)->where('is_posted', true)->sum('quantity'));
    }

    /**
     * @param array{lines: array<string, int>, missing?: array<string, string>, extras?: array, dock?: ?string} $data
     *                                                                                                                `lines`: units in hand per line; `missing`: `open` or `short` for a line that is not complete; `extras`: product_uuid, variant_uuid, lot, quantity and `then`: `add` or `quarantine`
     */
    public static function receive(SalesReturn $return, array $data): SalesReturn
    {
        Fulfilment::allow('return sales-order');

        return DB::transaction(function () use ($return, $data) {
            $return = SalesReturn::with('lines')->whereKey($return->getKey())->lockForUpdate()->firstOrFail();
            if (in_array($return->status, ['cancelled', 'closed'], true) || $return->lines->sum(fn ($line) => self::open($line)) < 1) {
                throw new \RuntimeException("{$return->number} expects nothing more.");
            }
            $house = $return->warehouse;
            $bay   = Warehouses::defaultLocation($house, 'returns');
            $units = 0;
            foreach ($return->lines as $line) {
                $got = max(0, (int) ($data['lines'][$line->uuid] ?? 0));
                if ($got > self::open($line)) {
                    throw new \RuntimeException("{$line->product?->name}: " . self::open($line) . ' are still expected. Add the others as not on this return.');
                }
                if ($got > 0) {
                    $line->inventory_uuid = self::bring($return, $line, $got, $bay?->uuid, "Return {$return->number}")->uuid;
                    $line->received       = (int) $line->received + $got;
                    $units += $got;
                }
                if (self::open($line) > 0 && ($data['missing'][$line->uuid] ?? 'open') === 'short') {
                    $line->closed_short = (int) $line->closed_short + self::open($line);
                }
                $line->save();
            }
            foreach ((array) ($data['extras'] ?? []) as $extra) {
                $got     = (int) data_get($extra, 'quantity');
                $product = Product::where('company_uuid', session('company'))->where('uuid', data_get($extra, 'product_uuid'))->first();
                if ($got < 1 || !$product) {
                    continue;
                }
                $isKnown = data_get($extra, 'then') !== 'quarantine';
                $line    = new SalesReturnLine(['company_uuid' => $return->company_uuid, 'sales_return_uuid' => $return->uuid, 'product_uuid' => $product->uuid, 'variant_uuid' => data_get($extra, 'variant_uuid') ?: null, 'lot_number' => data_get($extra, 'lot') ?: null, 'shipped' => 0, 'expected' => 0, 'received' => $got, 'closed_short' => 0, 'is_extra' => true, 'condition' => 'unknown', 'unit_cost' => StockControl::cost(null, $product), 'meta' => array_filter(['sold_on' => data_get($extra, 'sold_on')])]);
                // sent on this very order, only not announced: it is credited like the others
                $of = $isKnown ? self::returnable($return->salesOrder)->first(fn ($one) => $one['can'] >= $got && $one['product']['uuid'] === $line->product_uuid && ($one['product']['variant_uuid'] ?? null) === $line->variant_uuid && (!$line->lot_number || $one['lot'] === $line->lot_number)) : null;
                $of && $line->fill(['sales_order_item_uuid' => $of['item_uuid'], 'shipped' => $of['shipped'], 'lot_number' => $of['lot'], 'unit_price' => $of['unit_price'], 'is_extra' => false]);
                $to                   = $isKnown ? $bay : (Warehouses::defaultLocation($house, 'quarantine') ?? $bay);
                $row                  = self::bring($return, $line, $got, $to?->uuid, $isKnown ? "Return {$return->number}" : "Unknown, came with {$return->number}");
                $line->inventory_uuid = $row->uuid;
                // unknown goods are decided in quality control, not on this return
                $isKnown || $line->results = [['id' => (string) Str::uuid(), 'quantity' => $got, 'grade' => null, 'disposition' => 'quarantine', 'location_uuid' => $to?->uuid, 'files' => [], 'is_posted' => true, 'is_credited' => true, 'at' => now()->toIso8601String()]];
                $line->save();
                $units += $got;
            }
            if ($units < 1 && !array_filter((array) ($data['missing'] ?? []), fn ($then) => $then === 'short')) {
                throw new \RuntimeException('Count what came back first.');
            }
            $return->load('lines');
            $return->fill(['received_units' => (int) $return->lines->sum('received'), 'received_at' => now(), 'received_by_uuid' => session('user'), 'received_dock' => trim((string) ($data['dock'] ?? '')) ?: $return->received_dock]);
            $return->status = self::stage($return);
            $return->save();
            Selling::log($return->salesOrder, 'Return received', 'stock', ['return' => $return->number, 'units' => $units]);

            return $return;
        });
    }

    /** Units into the returns bay, held. */
    private static function bring(SalesReturn $return, SalesReturnLine $line, int $units, ?string $bin, string $why): Inventory
    {
        $batch = $line->batch_uuid ? Batch::where('uuid', $line->batch_uuid)->first() : null;
        if (!$batch && $line->lot_number && ($batch = Batch::where('company_uuid', $return->company_uuid)->where('product_uuid', $line->product_uuid)->where('batch_number', $line->lot_number)->first())) {
            $line->batch_uuid = $batch->uuid;
        }
        $before = AverageCost::now($line->product_uuid, $line->variant_uuid);
        // a row of its own per return, so inspecting one never takes units of another
        $row    = Inventory::create([
            'company_uuid' => $return->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $line->product_uuid, 'variant_uuid' => $line->variant_uuid, 'warehouse_uuid' => $return->warehouse_uuid, 'bin_location_uuid' => $bin, 'zone_uuid' => $bin ? DB::table('pallet_bin_locations')->where('uuid', $bin)->value('zone_uuid') : null, 'batch_uuid' => $batch?->uuid, 'lot_number' => $batch ? null : $line->lot_number, 'status' => StockControl::HELD,
            'quantity'     => 0, 'reserved_quantity' => 0, 'available_quantity' => 0, 'unit_cost' => $line->unit_cost, 'expiry_date_at' => $batch?->expiry_date_at, 'received_at' => now(), 'meta' => ['held_for' => $why, 'sales_return_uuid' => $return->uuid],
        ]);
        StockControl::change($row, $units, 'returned', self::reference($return) + ['reason' => $why]);
        AverageCost::keep($line->product_uuid, $line->variant_uuid, $before, ['type' => 'sales_return', 'uuid' => $return->uuid, 'label' => $return->number, 'quantity' => $units, 'unit_cost' => $line->unit_cost]);

        return $row;
    }

    private static function reference(SalesReturn $return): array
    {
        return ['reference_type' => 'sales_return', 'reference_number' => $return->number, 'sales_order_uuid' => $return->sales_order_uuid, 'sales_return_uuid' => $return->uuid];
    }

    /** Where a return stands, from what its lines say. */
    private static function stage(SalesReturn $return): string
    {
        $lines   = $return->lines;
        $waiting = $lines->sum(fn ($line) => self::waiting($line));
        $credit  = $lines->sum(fn ($line) => self::uncredited($line)->sum('quantity'));
        $open    = $lines->sum(fn ($line) => self::open($line));

        return match (true) {
            $waiting > 0 => $return->inspected_by_uuid && $return->status === 'inspecting' ? 'inspecting' : 'received',
            $credit > 0  => 'to_credit',
            $open > 0    => 'expected',
            default      => 'closed',
        };
    }

    /* ── Inspecting ───────────────────────────────────────────────────── */

    /** Where units of a line go for a disposition when nobody says otherwise. */
    private static function target(SalesReturn $return, SalesReturnLine $line, string $disposition, int $units): ?array
    {
        if ($disposition === 'quarantine') {
            return StockControl::bin(Warehouses::defaultLocation($return->warehouse, 'quarantine'));
        }
        if ($disposition !== 'restock' || !$line->product || $units < 1) {
            return null;
        }
        $there = PutAway::suggest($return->warehouse, $line->product, $units, ($expires = Inventory::where('uuid', $line->inventory_uuid)->value('expiry_date_at')) ? Carbon::parse($expires) : null)['location'] ?? null;

        if ($there) {
            return ['uuid' => $there['uuid'], 'id' => $there['id'] ?? null, 'name' => $there['name']];
        }

        // no rule and no location with room on record: back to where the product is picked from
        return StockControl::bin(BinLocation::where('warehouse_uuid', $return->warehouse_uuid)->where('is_pickable', true)->where('stops_putaway', false)->whereNull('retired_at')
            ->whereIn('uuid', Inventory::withOnly([])->where('warehouse_uuid', $return->warehouse_uuid)->where('product_uuid', $line->product_uuid)->where('variant_uuid', $line->variant_uuid)->where('quantity', '>', 0)->whereNotNull('bin_location_uuid')->orderByDesc('quantity')->limit(20)->pluck('bin_location_uuid'))
            ->orderBy('bin_number')->first());
    }

    /**
     * Keeps an inspection, or posts it.
     *
     * @param array{lines: array<string, array>, note?: ?string} $data per line its results: quantity, grade, remark, disposition, location_uuid, files
     */
    public static function inspect(SalesReturn $return, array $data, bool $isPosted): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        $again  = [];
        $return = DB::transaction(function () use ($return, $data, $isPosted, &$again) {
            $return = SalesReturn::with(['lines.product', 'lines.variant'])->whereKey($return->getKey())->lockForUpdate()->firstOrFail();
            if ($return->lines->sum(fn ($line) => self::waiting($line)) < 1) {
                throw new \RuntimeException("Nothing of {$return->number} waits to be inspected.");
            }
            foreach ($return->lines as $line) {
                $waits = self::waiting($line);
                if ($waits < 1 || !isset($data['lines'][$line->uuid])) {
                    if ($waits > 0 && $isPosted) {
                        throw new \RuntimeException("Say what to do with {$line->product?->name}.");
                    }
                    continue;
                }
                $name   = Fulfilment::thing($line->product, $line->variant)['name'];
                $drafts = collect((array) $data['lines'][$line->uuid])->map(fn ($result) => [
                    'id'            => (string) Str::uuid(), 'quantity' => max(0, (int) data_get($result, 'quantity')), 'grade' => in_array(data_get($result, 'grade'), self::GRADES, true) ? $result['grade'] : null, 'remark' => trim((string) data_get($result, 'remark')) ?: null, 'disposition' => in_array(data_get($result, 'disposition'), self::DISPOSITIONS, true) ? $result['disposition'] : null,
                    'location_uuid' => data_get($result, 'location_uuid') ?: null, 'files' => array_values(array_filter((array) data_get($result, 'files'), 'is_string')), 'is_posted' => false,
                ])->filter(fn ($result) => $result['quantity'] > 0)->values();
                if ($drafts->sum('quantity') > $waits || ($isPosted && $drafts->sum('quantity') !== $waits)) {
                    throw new \RuntimeException("{$name}: {$waits} came back, so decide about {$waits}.");
                }
                if ($isPosted) {
                    $drafts = $drafts->map(function ($result) use ($return, $line, $name, &$again) {
                        if (!$result['grade'] || !$result['disposition']) {
                            throw new \RuntimeException("{$name} needs a grade and a decision.");
                        }
                        $done                                            = self::put($return, $line, $result);
                        $result['disposition'] === 'restock' && $again[] = $line->product_uuid;

                        return array_merge($result, $done, ['is_posted' => true, 'at' => now()->toIso8601String(), 'by' => session('user')]);
                    });
                }
                $line->results = collect((array) $line->results)->where('is_posted', true)->values()->concat($drafts)->all();
                $line->save();
            }
            $return->fill(['status' => 'inspecting', 'inspected_by_uuid' => session('user'), 'note' => array_key_exists('note', $data) ? (trim((string) $data['note']) ?: null) : $return->note]);
            if ($isPosted) {
                $return->inspected_at = now();
                $return->status       = self::stage($return);
                Selling::log($return->salesOrder, 'Return inspected', 'stock', ['return' => $return->number, 'results' => $return->lines->flatMap(fn ($line) => collect((array) $line->results)->map(fn ($result) => ['product' => $line->product?->name, 'units' => $result['quantity'], 'grade' => $result['grade'], 'disposition' => $result['disposition']]))->all()]);
            }
            $return->save();

            return $return;
        });
        $again && rescue(fn () => OrderAllocation::serveWaiting($return->company_uuid, array_unique($again), $return->number));

        return $return;
    }

    /** Units out of the returns bay to where they belong. */
    private static function put(SalesReturn $return, SalesReturnLine $line, array $result): array
    {
        $row   = Inventory::where('uuid', $line->inventory_uuid)->lockForUpdate()->first();
        $units = $result['quantity'];
        $name  = $line->product?->name;
        // a line received in two goes has a row for each
        if (!$row || (int) $row->quantity < $units) {
            $rows = Inventory::where('company_uuid', $return->company_uuid)->where('meta->sales_return_uuid', $return->uuid)->where('product_uuid', $line->product_uuid)->where('variant_uuid', $line->variant_uuid)->where('quantity', '>', 0)->lockForUpdate()->get();
            $row  = $rows->first(fn ($one) => (int) $one->quantity >= $units) ?? throw new \RuntimeException("{$name}: these units are not in the returns bay any more.");
        }
        $meta = self::reference($return) + ['pair_uuid' => (string) Str::uuid(), 'disposition' => $result['disposition'], 'grade' => $result['grade']];
        if ($result['disposition'] === 'supplier') {
            // it waits where it is until somebody sends it back from the purchase order
            $row->update(['meta' => array_merge((array) $row->meta, ['held_for' => 'Return to supplier', 'disposition' => 'supplier'])]);

            return ['location' => $row->binLocation?->bin_number, 'inventory_uuid' => $row->uuid];
        }
        if ($result['disposition'] === 'scrap') {
            $cost = StockControl::cost($row);
            StockControl::change($row, -$units, 'written_off', ['reason' => "Scrapped, return {$return->number}", 'value' => $cost === null ? null : round($cost * $units)] + $meta);

            return ['location' => null, 'cost' => $cost === null ? null : round($cost * $units, 4)];
        }
        $bin = $result['location_uuid'] ? Locations::find($result['location_uuid'], $return->warehouse_uuid) : null;
        if (!$bin) {
            throw new \RuntimeException("Say where {$name} goes.");
        }
        if ($why = Locations::stop($bin, 'putaway')) {
            throw new \RuntimeException($why);
        }
        $isRestock = $result['disposition'] === 'restock';
        if ($isRestock && $line->batch_uuid && in_array(Batch::where('uuid', $line->batch_uuid)->value('status'), ['quarantine', 'hold', 'recalled'], true)) {
            throw new \RuntimeException("Lot {$line->lot_number} is stopped, so {$name} cannot be sold again. Put it in quarantine.");
        }
        $to = StockControl::place(['product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'bin_location_uuid' => $bin->uuid, 'batch_uuid' => $row->batch_uuid, 'lot_number' => $row->lot_number, 'serial_number' => $row->serial_number, 'status' => $isRestock ? 'active' : StockControl::HELD], ['expiry_date_at' => $row->expiry_date_at, 'unit_cost' => $row->unit_cost, 'received_at' => $row->received_at]);
        if ($to->uuid === $row->uuid) {
            return ['location' => $bin->bin_number, 'inventory_uuid' => $row->uuid];
        }
        StockControl::change($row, -$units, 'moved', $meta + ['reason' => ($isRestock ? 'Restocked' : 'Quarantined') . ", return {$return->number}"]);
        StockControl::change($to, $units, 'moved', $meta + ['reason' => ($isRestock ? 'Restocked' : 'Quarantined') . ", return {$return->number}"]);
        $isRestock || $to->update(['meta' => array_merge((array) $to->meta, ['held_for' => "Return {$return->number}, grade {$result['grade']}" . ($result['remark'] ? ": {$result['remark']}" : '')])]);

        return ['location' => $bin->bin_number, 'inventory_uuid' => $to->uuid];
    }

    /* ── Crediting ────────────────────────────────────────────────────── */

    private static function uncredited(SalesReturnLine $line): Collection
    {
        return $line->sales_order_item_uuid ? collect((array) $line->results)->filter(fn ($result) => !empty($result['is_posted']) && empty($result['is_credited'])) : collect();
    }

    /**
     * What the customer gets for what was inspected and not credited yet.
     *
     * @param array<string, bool> $waived fee waived, or charged, per line where somebody said so
     */
    public static function figures(SalesReturn $return, array $waived = []): array
    {
        $return->loadMissing(['lines.product', 'lines.variant', 'lines.item']);
        $taxes = [];
        $lines = $return->lines->map(function ($line) use ($return, $waived, &$taxes) {
            $units = (int) self::uncredited($line)->sum('quantity');
            $extra = $line->is_extra && !collect((array) $line->results)->every(fn ($result) => !empty($result['is_credited']));
            if ($units < 1 && !$extra) {
                return null;
            }
            $value   = $line->is_extra || $line->unit_price === null ? null : (int) round($line->unit_price * $units);
            // a fee is for goods that were fine and simply not wanted
            $isFree  = array_key_exists($line->uuid, $waived) ? (bool) $waived[$line->uuid] : !($line->reason === 'not_needed' && $line->condition === 'unopened');
            $fee     = $value === null || $isFree ? 0 : (int) round($value * (float) $return->fee_percent / 100);
            $credit  = $value === null ? null : $value - $fee;
            $rate    = (float) $line->item?->tax_rate;
            if ($credit && $rate > 0) {
                $tax         = $line->item->tax_name ?: "Tax {$rate}%";
                $taxes[$tax] = ['name' => $tax, 'rate' => $rate, 'base' => ($taxes[$tax]['base'] ?? 0) + $credit];
            }

            return ['uuid' => $line->uuid, 'product' => Fulfilment::thing($line->product, $line->variant), 'units' => $units ?: (int) $line->received, 'unit_price' => $line->is_extra ? null : $line->unit_price, 'value' => $value, 'fee' => $fee, 'is_waived' => $isFree, 'can_charge' => $value !== null && (float) $return->fee_percent > 0, 'credit' => $credit, 'is_extra' => (bool) $line->is_extra];
        })->filter()->values();
        $taxes = array_map(fn ($tax) => $tax + ['amount' => (int) round($tax['base'] * $tax['rate'] / 100)], array_values($taxes));
        $net   = (int) $lines->sum('credit');
        $tax   = (int) array_sum(array_column($taxes, 'amount'));

        return ['lines' => $lines->all(), 'units' => (int) $lines->where('is_extra', false)->sum('units'), 'value' => (int) $lines->sum('value'), 'fee' => (int) $lines->sum('fee'), 'net' => $net, 'taxes' => $taxes, 'tax' => $tax, 'total' => $net + $tax, 'number' => Fulfilment::next('CN-' . now()->format('Y') . '-', 'pallet_sales_returns', 'credit_number')];
    }

    /** @param array{settle_as?: string, waived?: array<string, bool>, tell?: bool} $data */
    public static function credit(SalesReturn $return, array $data): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        $return = DB::transaction(function () use ($return, $data) {
            $return = SalesReturn::with('lines')->whereKey($return->getKey())->lockForUpdate()->firstOrFail();
            if ($return->status !== 'to_credit') {
                throw new \RuntimeException("{$return->number} has nothing to credit.");
            }
            $how = in_array($data['settle_as'] ?? null, self::SETTLE, true) ? $data['settle_as'] : $return->settle_as;
            $how === 'refund' && Fulfilment::allow('approve sales-order');
            $sum  = self::figures($return, (array) ($data['waived'] ?? []));
            $made = ['how' => $how, 'number' => $how === 'replace' ? null : $sum['number'], 'units' => $sum['units'], 'net' => $sum['net'], 'fee' => $sum['fee'], 'taxes' => $sum['taxes'], 'tax' => $sum['tax'], 'total' => $how === 'replace' ? 0 : $sum['total'], 'lines' => $sum['lines'], 'at' => now()->toIso8601String(), 'by' => session('user')];
            if ($how === 'replace') {
                $made['order'] = self::replace($return, $sum['lines']);
            }
            foreach ($return->lines as $line) {
                $one = collect($sum['lines'])->firstWhere('uuid', $line->uuid);
                if ($one && !$line->is_extra && $how !== 'replace') {
                    $line->fee    = (float) $line->fee + $one['fee'];
                    $line->credit = (float) $line->credit + (int) $one['credit'];
                }
                $line->results = collect((array) $line->results)->map(fn ($result) => !empty($result['is_posted']) ? ['is_credited' => true] + $result : $result)->values()->all();
                $line->save();
            }
            $return->fill([
                'settle_as'    => $how, 'credit_number' => $made['number'] ?? $return->credit_number, 'credit_net' => (float) $return->credit_net + ($how === 'replace' ? 0 : $sum['net']), 'credit_tax' => (float) $return->credit_tax + ($how === 'replace' ? 0 : $sum['tax']), 'credit_total' => (float) $return->credit_total + $made['total'], 'credited_at' => now(), 'credited_by_uuid' => session('user'),
                'meta'         => array_merge((array) $return->meta, ['credits' => array_merge((array) data_get($return->meta, 'credits'), [$made])]),
            ]);
            $return->status = self::stage($return->load('lines'));
            $return->save();
            Selling::log($return->salesOrder, $how === 'replace' ? 'Replacement made' : 'Return credited', 'status', ['return' => $return->number, 'number' => $made['number'] ?? data_get($made, 'order.number'), 'amount' => $made['total'], 'how' => $how]);

            return $return;
        });
        if ($return->settle_as !== 'replace') {
            $wrote = Extensions::collect(Extensions::RETURN_CREDITS, $return, false)->values()->all();
            $wrote && $return->update(['meta' => array_merge((array) $return->meta, ['wrote' => $wrote])]);
        }
        !empty($data['tell']) && self::mail($return, 'credited');

        return $return;
    }

    /** The same goods again, free of charge, as a draft somebody places. */
    private static function replace(SalesReturn $return, array $lines): array
    {
        $order = $return->salesOrder;
        $new   = Selling::save(null, [
            'customer_uuid' => $order->customer_uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'delivery_method' => $order->delivery_method, 'contact' => $order->contact, 'ship_to' => $order->ship_to, 'bill_to' => $order->bill_to, 'internal_note' => "Replaces {$return->number} of {$order->order_number}", 'meta' => ['replaces_return' => $return->uuid],
            'lines'         => collect($lines)->where('is_extra', false)->map(fn ($line) => ['product_uuid' => $line['product']['uuid'], 'variant_uuid' => $line['product']['variant_uuid'], 'quantity' => $line['units'], 'unit_price' => 0])->values()->all(),
        ]);

        return ['id' => $new->public_id, 'number' => $new->order_number];
    }

    public static function cancel(SalesReturn $return): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        if ((int) $return->received_units > 0 || in_array($return->status, ['cancelled', 'closed'], true)) {
            throw new \RuntimeException("{$return->number} " . ($return->status === 'cancelled' ? 'is cancelled already.' : 'has goods on it already, so it has to be finished.'));
        }
        $pickup = Delivery::find($return->fleetops_order_uuid);
        if ($pickup && ($pickup->started || $pickup->dispatched || $pickup->driver_assigned_uuid)) {
            throw new \RuntimeException('A driver is on the way for it. Cancel the order in Fleet-Ops first.');
        }
        $pickup && !in_array($pickup->status, ['canceled', 'cancelled', 'completed'], true) && $pickup->cancel();
        $return->update(['status' => 'cancelled']);
        Selling::log($return->salesOrder, 'Return cancelled', 'status', ['return' => $return->number]);

        return $return;
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function only($query, ?string $view)
    {
        return match ($view) {
            'expected', 'received', 'inspecting', 'to_credit', 'closed' => $query->where('pallet_sales_returns.status', $view),
            default                                                     => $query->where('pallet_sales_returns.status', '!=', 'cancelled'),
        };
    }

    public static function row(SalesReturn $return): array
    {
        $order = $return->salesOrder;

        return [
            'uuid' => $return->uuid, 'public_id' => $return->public_id, 'number' => $return->number, 'status' => $return->status, 'order' => ['uuid' => $order?->uuid, 'id' => $order?->public_id, 'number' => $order?->order_number], 'customer' => $order?->customer?->name, 'method' => $return->method, 'units' => (int) $return->units, 'received' => (int) $return->received_units, 'due' => StockControl::at($return->window_start ?? $return->window_end), 'currency' => $return->currency, 'created_at' => StockControl::at($return->created_at),
        ];
    }

    public static function show(SalesReturn $return): array
    {
        $return->loadMissing(['lines.product', 'lines.variant', 'salesOrder.customer', 'warehouse']);
        $order  = $return->salesOrder;
        $pickup = Delivery::find($return->fleetops_order_uuid);
        $bins   = BinLocation::withOnly(['zone'])->whereIn('uuid', $return->lines->flatMap(fn ($line) => collect((array) $line->results)->pluck('location_uuid'))->filter()->unique())->get()->keyBy('uuid');

        return self::row($return) + [
            'order_window' => self::window($order), 'contact' => Backorders::contact($order), 'warehouse' => ['uuid' => $return->warehouse_uuid, 'name' => $return->warehouse?->name], 'window' => [StockControl::at($return->window_start), StockControl::at($return->window_end)], 'settle_as' => $return->settle_as, 'fee_percent' => (float) $return->fee_percent, 'note' => $return->note, 'files' => self::files((array) data_get($return->meta, 'files')), 'carrier' => data_get($return->meta, 'carrier'), 'tracking_number' => data_get($return->meta, 'tracking_number'), 'carrier_label' => CarrierShipping::ofReturn($return),
            'created_by'   => StockControl::person($return->created_by_uuid)['name'] ?? null, 'received_at' => StockControl::at($return->received_at), 'received_by' => StockControl::person($return->received_by_uuid)['name'] ?? null, 'dock' => $return->received_dock, 'inspected_at' => StockControl::at($return->inspected_at), 'inspected_by' => StockControl::person($return->inspected_by_uuid)['name'] ?? null, 'collected_at' => data_get($return->meta, 'collected_at'), 'pickup' => $pickup ? Delivery::row($pickup) : null,
            'lines'        => $return->lines->map(fn ($line) => [
                'uuid'    => $line->uuid, 'product' => Fulfilment::thing($line->product, $line->variant), 'lot' => $line->lot_number, 'shipped' => (int) $line->shipped, 'expected' => (int) $line->expected, 'received' => (int) $line->received, 'open' => self::open($line), 'closed_short' => (int) $line->closed_short, 'waiting' => self::waiting($line), 'reason' => $line->reason, 'condition' => $line->condition, 'is_extra' => (bool) $line->is_extra, 'sold_on' => data_get($line->meta, 'sold_on'), 'unit_price' => $line->unit_price, 'unit_cost' => $line->unit_cost, 'fee' => (float) $line->fee, 'credit' => $line->credit,
                'results' => collect((array) $line->results)->map(fn ($result) => ['to' => isset($result['location_uuid']) ? StockControl::bin($bins[$result['location_uuid']] ?? null) : null, 'files' => self::files((array) ($result['files'] ?? []))] + $result)->values()->all(),
            ])->values()->all(),
            'bay'          => StockControl::bin(Warehouses::defaultLocation($return->warehouse, 'returns')), 'quarantine' => StockControl::bin(Warehouses::defaultLocation($return->warehouse, 'quarantine')), 'credit_number' => $return->credit_number, 'credit_total' => (float) $return->credit_total, 'credits' => (array) data_get($return->meta, 'credits'), 'wrote' => (array) data_get($return->meta, 'wrote'),
            'figures'      => $return->status === 'to_credit' ? self::figures($return) : null, 'books' => $return->status === 'to_credit' ? Extensions::collect(Extensions::RETURN_CREDITS, $return, true)->values()->all() : [], 'refusal' => Fulfilment::refusal('return sales-order'), 'refund_refusal' => Fulfilment::refusal('approve sales-order'),
        ];
    }

    /** Photos with their addresses. */
    private static function files(array $uuids): array
    {
        return $uuids ? \Fleetbase\Models\File::whereIn('uuid', $uuids)->get()->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $file->url])->values()->all() : [];
    }

    /** Where each line would go, for the inspection to start from. */
    public static function targets(SalesReturn $return): array
    {
        return $return->lines->mapWithKeys(fn ($line) => [$line->uuid => ['restock' => self::target($return, $line, 'restock', self::waiting($line)), 'quarantine' => self::target($return, $line, 'quarantine', 1)]])->all();
    }

    /** The Returns tab of an order. */
    public static function tab(SalesOrder $order): array
    {
        $returns = SalesReturn::with('lines')->where('sales_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->orderByDesc('id')->get();
        $results = $returns->flatMap->lines->flatMap(fn ($line) => collect((array) $line->results)->where('is_posted', true));
        $order->loadMissing(['items', 'customer']);

        return [
            'shipped'  => (int) $order->items->sum('quantity_fulfilled'), 'returned' => (int) $returns->sum('received_units'), 'open' => (int) $returns->flatMap->lines->sum(fn ($line) => self::open($line)), 'restocked' => (int) $results->where('disposition', 'restock')->sum('quantity'), 'scrapped' => (int) $results->where('disposition', 'scrap')->sum('quantity'), 'scrapped_cost' => $results->where('disposition', 'scrap')->contains(fn ($one) => ($one['cost'] ?? null) === null) ? null : (float) $results->where('disposition', 'scrap')->sum('cost'), 'credited' => (float) $returns->sum('credit_total'),
            'currency' => $order->currency ?: PalletSettings::currency(), 'returns' => $returns->map(fn ($return) => self::show($return))->values()->all(), 'can' => (int) self::returnable($order)->sum('can'), 'window' => self::window($order), 'refusal' => Fulfilment::refusal('return sales-order'),
            'ledger'   => $returns->isEmpty() ? [] : array_values(array_filter(Shipping::movements($order, ['returned', 'moved', 'written_off']), fn ($row) => $row['type'] !== 'moved' || $row['units'] > 0)),
        ];
    }

    /* ── On paper ─────────────────────────────────────────────────────── */

    /** The credit note, or the paper that goes in the box. */
    public static function pdf(SalesReturn $return, ?string $number = null): string
    {
        if (!class_exists(Pdf::class)) {
            throw new \RuntimeException('PDFs cannot be made on this server.');
        }
        $credit  = $number ? collect((array) data_get($return->meta, 'credits'))->firstWhere('number', $number) : null;
        $order   = $return->salesOrder;
        $company = Company::where('uuid', $return->company_uuid)->first();
        $set     = (array) PalletSettings::get('purchasing.pdf', []);
        $money   = fn ($amount) => PurchaseDocument::money($amount === null ? null : (float) $amount, $return->currency);
        $address = (array) $order->ship_to;
        $house   = Fulfilment::warehouse($return->warehouse);
        $paper   = [
            'title'    => $credit ? ($credit['how'] === 'refund' ? 'REFUND' : 'CREDIT NOTE') : 'RETURN', 'number' => $credit ? $credit['number'] : $return->number, 'company' => ($set['company_name'] ?? null) ?: $company?->name, 'address' => ($set['address'] ?? null) ?: ($company ? PurchaseDocument::address($company) : null), 'tax_number' => $set['tax_number'] ?? null, 'date' => Carbon::parse($credit['at'] ?? $return->created_at)->format('M j, Y'),
            'customer' => ['name' => $order->customer?->name ?? '—', 'line' => Fulfilment::place($order->bill_to ?: $address)], 'facts' => array_values(array_filter([['Order', $order->order_number], $credit ? ['Return', $return->number] : null, !$credit && $house ? ['Send to', implode(', ', array_filter([$house['name'], $house['line']]))] : null, !$credit && $return->window_end ? ['By', $return->window_end->format('M j, Y')] : null])),
            'lines'    => $credit ? collect($credit['lines'])->where('is_extra', false)->map(fn ($line) => [$line['product']['name'], $line['product']['sku'] ?: '—', $line['units'], $money($line['unit_price']), $money($line['value']), $line['fee'] ? $money(-$line['fee']) : '—', $money($line['credit'])])->values()->all() : $return->lines->where('is_extra', false)->map(fn ($line) => [Fulfilment::thing($line->product, $line->variant)['name'], $line->variant?->sku ?: $line->product?->sku ?: '—', $line->expected, str_replace('_', ' ', ucfirst((string) $line->reason))])->values()->all(),
            'heads'    => $credit ? ['Product', 'SKU', 'Qty', 'Unit', 'Value', 'Fee', 'Credit'] : ['Product', 'SKU', 'Qty', 'Reason'], 'sums' => $credit ? array_merge([['Net', $money($credit['net'])]], array_map(fn ($tax) => [$tax['name'], $money($tax['amount'])], $credit['taxes']), [["Total {$return->currency}", $money($credit['total'])]]) : [], 'foot' => $credit ? ($set['footer'] ?? null) : 'Put this paper in the box, so we know what it is for.',
        ];
        $pdf = Pdf::loadHTML(view()->file(__DIR__ . '/../../resources/views/sales-return.blade.php', ['paper' => $paper])->render())->setPaper('a4');

        return $pdf->output();
    }

    /** Tells the customer. Only when somebody asked for it; the order's activity says whether it went. */
    private static function mail(SalesReturn $return, string $what): ?string
    {
        $order   = $return->salesOrder;
        $contact = Backorders::contact($order);
        $to      = $contact['email'] ?? null;
        if (!filter_var((string) $to, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $company = PalletSettings::get('purchasing.pdf.company_name') ?: (string) DB::table('companies')->where('uuid', $return->company_uuid)->value('name');
        $first   = Str::before((string) ($contact['name'] ?? ''), ' ') ?: 'there';
        $credit  = collect((array) data_get($return->meta, 'credits'))->last();
        $window  = $return->window_start ? ' on ' . $return->window_start->format('M j, H:i') . ($return->window_end ? '–' . $return->window_end->format('H:i') : '') : '';
        $subject = $what === 'created' ? "Your return {$return->number}" : ($credit['how'] === 'replace' ? "A replacement for {$return->number}" : "{$credit['number']} for your return {$return->number}");
        $text    = "Hi {$first}, " . match (true) {
            $what === 'created' && $return->method === 'fleetops' => "our driver collects your return of {$return->units} units from order {$order->order_number}{$window}. Please put the attached paper in the box.",
            $what === 'created'                                   => "your return of {$return->units} units from order {$order->order_number} is {$return->number}. Please put the attached paper in the box.",
            $credit['how'] === 'replace'                          => "we are sending {$credit['units']} units again on order " . data_get($credit, 'order.number') . '.',
            default                                               => 'your return is checked. ' . PurchaseDocument::money((float) $credit['total'], $return->currency) . ' is ' . ($credit['how'] === 'refund' ? 'refunded' : 'credited') . '; the details are attached.',
        } . "\n\nRegards, {$company}";
        try {
            $number = $what === 'created' ? null : $credit['number'];
            $files  = $what === 'credited' && !$number ? [] : [['name' => ($number ?? $return->number) . '.pdf', 'mime' => 'application/pdf', 'content' => self::pdf($return, $number)]];
            Mail::to($to)->send(new PurchaseOrderMail($subject, $text, $files, null, DB::table('users')->where('uuid', session('user'))->value('email')));
        } catch (\Throwable $failed) {
            report($failed);
            Selling::log($order, 'Email failed', 'emails', ['to' => $to, 'subject' => $subject, 'error' => Str::limit($failed->getMessage(), 200)]);

            return null;
        }
        Selling::log($order, 'Emailed', 'emails', ['to' => $to, 'subject' => $subject]);

        return $to;
    }
}
