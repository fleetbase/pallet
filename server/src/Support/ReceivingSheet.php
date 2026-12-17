<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** What the receiving sheet reads: the lines still to come, what a scan is, and where things may go. */
class ReceivingSheet
{
    public static function show(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'supplier', 'warehouse']);
        $warehouse = $order->warehouse;
        $draft     = Receiving::draftOf($order);
        $packs     = self::packs($order);
        $place     = fn (string $which) => $warehouse ? StockControl::bin(Warehouses::defaultLocation($warehouse, $which)) : null;
        $blind     = (bool) PalletSettings::get('receiving.blind', false) && !Access::can(Receiving::ACCEPT_OVER);

        return [
            'order'    => ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'status' => Purchasing::stage($order), 'revision' => max(1, (int) $order->revision), 'expected_at' => $order->expected_delivery_at?->format('Y-m-d'), 'supplier' => $order->supplier?->name, 'supplier_uuid' => $order->supplier_uuid, 'currency' => $order->currency, 'warehouse' => $warehouse ? ['uuid' => $warehouse->uuid, 'id' => $warehouse->public_id, 'name' => $warehouse->name] : null],
            'receipt'  => ['number' => $draft?->number ?? Receiving::nextNumber(), 'is_saved' => (bool) $draft, 'public_id' => $draft?->public_id, 'started_by' => StockControl::person($draft?->started_by_uuid ?: session('user'))['name'] ?? null, 'started_at' => $draft?->started_at?->toIso8601String(), 'delivery_note' => $draft?->delivery_note, 'dock_uuid' => $draft?->dock_uuid, 'arrived_at' => $draft?->arrived_at?->toIso8601String(), 'put_away_later' => (bool) $draft?->put_away_later, 'draft' => $draft?->draft],
            'refusal'  => Receiving::refusal($order),
            'notes'    => array_values(array_filter([Receiving::isEarly($order) ? 'first_deliveries' : null, data_get($order->supplier?->meta, 'terms.must_confirm') && !$order->confirmed_at ? 'not_confirmed' : null])),
            'currency' => PalletSettings::currency(),
            // the order is in a currency nobody gave a rate for, so its costs cannot be put on stock
            'no_rate'  => $order->currency && PurchaseApprovals::inCompanyCurrency(1, $order->currency) === null ? $order->currency : null,
            'docks'    => $warehouse ? DB::table('pallet_warehouse_docks')->where('warehouse_uuid', $warehouse->uuid)->whereNull('deleted_at')->where(fn ($query) => $query->whereNull('direction')->orWhere('direction', '!=', 'outbound'))->orderBy('dock_number')->get(['uuid', 'dock_number as name', 'status'])->all() : [],
            'settings' => ['tolerance' => Receiving::tolerance($order), 'blind' => $blind, 'short' => PalletSettings::get('receiving.short_receipts', 'keep_open'), 'damage_reasons' => array_values((array) PalletSettings::get('receiving.damage_reasons')), 'can_accept_over' => Access::can(Receiving::ACCEPT_OVER)],
            'places'   => ['quarantine' => $place('quarantine'), 'damaged' => $place('damaged') ?? $place('quarantine'), 'receiving' => $place('receiving')],
            'lines'    => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values()->map(fn ($item) => self::line($item, $order, $warehouse, $packs, $blind))->all(),
        ];
    }

    private static function line(PurchaseOrderItem $item, PurchaseOrder $order, ?Warehouse $warehouse, array $packs, bool $isBlind): array
    {
        $product = $item->product;
        $left    = (int) $item->outstanding_quantity;
        $at      = $warehouse && $product && $left > 0 ? self::landsIn($order, $warehouse, $product, $left) : null;
        $later   = $item->confirmed_for_at && $item->confirmed_for_at->isFuture() ? ['units' => max(0, (int) $item->quantity - (int) $item->confirmed_quantity), 'at' => $item->confirmed_for_at->format('Y-m-d')] : null;

        return [
            'item'        => $item->uuid, 'name' => ($product?->name ?? $item->sku ?? 'A line') . ($item->variant ? " · {$item->variant->name}" : ''), 'sku' => $item->variant?->sku ?? $product?->sku ?? $item->sku, 'supplier_sku' => $item->supplier_sku, 'product_uuid' => $item->product_uuid, 'product_id' => $product?->public_id, 'photo' => $product?->photo_url,
            'ordered'     => $isBlind ? null : (int) $item->quantity, 'received' => (int) $item->quantity_received, 'closed_short' => (int) $item->closed_short, 'outstanding' => $isBlind ? null : $left, 'is_done' => $left <= 0, 'allowance' => $isBlind ? 0 : Receiving::allowance($item, Receiving::tolerance($order)),
            'unit_cost'   => Receiving::unitCost($item, $order), 'lot_tracked' => (bool) $product?->is_lot_tracked, 'serialized' => (bool) $product?->is_serialized, 'perishable' => (bool) $product?->is_perishable, 'needs_check' => Receiving::needsCheck($order, $product), 'shelf_days' => $product?->shelf_life_days ? (int) $product->shelf_life_days : null, 'min_days' => Receiving::shelfDays($product),
            'pack'        => $packs[$item->product_uuid] ?? null, 'later' => $later, 'location' => StockControl::bin($at),
        ];
    }

    /** How many come in the supplier's case, per product. */
    private static function packs(PurchaseOrder $order): array
    {
        return !$order->supplier_uuid ? [] : ProductSupplier::where('supplier_uuid', $order->supplier_uuid)->whereIn('product_uuid', $order->items->pluck('product_uuid'))->where('pack_size', '>', 1)->get(['product_uuid', 'pack_size'])->mapWithKeys(fn ($row) => [$row->product_uuid => (int) $row->pack_size])->all();
    }

    /**
     * Where a line lands when nobody says: what needs a check in quarantine, else the first put-away rule that
     * applies, the place the order names, the warehouse's receiving default, and then any location with room.
     */
    public static function landsIn(PurchaseOrder $order, Warehouse $warehouse, ?Product $product, int $units = 1): ?BinLocation
    {
        $receiving = fn () => ($order->receive_into_uuid && $order->warehouse_uuid === $warehouse->uuid ? Locations::find($order->receive_into_uuid, $warehouse->uuid) : null) ?? Warehouses::defaultLocation($warehouse, 'receiving');
        if (Receiving::needsCheck($order, $product) && ($apart = Warehouses::defaultLocation($warehouse, 'quarantine'))) {
            return $apart;
        }
        $isSuggested = PalletSettings::get('receiving.default_putaway', 'suggested') === 'suggested';
        $ruled       = $isSuggested && $product ? PutAway::suggest($warehouse, $product, $units) : null;
        if ($ruled && $ruled['rule'] && $ruled['location']) {
            return Locations::find($ruled['location']['uuid'], $warehouse->uuid);
        }

        return $receiving() ?? (!empty($ruled['location']) ? Locations::find($ruled['location']['uuid'], $warehouse->uuid) : null);
    }

    /** Where units of a line could go, best first, with why and how much room there is. */
    public static function places(PurchaseOrder $order, PurchaseOrderItem $item, int $units, ?string $lot = null, ?string $expires = null): array
    {
        $warehouse = Warehouse::where('uuid', $item->warehouse_uuid ?: $order->warehouse_uuid)->firstOrFail();
        // a row that is not there yet, so the same suggestions apply as for stock that is
        $row = (new Inventory(['company_uuid' => $order->company_uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $warehouse->uuid, 'lot_number' => $lot, 'expiry_date_at' => $expires ? Carbon::parse($expires) : null]))->setRelation('product', $item->product)->setRelation('warehouse', $warehouse);

        return StockMoves::suggest($row, max(1, $units), 12);
    }

    /* ── Scanning ───────────────────────────────────────────────────────── */

    /**
     * What a code is, for this order. `current` is the line being worked on, so a serial or a lot
     * that nothing else claims belongs to it.
     *
     * @return array{kind: string, item?: string, units?: int, lot?: ?string, serial?: ?string, expires?: ?string, made?: ?string, message?: string, record?: array}
     */
    public static function scan(PurchaseOrder $order, string $code, ?string $current = null, bool $wantsNote = false): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['kind' => 'nothing', 'message' => 'Scan or type a code.'];
        }
        $order->loadMissing(['items.product', 'items.variant']);
        $label = Gs1::read($code);
        $packs = self::packs($order);
        if ($label) {
            $item = $label['gtin'] ? self::byGtin($order, $label['gtin'], $packs) : [$order->items->firstWhere('uuid', $current), 1];
            if ($item[0]) {
                return self::hit($item[0], ['units' => $label['serial'] ? 1 : ($label['count'] ?? $item[1]), 'lot' => $label['lot'], 'serial' => $label['serial'], 'expires' => $label['expires'], 'made' => $label['made'], 'is_label' => true]);
            }

            return ['kind' => 'nothing', 'message' => "The item {$label['gtin']} on this label is not on the order."];
        }
        if ($found = self::byCode($order, $code, $packs)) {
            return self::hit($found[0], ['units' => $found[1]]);
        }
        $line = $order->items->firstWhere('uuid', $current);
        if ($line?->product?->is_serialized) {
            return self::hit($line, ['units' => 1, 'serial' => $code]);
        }
        $any = Scan::resolve($code, $order->warehouse_uuid);
        if ($any['kind'] === 'location') {
            return ['kind' => 'location', 'record' => $any['record']];
        }
        if (in_array($any['kind'], ['product', 'variant'], true)) {
            return ['kind' => 'nothing', 'message' => ($any['record']['product']['name'] ?? $any['record']['name']) . ' is not on this order.'];
        }
        if ($any['kind'] === 'purchase_order') {
            return $any['record']['uuid'] === $order->uuid ? ['kind' => 'order'] : ['kind' => 'nothing', 'message' => "That is {$any['record']['name']}, another order."];
        }
        if ($wantsNote) {
            return ['kind' => 'delivery_note', 'value' => $code];
        }
        if ($line?->product?->is_lot_tracked) {
            return self::hit($line, ['units' => 0, 'lot' => $code]);
        }

        return ['kind' => 'nothing', 'message' => "Nothing on this order has the code “{$code}”."];
    }

    private static function hit(PurchaseOrderItem $item, array $more): array
    {
        $serial = $more['serial'] ?? null;
        $held   = $serial ? Receiving::serialsHeld([$serial])[$serial] ?? null : null;

        return ['kind' => 'line', 'item' => $item->uuid, 'name' => $item->product?->name] + ($held ? ['refused' => "{$serial} is already in stock at {$held}, so it was not added. Check the label.", 'held_at' => $held] : []) + $more;
    }

    /** @return array{0: ?PurchaseOrderItem, 1: int} */
    private static function byCode(PurchaseOrder $order, string $code, array $packs): ?array
    {
        $open = $order->items->sortByDesc(fn ($item) => $item->outstanding_quantity > 0);
        $same = fn (?string $value) => $value !== null && $value !== '' && strcasecmp($value, $code) === 0;
        $own  = $open->first(fn ($item) => $same($item->variant?->barcode) || $same($item->variant?->sku) || (!$item->variant_uuid && ($same($item->product?->barcode) || $same($item->product?->sku) || $same($item->product?->public_id))));
        if ($own) {
            return [$own, 1];
        }
        // the supplier's own code is on the case
        $case = $open->first(fn ($item) => $same($item->supplier_sku)) ?? $open->firstWhere('product_uuid', ProductSupplier::where('company_uuid', $order->company_uuid)->where('supplier_uuid', $order->supplier_uuid)->where('supplier_sku', $code)->value('product_uuid'));
        if ($case) {
            return [$case, $packs[$case->product_uuid] ?? 1];
        }

        return preg_match('/^\d{12,14}$/', $code) && ($gtin = self::byGtin($order, $code, $packs))[0] ? $gtin : null;
    }

    /** @return array{0: ?PurchaseOrderItem, 1: int} */
    private static function byGtin(PurchaseOrder $order, string $gtin, array $packs): array
    {
        $codes = Gs1::barcodes($gtin);
        $open  = $order->items->sortByDesc(fn ($item) => $item->outstanding_quantity > 0);
        $one   = $open->first(fn ($item) => in_array($item->variant?->barcode ?: $item->product?->barcode, $codes, true));
        if ($one) {
            return [$one, 1];
        }
        // a case's GTIN is the item's with a digit in front and another check digit
        $core = strlen($gtin) === 14 && $gtin[0] !== '0' ? substr($gtin, 1, 12) : null;
        $case = $core ? $open->first(fn ($item) => ($barcode = $item->variant?->barcode ?: $item->product?->barcode) && ctype_digit($barcode) && substr(str_pad($barcode, 13, '0', STR_PAD_LEFT), 0, 12) === $core) : null;

        return $case ? [$case, $packs[$case->product_uuid] ?? 1] : [null, 1];
    }

    /** Check a pasted list: each serial is new, twice in the list, or somewhere in stock. */
    public static function serials(array $serials): array
    {
        $all  = collect($serials)->map(fn ($serial) => trim((string) $serial))->filter()->values();
        $held = Receiving::serialsHeld($all->unique()->all());
        $seen = [];

        return $all->map(function ($serial) use ($held, &$seen) {
            $isTwice       = isset($seen[$serial]);
            $seen[$serial] = true;

            return ['serial' => $serial, 'held_at' => $held[$serial] ?? null, 'is_twice' => $isTwice];
        })->all();
    }

    /* ── The review ─────────────────────────────────────────────────────── */

    /** The plan as the review reads it. */
    public static function review(PurchaseOrder $order, array $data): array
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $plan  = Receiving::plan($order, $data);
        $moves = $plan['movements'];
        $units = fn (string $state) => (int) $moves->where('state', $state)->sum('quantity');
        $at    = fn (string $state) => $moves->where('state', $state)->map(fn ($move) => $move['bin']?->bin_number)->filter()->unique()->values()->all();
        // serials of one product in one place read as one row
        $rows  = $moves->groupBy(fn ($move) => implode('|', [$move['item']->uuid, $move['bin']?->uuid, $move['lot'], $move['expires'], $move['state']]))->map(fn ($same) => ['item' => $same[0]['item']->uuid, 'name' => $same[0]['name'], 'lot' => $same[0]['lot'], 'expires' => $same[0]['expires'], 'serials' => $same->pluck('serial')->filter()->values()->all(), 'location' => $same[0]['bin']?->bin_number, 'quantity' => (int) $same->sum('quantity'), 'state' => $same[0]['state'], 'unit_cost' => $same[0]['unit_cost'], 'value' => $same[0]['unit_cost'] !== null ? round($same[0]['unit_cost'] * $same->sum('quantity')) : null])->values();
        $closes = collect($plan['closing'])->mapWithKeys(fn ($close) => [$close['item']->uuid => $close['units']]);
        $open   = $order->items->map(fn ($item) => ['name' => $item->product?->name ?? $item->sku, 'units' => max(0, $item->outstanding_quantity - ($plan['taken'][$item->uuid] ?? 0) - ($closes[$item->uuid] ?? 0)), 'at' => $item->confirmed_for_at?->isFuture() ? $item->confirmed_for_at->format('Y-m-d') : null])->where('units', '>', 0)->values();

        return [
            'problems'      => $plan['problems'], 'confirm' => $plan['confirm'], 'units' => (int) $moves->sum('quantity'), 'lines' => $moves->pluck('item.uuid')->unique()->count(),
            'available'     => $units('available'), 'quarantine' => $units('quarantine'), 'damaged' => $units('damaged'), 'places' => ['quarantine' => $at('quarantine'), 'damaged' => $at('damaged')],
            'value'         => round($moves->sum(fn ($move) => $move['quantity'] * ($move['unit_cost'] ?? 0))), 'unpriced' => $moves->whereNull('unit_cost')->pluck('name')->unique()->values()->all(), 'currency' => PalletSettings::currency(),
            'movements'     => $rows->all(), 'averages' => $plan['averages'],
            'open'          => $open->all(), 'closing' => collect($plan['closing'])->map(fn ($close) => ['name' => $close['name'], 'units' => $close['units']])->all(),
            'discrepancies' => collect($plan['discrepancies'])->map(fn ($one) => ['type' => $one['type'], 'name' => $one['item']->product?->name ?? $one['item']->sku, 'quantity' => $one['quantity'], 'resolution' => $one['resolution'], 'status' => $one['status']])->all(),
            'next_status'   => $open->isEmpty() ? 'received' : 'partial',
            'labels'        => ['lines' => $rows->filter(fn ($row) => !$row['serials'])->count(), 'serials' => $moves->whereNotNull('serial')->count()],
            'tasks'         => ($data['put_away_later'] ?? false) ? $rows->where('state', 'available')->count() : 0,
        ];
    }

    /** What a receiver without a screen writes on: the lines, without how many are expected. */
    public static function blindList(PurchaseOrder $order): string
    {
        $order->loadMissing(['items.product', 'items.variant', 'supplier', 'warehouse']);

        return self::pdf('receiving-list', ['order' => $order, 'number' => Receiving::draftOf($order)?->number ?? Receiving::nextNumber(), 'lines' => $order->items->filter(fn ($item) => $item->outstanding_quantity > 0)->sortBy([['position', 'asc'], ['id', 'asc']])->values()]);
    }

    public static function pdf(string $view, array $with): string
    {
        if (!class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            throw new \RuntimeException('PDFs cannot be made on this server.');
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadHTML(view()->file(__DIR__ . "/../../resources/views/{$view}.blade.php", $with)->render())->setPaper('a4')->output();
    }

    /** One label per line received, and one per serial. */
    public static function labels(Receipt $receipt): array
    {
        $receipt->loadMissing(['lines.product', 'lines.location']);

        return $receipt->lines->groupBy(fn ($line) => $line->serial_number ?: implode('|', [$line->product_uuid, $line->lot_number, $line->bin_location_uuid, $line->state]))->values()->map(fn ($same) => ['name' => $same[0]->product?->name, 'sku' => $same[0]->product?->sku, 'code' => $same[0]->serial_number ?: ($same[0]->lot_number ?: ($same[0]->product?->barcode ?: $same[0]->product?->sku)), 'kind' => $same[0]->serial_number ? 'serial' : ($same[0]->lot_number ? 'lot' : 'product'), 'lot' => $same[0]->lot_number, 'expires' => $same[0]->expiry_date_at?->format('Y-m-d'), 'location' => $same[0]->location?->bin_number, 'quantity' => (int) $same->sum('quantity'), 'receipt' => $receipt->number])->all();
    }
}
