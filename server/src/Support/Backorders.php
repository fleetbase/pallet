<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lines there is not enough stock for, and what was decided about each.
 *
 * `decision.kind` on a line: partial (ship what there is, the rest when it comes in), complete
 * (wait and ship it all at once), substitute (another product, `decision.substitute.status`
 * asked until the customer agrees), transfer (bring it from another warehouse) or second
 * (ship it from there). A line without one is undecided. Units cancelled leave no decision.
 */
class Backorders
{
    public const KINDS = ['partial', 'complete', 'substitute', 'transfer', 'second', 'cancel'];

    /* ── Which lines ────────────────────────────────────────────────────── */

    /** Whether a line of an open order waits for a decision or for stock: something is short and nothing more can be held for it now. */
    public static function isShort(array $entry, array $line): bool
    {
        return $line['asked'] > 0 || ($line['short'] > 0 && ($line['free'] === 0 || $entry['firm'] > 0));
    }

    /**
     * Every short line, oldest order first.
     *
     * @param Collection<int, array>|null $entries what OrderAllocation::forCompany() gave, when the caller has it
     */
    public static function lines(?Collection $entries = null): Collection
    {
        self::expire();
        $entries ??= OrderAllocation::forCompany(session('company'));

        return $entries->flatMap(fn ($entry) => collect($entry['lines'])->filter(fn ($line) => self::isShort($entry, $line))->map(fn ($line) => $line + ['order_uuid' => $entry['uuid'], 'order_id' => $entry['id'], 'order_number' => $entry['order_number']]))->values();
    }

    /** The short lines as the list shows them. */
    public static function rows(array $by = [], ?Collection $entries = null): Collection
    {
        $lines    = self::lines($entries);
        $orders   = SalesOrder::withOnly(['customer', 'warehouse'])->whereIn('uuid', $lines->pluck('order_uuid')->unique())->get()->keyBy('uuid');
        $products = Product::withOnly([])->whereIn('uuid', $lines->pluck('product_uuid')->unique())->get()->keyBy('uuid');
        $variants = ProductVariant::withOnly([])->whereIn('uuid', $lines->pluck('variant_uuid')->filter()->unique())->get()->keyBy('uuid');

        return $lines->map(function ($line) use ($orders, $products, $variants) {
            $order   = $orders[$line['order_uuid']];
            $product = $products[$line['product_uuid']] ?? null;
            $variant = $variants[$line['variant_uuid']] ?? null;
            $cover   = $line['cover'][0] ?? null;

            return [
                'uuid'     => $line['item_uuid'], 'order' => ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'channel' => $order->channel ?: 'manual'], 'customer' => $order->customer ? ['uuid' => $order->customer->uuid, 'name' => $order->customer->name] : null, 'warehouse' => $order->warehouse ? ['uuid' => $order->warehouse->uuid, 'name' => $order->warehouse->name] : null,
                'product'  => ['uuid' => $product?->uuid, 'public_id' => $product?->public_id, 'name' => trim(($product?->name ?? 'A product') . ($variant ? " · {$variant->name}" : '')), 'photo' => $product?->photo_url], 'sku' => $variant?->sku ?: $product?->sku, 'supplier_uuid' => $product?->supplier_uuid,
                'ordered'  => $line['ordered'] - $line['closed'], 'allocated' => $line['firm'], 'short' => $line['short'] + $line['asked'], 'uncovered' => $line['uncovered'],
                'cover'    => $cover ? ['order' => $cover['order'], 'id' => $cover['id'], 'units' => $cover['quantity'], 'all' => $line['uncovered'] === 0] : null, 'eta' => $cover && $cover['expected'] ? Carbon::parse($cover['expected'])->format('Y-m-d') : null,
                'decision' => self::shown($line['decision']), 'ship_by' => $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at)->format('Y-m-d') : null, 'created_at' => $order->created_at?->toIso8601String(),
            ];
        })->filter(function ($row) use ($by) {
            $text = mb_strtolower(trim((string) ($by['query'] ?? '')));
            $kind = match (true) {
                !$row['decision']                                            => 'undecided',
                ($row['decision']['substitute']['status'] ?? '') === 'asked' => 'asked',
                default                                                      => $row['decision']['kind'],
            };

            return (empty($by['decision']) || $by['decision'] === $kind) && (empty($by['covered']) || ($by['covered'] === 'po') === (bool) $row['cover']) && (empty($by['warehouse']) || $by['warehouse'] === ($row['warehouse']['uuid'] ?? null)) && (empty($by['channel']) || $by['channel'] === $row['order']['channel'])
                && (empty($by['ids']) || in_array($row['uuid'], $by['ids'], true)) && ($text === '' || str_contains(mb_strtolower(implode(' ', [$row['order']['number'], $row['customer']['name'] ?? '', $row['product']['name'], $row['sku']])), $text));
        })->values();
    }

    /** What the three cards under the list say. */
    public static function summary(Collection $rows): array
    {
        $part  = fn ($some) => ['orders' => $some->pluck('order.uuid')->unique()->count(), 'units' => (int) $some->sum('short'), 'lines' => $some->count()];
        $asked = $rows->filter(fn ($row) => ($row['decision']['substitute']['status'] ?? '') === 'asked');
        $po    = $rows->diffKeys($asked)->filter(fn ($row) => $row['cover'] && $row['decision']);

        return ['undecided' => $part($rows->whereNull('decision')), 'waiting' => $part($po) + ['next' => $po->pluck('eta')->filter()->min()], 'asked' => $part($asked)];
    }

    /** A decision as the screens read it: without the token that answers it. */
    public static function shown(mixed $decision): ?array
    {
        if (!data_get($decision, 'kind')) {
            return null;
        }
        $decision = (array) $decision;
        if (isset($decision['substitute'])) {
            $decision['substitute'] = array_diff_key((array) $decision['substitute'], ['token' => 1]);
        }
        $decision['by'] = StockControl::person($decision['by'] ?? null)['name'] ?? null;
        if (!empty($decision['warehouse_uuid'])) {
            $decision['warehouse'] = Warehouse::withOnly([])->where('uuid', $decision['warehouse_uuid'])->value('name');
        }

        return $decision;
    }

    /* ── Deciding ───────────────────────────────────────────────────────── */

    /** Everything the decision is made from: what is short, where else it is, what comes in, what could replace it. */
    public static function options(SalesOrder $order, SalesOrderItem $item): array
    {
        $order->loadMissing(['items.product', 'customer', 'warehouse']);
        $entry   = OrderAllocation::forCompany($order->company_uuid)->firstWhere('uuid', $order->uuid);
        $line    = collect($entry['lines'] ?? [])->firstWhere('item_uuid', $item->uuid);
        $short   = (int) ($line['short'] ?? 0);
        $sorted  = $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $cover   = collect($line['cover'] ?? []);
        $arrives = $cover->pluck('expected')->filter()->max();
        $arrives = $arrives ? Carbon::parse($arrives) : null;
        $ships   = $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at) : null;
        $price   = $item->unit_price === null ? null : (float) $item->unit_price;
        $net     = Selling::net(['quantity' => $short, 'unit_price' => $price, 'discount' => $item->discount]);

        return [
            'line'        => Selling::line($item) + ['at' => $sorted->search(fn ($other) => $other->uuid === $item->uuid) + 1, 'of' => $sorted->count(), 'short' => $short, 'held' => (int) ($line['firm'] ?? 0), 'photo' => $item->product?->photo_url],
            'order'       => ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'customer' => $order->customer?->name, 'contact' => self::contact($order), 'warehouse' => $order->warehouse?->name, 'ship_by' => $ships?->format('Y-m-d'), 'allow_partial' => (bool) $order->allow_partial, 'currency' => $order->currency, 'held' => (int) ($entry['firm'] ?? 0), 'units' => (int) ($entry['outstanding'] ?? 0)],
            'decision'    => self::shown($item->decision), 'free' => self::free($item->product_uuid, $item->variant_uuid), 'cover' => $cover->map(fn ($po) => ['order' => $po['order'], 'id' => $po['id'], 'units' => $po['quantity'], 'expected' => $po['expected'] ? Carbon::parse($po['expected'])->format('Y-m-d') : null])->all(),
            'moves_to'    => $arrives ? $arrives->copy()->addDay()->format('Y-m-d') : null, 'misses' => $arrives && $ships && $arrives->copy()->addDay()->startOfDay()->gt($ships->copy()->startOfDay()),
            'substitutes' => self::substitutes($item, $order->warehouse_uuid, $short), 'cancel' => ['net' => $net, 'tax_name' => $item->tax_name, 'tax' => (int) round($net * (float) $item->tax_rate / 100)], 'reply_hours' => (int) PalletSettings::get('sales.reply_hours', 48),
        ];
    }

    public static function contact(SalesOrder $order): ?array
    {
        $contact = $order->contact ?: ($order->customer ? ['name' => $order->customer->name, 'email' => $order->customer->email, 'phone' => $order->customer->phone] : null);

        return $contact ? ['name' => data_get($contact, 'name') ?: $order->customer?->name, 'email' => data_get($contact, 'email') ?: $order->customer?->email, 'phone' => data_get($contact, 'phone') ?: $order->customer?->phone] : null;
    }

    /** Where a product is, per warehouse, with who holds it and what comes in. */
    public static function free(?string $product, ?string $variant): array
    {
        $rows  = Inventory::withOnly([])->where('company_uuid', session('company'))->where('product_uuid', $product)->where('variant_uuid', $variant)->whereIn('status', StockControl::USABLE)->selectRaw('warehouse_uuid, sum(quantity) as on_hand, sum(reserved_quantity) as held, sum(available_quantity) as free')->groupBy('warehouse_uuid')->toBase()->get();
        $names = Warehouse::withOnly([])->whereIn('uuid', $rows->pluck('warehouse_uuid'))->pluck('name', 'uuid');

        return $rows->map(fn ($row) => ['uuid' => $row->warehouse_uuid, 'name' => $names[$row->warehouse_uuid] ?? null, 'on_hand' => (int) $row->on_hand, 'held' => (int) $row->held, 'free' => max(0, (int) $row->free)])->filter(fn ($row) => $row['name'])->sortByDesc('free')->values()->all();
    }

    /** What could go out instead: the other variants first, then what is in the same category and free. */
    public static function substitutes(SalesOrderItem $item, ?string $warehouse, int $units, ?string $query = null): array
    {
        $product = $item->product;
        if (!$product || !$warehouse) {
            return [];
        }
        $free  = Inventory::withOnly([])->where('company_uuid', session('company'))->where('warehouse_uuid', $warehouse)->whereIn('status', StockControl::USABLE)->tap(fn ($where) => Locations::allowing($where, 'picking'))->selectRaw('product_uuid, variant_uuid, sum(available_quantity) as free')->groupBy('product_uuid', 'variant_uuid')->havingRaw('sum(available_quantity) > 0')->toBase()->get()->keyBy(fn ($row) => "{$row->product_uuid}|{$row->variant_uuid}");
        $like  = $query ? StockControl::like($query) : null;
        $found = Product::withOnly([])->where('company_uuid', session('company'))->where(fn ($where) => $where->whereNull('status')->orWhere('status', '!=', 'archived'))->whereIn('uuid', $free->pluck('product_uuid')->unique())
            ->when($like, fn ($where) => $where->where(fn ($any) => $any->where('name', 'like', $like)->orWhere('sku', 'like', $like)), fn ($where) => $where->where(fn ($any) => $any->where('uuid', $product->uuid)->when($product->category_uuid, fn ($same) => $same->orWhere('category_uuid', $product->category_uuid))))->get()->keyBy('uuid');
        $names = ProductVariant::withOnly([])->whereIn('uuid', $free->pluck('variant_uuid')->filter())->get()->keyBy('uuid');
        $asked = $item->unit_price === null ? null : (float) $item->unit_price;
        $list  = $item->salesOrder?->price_list;

        return $free->filter(fn ($row) => isset($found[$row->product_uuid]) && !($row->product_uuid === $item->product_uuid && $row->variant_uuid === $item->variant_uuid))->map(function ($row) use ($found, $names, $asked, $units, $list, $product) {
            $one     = $found[$row->product_uuid];
            $variant = $names[$row->variant_uuid] ?? null;
            $price   = Selling::price($one, $variant, $list);
            similar_text(mb_strtolower($product->name), mb_strtolower($one->name), $alike);

            return ['product_uuid' => $one->uuid, 'variant_uuid' => $variant?->uuid, 'name' => trim($one->name . ($variant ? " · {$variant->name}" : '')), 'sku' => $variant?->sku ?: $one->sku, 'free' => (int) $row->free, 'price' => $price, 'is_enough' => (int) $row->free >= $units, 'difference' => $price !== null && $asked !== null ? (int) round(($price - $asked) * min($units, (int) $row->free)) : null, 'alike' => $alike + ($one->uuid === $product->uuid ? 100 : 0)];
        })->sortByDesc(fn ($row) => ($row['is_enough'] ? 1000 : 0) + $row['alike'])->take(6)->map(fn ($row) => array_diff_key($row, ['alike' => 1]))->values()->all();
    }

    /**
     * Decide about a short line.
     *
     * @param array{kind: ?string, ship_by?: ?string, warehouse_uuid?: ?string, product_uuid?: string, variant_uuid?: ?string, ask?: bool, reason?: ?string, by_default?: bool} $data
     */
    public static function decide(SalesOrder $order, SalesOrderItem $item, array $data): array
    {
        return DB::transaction(function () use ($order, $item, $data) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $item  = SalesOrderItem::where('uuid', $item->uuid)->where('sales_order_uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            $kind  = $data['kind'] ?? null;
            if (!in_array($order->status, OrderAllocation::OPEN, true)) {
                throw new \RuntimeException("{$order->order_number} is not open, so there is nothing to decide.");
            }
            if ($kind !== null && !in_array($kind, self::KINDS, true)) {
                throw new \RuntimeException('Choose what to do with the short units.');
            }
            if (data_get($item->decision, 'substitute.status') === 'asked') {
                throw new \RuntimeException('The customer was asked about a substitute. Approve or withdraw it first.');
            }
            $line  = collect(OrderAllocation::forCompany($order->company_uuid)->firstWhere('uuid', $order->uuid)['lines'] ?? [])->firstWhere('item_uuid', $item->uuid);
            $short = (int) ($line['short'] ?? 0);
            if ($kind && $short < 1) {
                throw new \RuntimeException('Nothing on this line is short any more.');
            }
            $cover = $line['cover'][0] ?? null;
            $base  = array_filter(['kind' => $kind, 'units' => $short, 'at' => now()->toIso8601String(), 'by' => session('user'), 'po' => $cover ? ['number' => $cover['order'], 'id' => $cover['id'], 'expected' => $cover['expected'] ? Carbon::parse($cover['expected'])->format('Y-m-d') : null] : null, 'by_default' => !empty($data['by_default']) ?: null]);
            $name  = Selling::line($item)['name'];

            if ($kind === null) {
                $item->update(['decision' => null]);

                return ['kind' => null, 'item' => $item->uuid];
            }
            if ($kind === 'cancel') {
                $done = SalesCancelling::cancel($order, ['units' => [$item->uuid => $short], 'reason' => ($data['reason'] ?? null) ?: 'Short of stock', 'by_rule' => !empty($data['by_default'])]);

                return ['kind' => 'cancel', 'item' => $item->uuid, 'units' => $done['units']];
            }
            if ($kind === 'substitute') {
                return self::offer($order, $item, $short, $data);
            }
            if ($kind === 'complete') {
                $to                  = !empty($data['ship_by']) ? Carbon::parse($data['ship_by']) : ($cover && $cover['expected'] ? Carbon::parse($cover['expected'])->addDay() : null);
                $base['ship_by_was'] = $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at)->format('Y-m-d') : null;
                $order->fill(['allow_partial' => false] + ($to ? ['expected_delivery_at' => $to] : []))->save();
            } elseif ($kind === 'partial') {
                $order->allow_partial || $order->update(['allow_partial' => true]);
            } else {
                $base['warehouse_uuid'] = Warehouses::find($data['warehouse_uuid'] ?? null)->uuid;
            }
            $item->update(['decision' => $base]);
            Selling::log($order, 'Decided', 'status', ['line' => $name, 'kind' => $kind, 'units' => $short, 'po' => $cover['order'] ?? null, 'ship_by' => $kind === 'complete' && $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at)->format('Y-m-d') : null, 'by_default' => !empty($data['by_default'])]);
            $held = 0;
            if (in_array($kind, ['transfer', 'second'], true)) {
                $held = OrderAllocation::allocate($order, ['lines' => [$item->uuid], 'short' => 'ask'])['held'];
            }

            return ['kind' => $kind, 'item' => $item->uuid, 'units' => $short, 'held' => $held];
        });
    }

    /* ── A substitute ───────────────────────────────────────────────────── */

    /** Puts another product in for the short units, at the price on the order, and asks the customer first when wanted. */
    private static function offer(SalesOrder $order, SalesOrderItem $item, int $units, array $data): array
    {
        $product = Product::where('company_uuid', session('company'))->where('uuid', $data['product_uuid'] ?? null)->first() ?? throw new \RuntimeException('Pick the product to send instead.');
        $variant = !empty($data['variant_uuid']) ? ProductVariant::where('product_uuid', $product->uuid)->where('uuid', $data['variant_uuid'])->firstOrFail() : null;
        if ($product->uuid === $item->product_uuid && $variant?->uuid === $item->variant_uuid) {
            throw new \RuntimeException('That is the product that is short.');
        }
        $isAsked = (bool) ($data['ask'] ?? false);
        $contact = self::contact($order);
        if ($isAsked && !filter_var($contact['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('The customer has no email address to ask. Add one to the order, or send the substitute without asking.');
        }
        $original = ['item_uuid' => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'name' => Selling::line($item)['name'], 'sku' => Selling::line($item)['sku'], 'units' => $units, 'unit_price' => $item->unit_price === null ? null : (float) $item->unit_price];
        $hours    = max(1, (int) PalletSettings::get('sales.reply_hours', 48));
        $new      = SalesOrderItem::create([
            'company_uuid' => $order->company_uuid, 'created_by_uuid' => session('user'), 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'variant_uuid' => $variant?->uuid, 'warehouse_uuid' => $item->warehouse_uuid ?? $order->warehouse_uuid, 'quantity' => $units, 'quantity_fulfilled' => 0, 'status' => 'pending',
            'currency'     => $item->currency, 'unit_price' => $item->unit_price, 'discount' => $item->discount, 'tax_name' => $item->tax_name, 'tax_rate' => $item->tax_rate, 'sku' => $variant?->sku ?: $product->sku, 'unit_of_measure' => $product->uom, 'position' => $item->position,
            'total_price'  => Selling::net(['quantity' => $units, 'unit_price' => $item->unit_price, 'discount' => $item->discount]),
            'decision'     => ['kind' => 'substitute', 'units' => $units, 'at' => now()->toIso8601String(), 'by' => session('user'), 'substitute' => array_filter(['status' => $isAsked ? 'asked' : 'approved', 'original' => $original, 'asked_at' => $isAsked ? now()->toIso8601String() : null, 'asked_to' => $isAsked ? $contact : null, 'reply_by' => $isAsked ? now()->addHours($hours)->toIso8601String() : null, 'token' => $isAsked ? Str::random(48) : null])],
        ]);
        $item->quantity -= $units;
        $item->total_price = Selling::net(Selling::line($item));
        $item->save();
        (int) $item->quantity < 1 && $item->delete();
        Selling::retotal($order);
        Selling::log($order, $isAsked ? 'Substitute offered' : 'Substituted', $isAsked ? 'emails' : 'status', ['line' => $original['name'], 'with' => Selling::line($new->load(['product', 'variant']))['name'], 'units' => $units, 'to' => $isAsked ? $contact['email'] : null]);
        $held = 0;
        if ($isAsked) {
            SalesMail::substitute($order, $new);
        } else {
            $held = OrderAllocation::allocate($order, ['lines' => [$new->uuid], 'short' => 'ask'])['held'];
        }

        return ['kind' => 'substitute', 'item' => $new->uuid, 'units' => $units, 'held' => $held, 'asked' => $isAsked];
    }

    /** The customer agreed: by the link, or on the phone to one of us. The units are held at once. */
    public static function agree(SalesOrder $order, SalesOrderItem $item, string $how = 'phone'): array
    {
        return DB::transaction(function () use ($order, $item, $how) {
            $item                   = self::asked($item);
            $decision               = $item->decision;
            $decision['substitute'] = array_diff_key(array_merge($decision['substitute'], ['status' => 'approved', 'how' => $how, 'answered_at' => now()->toIso8601String()]), ['token' => 1]);
            $item->update(['decision' => $decision]);
            Selling::log($order, 'Substitute approved', 'status', ['line' => data_get($decision, 'substitute.original.name'), 'with' => Selling::line($item)['name'], 'how' => $how]);

            return OrderAllocation::allocate($order, ['lines' => [$item->uuid], 'short' => 'ask']);
        });
    }

    /** The substitute is off: the line is for what was ordered again, waiting for stock when nobody answered. */
    public static function takeBack(SalesOrder $order, SalesOrderItem $item, string $why = 'withdrawn'): SalesOrderItem
    {
        return DB::transaction(function () use ($order, $item, $why) {
            $item     = self::asked($item);
            $original = data_get($item->decision, 'substitute.original');
            $units    = OrderAllocation::outstanding($item);
            $line     = SalesOrderItem::withTrashed()->where('uuid', $original['item_uuid'])->where('sales_order_uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            $line->trashed() && $line->restore();
            $line->quantity += $units;
            $line->decision    = $why === 'withdrawn' ? null : ['kind' => 'partial', 'units' => $units, 'at' => now()->toIso8601String(), 'by' => null, 'after' => $why];
            $line->total_price = Selling::net(Selling::line($line));
            $line->save();
            $item->delete();
            Selling::retotal($order);
            Selling::log($order, ['withdrawn' => 'Substitute withdrawn', 'declined' => 'Substitute declined', 'expired' => 'Substitute not answered'][$why], 'status', ['line' => $original['name'], 'units' => $units]);

            return $line;
        });
    }

    private static function asked(SalesOrderItem $item): SalesOrderItem
    {
        $item = SalesOrderItem::where('uuid', $item->uuid)->lockForUpdate()->firstOrFail();
        if (data_get($item->decision, 'substitute.status') !== 'asked') {
            throw new \RuntimeException('This substitute was already answered.');
        }

        return $item;
    }

    /** Offers nobody answered in time go back to waiting for stock. */
    public static function expire(): void
    {
        $late = SalesOrderItem::where('company_uuid', session('company'))->where('decision->substitute->status', 'asked')->get()->filter(fn ($item) => ($by = data_get($item->decision, 'substitute.reply_by')) && Carbon::parse($by)->isPast());
        foreach ($late as $item) {
            try {
                $order = SalesOrder::where('uuid', $item->sales_order_uuid)->first();
                $order && self::takeBack($order, $item, 'expired');
            } catch (\RuntimeException $failed) {
                report($failed);
            }
        }
    }

    /* ── From another warehouse ─────────────────────────────────────────── */

    /** An order's holds at other warehouses that still need a transfer to where it ships from. */
    public static function toTransfer(SalesOrder $order): Collection
    {
        return OrderAllocation::holdsOf($order)->filter(fn ($hold) => $hold->warehouse_uuid !== $order->warehouse_uuid && data_get($hold->meta, 'ships_from') !== 'there' && !data_get($hold->meta, 'transfer_uuid') && !OrderAllocation::isSoft($hold))->values();
    }

    /**
     * Writes a transfer for what an order holds elsewhere and submits it. Until somebody
     * approves it the order keeps the units; then the transfer does, and when it is received
     * they are held for the order again.
     *
     * @return array<int, array{uuid: string, public_id: string, number: string, status: string, units: int, from: string}>
     */
    public static function transfer(SalesOrder $order): array
    {
        return DB::transaction(function () use ($order) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $holds = self::toTransfer($order);
            if ($holds->isEmpty()) {
                throw new \RuntimeException('Nothing this order holds needs a transfer.');
            }
            $to    = Warehouse::where('uuid', $order->warehouse_uuid)->firstOrFail();
            $share = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order));
            $made  = [];
            foreach ($holds->groupBy('warehouse_uuid') as $from => $group) {
                $house    = Warehouse::where('uuid', $from)->firstOrFail();
                $transfer = Transfers::save(null, [
                    'from'  => $house, 'to' => $to, 'type' => 'standard', 'needed_by_at' => $order->expected_delivery_at, 'reference' => $order->order_number, 'notes' => "For {$order->order_number}",
                    'lines' => $group->groupBy(fn ($hold) => "{$hold->product_uuid}|{$hold->variant_uuid}|" . StockControl::lot($hold->inventory))->map(fn ($same) => ['product_uuid' => $same->first()->product_uuid, 'variant_uuid' => $same->first()->variant_uuid, 'lot_number' => StockControl::lot($same->first()->inventory), 'quantity' => (int) $same->sum('quantity')])->values()->all(),
                ]);
                foreach ($group as $hold) {
                    // a hold that gives way to the transfer the moment it is approved
                    $hold->update(['type' => 'soft', 'meta' => array_merge((array) $hold->meta, ['transfer_uuid' => $transfer->uuid]), 'note' => "Until {$transfer->transfer_number} is approved"]);
                }
                foreach ($order->items as $item) {
                    $units = (int) collect($share[$item->uuid]['holds'])->whereIn('uuid', $group->pluck('uuid'))->sum('quantity');
                    if ($units > 0) {
                        $item->update(['decision' => ['kind' => 'transfer', 'at' => now()->toIso8601String(), 'by' => session('user'), 'warehouse_uuid' => $from, 'units' => $units, 'transfer' => ['uuid' => $transfer->uuid, 'id' => $transfer->public_id, 'number' => $transfer->transfer_number, 'units' => $units]] + array_intersect_key((array) $item->decision, ['substitute' => 1])]);
                    }
                }
                $transfer = Transfers::submit($transfer);
                Selling::log($order, 'Transfer planned', 'stock', ['number' => $transfer->transfer_number, 'id' => $transfer->public_id, 'units' => (int) $group->sum('quantity'), 'from' => $house->name, 'to' => $to->name]);
                $made[] = ['uuid' => $transfer->uuid, 'public_id' => $transfer->public_id, 'number' => $transfer->transfer_number, 'status' => $transfer->status, 'units' => (int) $group->sum('quantity'), 'from' => $house->name];
            }

            return $made;
        });
    }

    /* ── Stock arriving ─────────────────────────────────────────────────── */

    /** A receipt was posted: lines waiting for its products get them, oldest order first. */
    public static function received(Receipt $receipt): void
    {
        if ($receipt->status === 'posted') {
            OrderAllocation::serveWaiting($receipt->company_uuid, $receipt->lines()->pluck('product_uuid')->filter()->unique()->values()->all(), $receipt->number);
        }
    }

    /** A transfer an order waited for was approved, arrived, or will not. */
    public static function arrived(StockTransfer $transfer): void
    {
        if ($transfer->status === 'approved') {
            // the transfer holds the units now, so what is left of the hold that kept them for it goes
            InventoryReservation::where('company_uuid', $transfer->company_uuid)->where('status', 'active')->where('meta->transfer_uuid', $transfer->uuid)->get()->each(fn ($hold) => Holds::release($hold, null, "Moved to {$transfer->transfer_number}"));

            return;
        }
        $items = SalesOrderItem::withOnly([])->where('company_uuid', $transfer->company_uuid)->where('decision->transfer->uuid', $transfer->uuid)->get();
        if ($items->isEmpty() || !in_array($transfer->status, ['completed', 'discrepancy', 'cancelled'], true)) {
            return;
        }
        foreach ($items as $item) {
            $decision                       = $item->decision;
            $decision['transfer']['status'] = $transfer->status === 'cancelled' ? 'cancelled' : 'arrived';
            $item->update(['decision' => $transfer->status === 'cancelled' ? null : $decision]);
        }
        $transfer->status !== 'cancelled' && OrderAllocation::serveWaiting($transfer->company_uuid, $items->pluck('product_uuid')->unique()->values()->all(), $transfer->transfer_number);
    }
}
