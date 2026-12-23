<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\CustomerTerm;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\SalesApproval;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writing a sales order: its number, what it comes to, saving and placing it, editing one
 * that already holds stock, and putting it on hold. Holding stock for it is in
 * OrderAllocation, short lines in Backorders, cancelling in SalesCancelling, reading in
 * SalesDocument.
 */
class Selling
{
    public const METHODS    = ['own_fleet', 'carrier', 'pickup'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const SHORT      = ['backorder', 'ask', 'cancel'];

    /* ── Reading one ────────────────────────────────────────────────────── */

    public static function query()
    {
        return SalesOrder::query()->where('pallet_sales_orders.company_uuid', session('company'));
    }

    public static function find(?string $id): SalesOrder
    {
        return self::query()->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('order_number', $id))->firstOrFail();
    }

    /** What is agreed with a customer, when anything is. */
    public static function terms(?string $customer): ?CustomerTerm
    {
        return $customer ? CustomerTerm::where('company_uuid', session('company'))->where('customer_uuid', $customer)->first() : null;
    }

    /** The pick list lines that are for an order; a list may serve several. */
    public static function stops(SalesOrder $order)
    {
        return PickListItem::query()->where(fn ($mine) => $mine->where('sales_order_uuid', $order->uuid)->orWhere(fn ($old) => $old->whereNull('sales_order_uuid')->whereHas('pickList', fn ($list) => $list->where('sales_order_uuid', $order->uuid))))
            ->whereHas('pickList', fn ($list) => $list->whereNotIn('status', ['cancelled', 'canceled', 'shipped']));
    }

    /** Units of each line that are picked and not yet shipped. @return Collection<string, int> */
    public static function picked(SalesOrder $order): Collection
    {
        $lines = self::stops($order)->withOnly([])->where('quantity_picked', '>', 0)->get();
        $items = $order->items;

        return $items->mapWithKeys(function ($item) use ($lines, $items) {
            // lists made by a wave do not say which line they are for
            $first = $items->first(fn ($other) => $other->product_uuid === $item->product_uuid && $other->variant_uuid === $item->variant_uuid)?->uuid === $item->uuid;
            $units = (int) $lines->filter(fn ($line) => $line->sales_order_item_uuid ? $line->sales_order_item_uuid === $item->uuid : $first && $line->product_uuid === $item->product_uuid && $line->variant_uuid === $item->variant_uuid)->sum('quantity_picked');

            return [$item->uuid => max(0, min(OrderAllocation::outstanding($item), $units - (int) $item->quantity_fulfilled))];
        });
    }

    /* ── Figures ────────────────────────────────────────────────────────── */

    /**
     * What lines and shipping come to, in minor units. A discount is a percentage of the line;
     * tax is added per rate on what is left. Shipping is taxed at the rate most of the order carries.
     *
     * @param iterable<array<string, mixed>> $lines quantity, unit_price, discount, tax_rate, tax_name
     */
    public static function totals(iterable $lines, float|int|null $shipping = 0): array
    {
        $gross = $net = $units = 0;
        $taxes = [];
        foreach ($lines as $line) {
            $whole = (int) round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_price', 0));
            $kept  = self::net($line);
            $gross += $whole;
            $net += $kept;
            $units += (int) data_get($line, 'quantity', 0);
            $rate = (float) data_get($line, 'tax_rate', 0);
            if ($rate > 0) {
                $name         = data_get($line, 'tax_name') ?: "Tax {$rate}%";
                $taxes[$name] = ['name' => $name, 'rate' => $rate, 'base' => ($taxes[$name]['base'] ?? 0) + $kept];
            }
        }
        $shipping = (int) round((float) $shipping);
        if ($shipping > 0 && $taxes) {
            $most = collect($taxes)->sortByDesc('base')->keys()->first();
            $taxes[$most]['base'] += $shipping;
        }
        $taxes = array_map(fn ($tax) => $tax + ['amount' => (int) round($tax['base'] * $tax['rate'] / 100)], array_values($taxes));
        $tax   = array_sum(array_column($taxes, 'amount'));

        return ['units' => $units, 'subtotal' => $gross, 'discounts' => $gross - $net, 'net' => $net, 'shipping' => $shipping, 'taxes' => $taxes, 'tax' => $tax, 'total' => $net + $shipping + $tax];
    }

    /** One line after its discount, in minor units. */
    public static function net(mixed $line): int
    {
        return (int) round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_price', 0) * (1 - min(100, max(0, (float) data_get($line, 'discount', 0))) / 100));
    }

    /** A saved line as the figures read it: what was taken off it is not charged. */
    public static function line(SalesOrderItem $item): array
    {
        return [
            'uuid'     => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'name' => trim(($item->product?->name ?? $item->sku ?? 'A line') . ($item->variant ? " · {$item->variant->name}" : '')), 'sku' => $item->variant?->sku ?: ($item->product?->sku ?? $item->sku),
            'quantity' => (int) $item->quantity - OrderAllocation::closed($item), 'unit_price' => $item->unit_price === null ? null : (float) $item->unit_price, 'discount' => (float) $item->discount, 'tax_name' => $item->tax_name, 'tax_rate' => (float) $item->tax_rate,
        ];
    }

    public static function totalsOf(SalesOrder $order): array
    {
        return self::totals($order->items->map(fn ($item) => self::line($item)), $order->shipping);
    }

    /** Adds an order up again after something other than the order form changed it. */
    public static function retotal(SalesOrder $order): void
    {
        $order->unsetRelations();
        $order->total = self::totalsOf($order)['total'];
        $order->save();
    }

    /** Price lists by name: each takes a percentage off what a product sells for. */
    public static function priceLists(): array
    {
        return collect((array) PalletSettings::get('sales.price_lists', []))->filter(fn ($list) => trim((string) data_get($list, 'name')) !== '')->values()->all();
    }

    /** What a product sells for on a price list, in minor units, or null when nobody said. */
    public static function price(Product $product, ?ProductVariant $variant = null, ?string $list = null): ?float
    {
        $price = collect([$variant?->sale_price, $variant?->unit_price, $product->sale_price, $product->unit_price])->first(fn ($amount) => (float) $amount > 0);
        $off   = (float) data_get(collect(self::priceLists())->firstWhere('name', $list), 'discount', 0);

        return $price === null ? null : round((float) $price * (1 - min(100, max(0, $off)) / 100));
    }

    /* ── Credit ─────────────────────────────────────────────────────────── */

    /** How a total stands against what the customer may owe: every open order counts. */
    public static function credit(?string $customer, int $total, ?string $currency, ?string $except = null): ?array
    {
        $terms = self::terms($customer);
        if (!$terms || !(float) $terms->credit_limit) {
            return null;
        }
        $open = (int) SalesOrder::withOnly([])->where('company_uuid', session('company'))->where('customer_uuid', $customer)->whereIn('status', OrderAllocation::OPEN)->when($except, fn ($query) => $query->where('uuid', '!=', $except))->sum('total');

        return ['limit' => (int) $terms->credit_limit, 'open' => $open, 'after' => $open + $total, 'over' => max(0, $open + $total - (int) $terms->credit_limit), 'currency' => $terms->currency ?: $currency];
    }

    /** What stops an order from being placed, in words, one sentence each. */
    public static function problems(SalesOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'customer', 'warehouse']);
        $name   = fn ($item) => self::line($item)['name'];
        $items  = $order->items->filter(fn ($item) => self::line($item)['quantity'] > 0 || (int) $item->quantity < 1);
        $credit = $order->credit_state === 'approved' ? null : self::credit($order->customer_uuid, self::totalsOf($order)['total'], $order->currency, $order->uuid);

        return array_values(array_filter([
            $order->customer_uuid ? null : 'Pick a customer first.',
            $order->ship_to || $order->delivery_method === 'pickup' ? null : 'Say where it ships to.',
            $order->warehouse_uuid ? null : 'Say which warehouse it ships from.',
            $items->isEmpty() ? 'Add at least one line.' : null,
            ...$items->filter(fn ($item) => (int) $item->quantity < 1)->map(fn ($item) => "{$name($item)} needs a quantity.")->all(),
            ...$items->filter(fn ($item) => $item->unit_price === null)->map(fn ($item) => "{$name($item)} has no price.")->all(),
            $credit && $credit['over'] > 0 ? 'This order takes ' . $order->customer?->name . ' ' . PurchaseDocument::money($credit['over'], $credit['currency']) . ' over its ' . PurchaseDocument::money($credit['limit'], $credit['currency']) . ' credit limit, which needs approval.' : null,
        ]));
    }

    /* ── Numbers ────────────────────────────────────────────────────────── */

    /** The next number by the pattern in the settings; asked for inside the transaction that uses it. */
    public static function nextNumber(?Carbon $at = null): string
    {
        $pattern = (string) (PalletSettings::get('numbers.sales_order') ?: 'SO-{yy}{mm}-{seq:4}');
        $at      = $at ?? now();
        $text    = strtr($pattern, ['{yyyy}' => $at->format('Y'), '{yy}' => $at->format('y'), '{mm}' => $at->format('m'), '{dd}' => $at->format('d')]);
        if (!preg_match('/\{seq(?::(\d+))?\}/', $text, $found)) {
            return $text . '-' . strtoupper(Str::random(6));
        }
        [$before, $after] = explode($found[0], $text, 2);
        $last             = DB::table('pallet_sales_orders')->where('company_uuid', session('company'))->where('order_number', 'like', addcslashes($before, '%_\\') . '%')->lockForUpdate()->pluck('order_number')
            ->map(fn ($number) => preg_match('/^' . preg_quote($before, '/') . '(\d+)' . preg_quote($after, '/') . '$/', $number, $part) ? (int) $part[1] : 0)->max() ?? 0;

        return $before . str_pad((string) ($last + 1), (int) ($found[1] ?? 1), '0', STR_PAD_LEFT) . $after;
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    /**
     * Write an order, new or again. The whole order is sent each time: a line that is not in
     * `lines` is gone. A new one is a draft until place(). Editing one that holds stock lets go
     * of what it no longer needs.
     *
     * An extension that takes orders somewhere else makes them here too, with its own
     * `channel` and `channel_reference`.
     *
     * @param array<string, mixed> $data
     */
    public static function save(?SalesOrder $order, array $data): SalesOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $isNew = !$order;
            if ($order) {
                $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
                if ($why = self::editRefusal($order)) {
                    throw new \RuntimeException($why);
                }
                $read = data_get($data, 'read_at');
                if ($read && $order->updated_at && $order->updated_at->gt(Carbon::parse($read)->addSecond())) {
                    throw new StaleOrder("{$order->order_number} changed while you were editing it.");
                }
            }
            $before = $isNew ? null : self::snapshot($order);
            $order ??= new SalesOrder(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'status' => 'draft', 'allow_partial' => true, 'allocation_rule' => 'fefo', 'priority' => 'normal', 'short_rule' => PalletSettings::get('sales.short_rule', 'ask')]);
            if ($isNew) {
                $order->order_number = self::nextNumber();
                $order->currency     = PalletSettings::currency();
                $order->channel      = Str::slug((string) data_get($data, 'channel')) ?: 'manual';
                $order->meta         = (array) data_get($data, 'meta', []);
            }
            self::refuseLocked($order, $data);
            $order->fill(self::header($data));
            $order->save();
            if (Arr::exists($data, 'lines')) {
                self::write($order, (array) $data['lines']);
            }
            self::retotal($order);
            $after = self::snapshot($order);
            if ($isNew) {
                self::log($order, 'Created', 'status', ['lines' => count($after['lines']), 'channel' => $order->channel, 'reference' => $order->channel_reference]);
            } elseif ($changes = self::changes($before, $after)) {
                if ($after['total'] > $before['total'] && $order->credit_state === 'approved') {
                    $order->update(['credit_state' => null]);
                }
                $credit = $order->status !== 'draft' && $after['total'] > $before['total'] ? self::credit($order->customer_uuid, $after['total'], $order->currency, $order->uuid) : null;
                if ($credit && $credit['over'] > 0) {
                    throw new \RuntimeException('That takes ' . $order->customer?->name . ' ' . PurchaseDocument::money($credit['over'], $credit['currency']) . ' over its credit limit.');
                }
                self::log($order, 'Changed', 'changes', ['changes' => $changes, 'total' => [$before['total'], $after['total']]]);
            }

            return $order->fresh();
        });
    }

    public static function editRefusal(SalesOrder $order): ?string
    {
        return in_array($order->status, SalesOrder::ENDED, true) ? "{$order->order_number} is finished, so it cannot be changed." : null;
    }

    /** Fields that cannot change now, with why: Pallet's own and those an extension keeps. @return array<int, array{field: string, why: string}> */
    public static function locked(SalesOrder $order): array
    {
        $own = [];
        if ($order->exists && $order->status !== 'draft') {
            if (OrderAllocation::holdsOf($order)->isNotEmpty()) {
                $own[] = ['field' => 'warehouse_uuid', 'why' => 'Ship from is locked while stock is held. Release the holds to ship from somewhere else.'];
            }
            if ($order->items->sum('quantity_fulfilled') > 0) {
                $own[] = ['field' => 'customer_uuid', 'why' => 'Part of it has shipped, so the customer stays.'];
            }
        }

        return Extensions::collect(Extensions::SALES_LOCKS, $order)->concat($own)->unique('field')->values()->all();
    }

    private static function refuseLocked(SalesOrder $order, array $data): void
    {
        if (!$order->exists) {
            return;
        }
        foreach (self::locked($order) as $lock) {
            $field = $lock['field'];
            if (Arr::exists($data, $field) && in_array($field, ['warehouse_uuid', 'customer_uuid'], true) && ($data[$field] ?: null) !== $order->{$field}) {
                throw new \RuntimeException($lock['why']);
            }
            if ($field === 'ship_to' && Arr::exists($data, 'ship_to') && self::address($data['ship_to']) != $order->ship_to) {
                throw new \RuntimeException($lock['why']);
            }
        }
    }

    /** An address as it is kept. Null when it says nothing. */
    public static function address(mixed $address): ?array
    {
        return array_filter(array_map(fn ($part) => is_string($part) ? trim($part) : $part, Arr::only((array) $address, ['uuid', 'name', 'line', 'line2', 'city', 'postcode', 'country', 'lat', 'lng']))) ?: null;
    }

    /** The header as it is stored, with what it names checked. Only fields that were sent are touched. */
    private static function header(array $data): array
    {
        $set = [];
        if (Arr::exists($data, 'customer_uuid')) {
            $customer             = $data['customer_uuid'] ? Contact::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $data['customer_uuid'])->orWhere('public_id', $data['customer_uuid']))->first() : null;
            $set['customer_uuid'] = $customer?->uuid ?? ($data['customer_uuid'] ? throw new \RuntimeException('Selected customer could not be found.') : null);
            $set['customer_type'] = $customer ? ($customer->type ?: 'customer') : null;
        }
        if (Arr::exists($data, 'warehouse_uuid')) {
            $set['warehouse_uuid'] = $data['warehouse_uuid'] ? Warehouses::find($data['warehouse_uuid'])->uuid : null;
        }
        foreach (['customer_note', 'internal_note', 'price_list', 'channel_reference', 'customer_po' => 'customer_reference_code'] as $from => $to) {
            $from = is_int($from) ? $to : $from;
            if (Arr::exists($data, $from)) {
                $set[$to] = trim((string) $data[$from]) ?: null;
            }
        }
        foreach (['delivery_method' => self::METHODS, 'priority' => self::PRIORITIES, 'allocation_rule' => ['fefo', 'fifo', 'hand'], 'short_rule' => self::SHORT] as $field => $allowed) {
            if (Arr::exists($data, $field)) {
                $set[$field] = in_array($data[$field], $allowed, true) ? $data[$field] : null;
            }
        }
        if (Arr::exists($data, 'ship_by')) {
            $set['expected_delivery_at'] = $data['ship_by'] ? Carbon::parse($data['ship_by']) : null;
        }
        if (!empty($data['currency'])) {
            $set['currency'] = strtoupper(substr((string) $data['currency'], 0, 3));
        }
        if (Arr::exists($data, 'min_shelf_days')) {
            $set['min_shelf_days'] = is_numeric($data['min_shelf_days']) ? max(0, (int) $data['min_shelf_days']) : null;
        }
        if (Arr::exists($data, 'allow_partial')) {
            $set['allow_partial'] = filter_var($data['allow_partial'], FILTER_VALIDATE_BOOLEAN);
        }
        if (Arr::exists($data, 'shipping')) {
            $set['shipping'] = is_numeric($data['shipping']) ? max(0, round((float) $data['shipping'])) : null;
        }
        if (Arr::exists($data, 'contact')) {
            $set['contact'] = array_filter(Arr::only((array) $data['contact'], ['name', 'email', 'phone', 'role'])) ?: null;
        }
        foreach (['ship_to', 'bill_to'] as $field) {
            if (Arr::exists($data, $field)) {
                $set[$field] = self::address($data[$field]);
            }
        }

        return $set;
    }

    /** Writes the lines in the order they were sent, and lets go of what they no longer need. */
    private static function write(SalesOrder $order, array $lines): void
    {
        $items  = SalesOrderItem::where('sales_order_uuid', $order->uuid)->get()->keyBy('uuid');
        $known  = Product::without(['category', 'supplier', 'variants', 'files', 'photo'])->where('company_uuid', session('company'))->whereIn('uuid', array_filter(array_column($lines, 'product_uuid')))->get()->keyBy('uuid');
        $picked = $items->isEmpty() ? collect() : self::picked($order->load('items'));
        $kept   = [];
        foreach (array_values($lines) as $at => $line) {
            $product = $known[data_get($line, 'product_uuid')] ?? throw new \RuntimeException('A product on this order could not be found.');
            $item    = $items[data_get($line, 'uuid')] ?? new SalesOrderItem(['company_uuid' => $order->company_uuid, 'created_by_uuid' => session('user'), 'sales_order_uuid' => $order->uuid, 'quantity_fulfilled' => 0, 'status' => 'pending']);
            $variant = data_get($line, 'variant_uuid') ? ProductVariant::where('product_uuid', $product->uuid)->where('uuid', $line['variant_uuid'])->first() ?? throw new \RuntimeException("That variant of {$product->name} could not be found.") : null;
            if ($item->exists && ($item->product_uuid !== $product->uuid || $item->variant_uuid !== $variant?->uuid)) {
                throw new \RuntimeException("{$product->name} is another product than the line was for. Take the line off and add a new one.");
            }
            $units = max(0, (int) data_get($line, 'quantity'));
            $gone  = (int) $item->quantity_fulfilled + (int) ($picked[$item->uuid] ?? 0);
            if ($units < $gone) {
                throw new \RuntimeException("{$product->name}: {$gone} are already picked or shipped, so it cannot go below that. Cancel the units instead.");
            }
            $price = data_get($line, 'unit_price');
            $price = $price === null || $price === '' ? null : max(0, (float) $price);
            $item->fill([
                'product_uuid' => $product->uuid, 'variant_uuid' => $variant?->uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'currency' => $order->currency, 'sku' => $variant?->sku ?: $product->sku, 'unit_of_measure' => $product->uom,
                // units cancelled before stay on the record beside what is ordered now
                'quantity'     => $units + OrderAllocation::closed($item), 'unit_price' => $price, 'discount' => min(100, max(0, (float) data_get($line, 'discount', 0))), 'tax_name' => data_get($line, 'tax_name') ?: null, 'tax_rate' => max(0, (float) data_get($line, 'tax_rate', 0)), 'position' => $at,
                'total_price'  => self::net($line),
            ]);
            if (Arr::exists($line, 'plan')) {
                $item->decision = self::planned($line['plan'], $item);
            }
            $item->save();
            $kept[] = $item->uuid;
        }
        foreach ($items->whereNotIn('uuid', $kept) as $gone) {
            $units = (int) $gone->quantity_fulfilled + (int) ($picked[$gone->uuid] ?? 0);
            if ($units > 0) {
                throw new \RuntimeException("{$gone->product?->name}: {$units} are already picked or shipped, so the line stays.");
            }
            self::letGo($order, $gone, OrderAllocation::outstanding($gone), 'Line taken off the order');
            if ($closed = OrderAllocation::closed($gone)) {
                // what was cancelled on it stays on the record
                $gone->update(['quantity' => $closed, 'total_price' => 0, 'decision' => null]);
                continue;
            }
            $gone->delete();
        }
        $order->unsetRelations();
        foreach ($order->items as $item) {
            $over = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order))[$item->uuid]['held'] - OrderAllocation::outstanding($item);
            $over > 0 && self::letGo($order, $item, $over, 'Line edited down');
            if (!data_get($item->decision, 'substitute') && (int) OrderAllocation::outstanding($item) === 0 && $item->decision) {
                $item->update(['decision' => null]);
            }
        }
    }

    /** What was chosen for a line before it was short: where the rest comes from. */
    private static function planned(mixed $plan, SalesOrderItem $item): ?array
    {
        $kind = data_get($plan, 'kind');
        if ($kind === 'substitute') {
            return ['kind' => 'substitute', 'at' => now()->toIso8601String(), 'by' => session('user'), 'substitute' => ['status' => 'approved', 'original' => Arr::only((array) data_get($plan, 'original'), ['product_uuid', 'variant_uuid', 'name', 'sku', 'units', 'unit_price'])]];
        }
        if (!in_array($kind, ['partial', 'transfer', 'second'], true)) {
            // a decision the plan does not speak about stays
            return $plan === null ? $item->decision : null;
        }
        $from = data_get($plan, 'warehouse_uuid');

        return array_filter(['kind' => $kind, 'at' => now()->toIso8601String(), 'by' => session('user'), 'warehouse_uuid' => $from ? Warehouses::find($from)->uuid : null]);
    }

    /**
     * Lets holds of one line go: units at other warehouses first, then the newest; units on a
     * pick list last.
     *
     * @return array<int, array{hold: InventoryReservation, units: int}>
     */
    public static function letGo(SalesOrder $order, SalesOrderItem $item, int $units, string $reason): array
    {
        $gone = [];
        foreach (self::releasable($order, $item) as $hold) {
            $take = min($units, (int) $hold->quantity);
            if ($take < 1) {
                break;
            }
            Holds::release($hold, $take, $reason);
            // nobody should pick what the order no longer takes
            $hold->pick_list_uuid && self::unask($order, $hold, $take);
            $gone[] = ['hold' => $hold, 'units' => $take];
            $units -= $take;
        }

        return $gone;
    }

    private static function unask(SalesOrder $order, InventoryReservation $hold, int $units): void
    {
        $stop = self::stops($order)->whereNull('picked_at')->where('quantity_picked', 0)->where(fn ($any) => $any->where('reservation_uuid', $hold->uuid)->orWhere(fn ($old) => $old->whereNull('reservation_uuid')->where('pick_list_uuid', $hold->pick_list_uuid)->where('inventory_uuid', $hold->inventory_uuid)))->first();
        if ($stop) {
            $stop->quantity_requested = max(0, (int) $stop->quantity_requested - $units);
            (int) $stop->quantity_requested > 0 ? $stop->save() : $stop->delete();
        }
    }

    /** One line's holds in the order they are let go. */
    public static function releasable(SalesOrder $order, SalesOrderItem $item): Collection
    {
        $home = $item->warehouse_uuid ?? $order->warehouse_uuid;

        return collect(OrderAllocation::share($order->items, OrderAllocation::holdsOf($order))[$item->uuid]['holds'] ?? [])
            ->sortByDesc(fn ($hold) => ($hold->pick_list_uuid ? 0 : 2e12) + ($hold->warehouse_uuid !== $home ? 1e12 : 0) + $hold->id)->values();
    }

    /* ── What changed ───────────────────────────────────────────────────── */

    private const FIELDS = ['customer', 'contact', 'ship_to', 'bill_to', 'ship_from', 'ship_by', 'customer_po', 'price_list', 'delivery_method', 'priority', 'allocation_rule', 'min_shelf_days', 'allow_partial', 'short_rule', 'shipping', 'customer_note', 'internal_note'];

    public static function snapshot(SalesOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'customer', 'warehouse']);
        $place = fn ($address) => $address ? implode(', ', array_filter(Arr::only($address, ['line', 'line2', 'city', 'postcode', 'country']))) : null;

        return [
            'customer'        => $order->customer?->name, 'contact' => data_get($order->contact, 'name') ?: data_get($order->contact, 'email'), 'ship_to' => $place($order->ship_to), 'bill_to' => $place($order->bill_to), 'ship_from' => $order->warehouse?->name,
            'ship_by'         => $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at)->format('Y-m-d') : null, 'customer_po' => $order->customer_reference_code, 'price_list' => $order->price_list, 'delivery_method' => $order->delivery_method, 'priority' => $order->priority,
            'allocation_rule' => $order->allocation_rule, 'min_shelf_days' => $order->min_shelf_days, 'allow_partial' => (bool) $order->allow_partial, 'short_rule' => $order->short_rule, 'shipping' => (int) $order->shipping, 'customer_note' => $order->customer_note, 'internal_note' => $order->internal_note,
            'lines'           => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn ($item) => self::line($item))->values()->all(), 'total' => self::totalsOf($order)['total'],
        ];
    }

    /** @return array<int, array{line: ?string, field: string, from: mixed, to: mixed}> */
    public static function changes(array $before, array $after): array
    {
        $rows = [];
        $old  = collect($before['lines'])->keyBy('uuid');
        $new  = collect($after['lines'])->keyBy('uuid');
        $same = fn ($from, $to) => is_numeric($from) && is_numeric($to) ? abs((float) $from - (float) $to) < 0.00005 : (string) ($from ?? '') === (string) ($to ?? '');
        foreach ($new as $uuid => $line) {
            if (!isset($old[$uuid])) {
                $rows[] = ['line' => $line['name'], 'field' => 'added', 'from' => null, 'to' => $line['quantity']];
                continue;
            }
            foreach (['quantity', 'unit_price', 'discount', 'tax_name'] as $field) {
                if (!$same($old[$uuid][$field], $line[$field])) {
                    $rows[] = ['line' => $line['name'], 'field' => $field, 'from' => $old[$uuid][$field], 'to' => $line[$field]];
                }
            }
        }
        foreach ($old->diffKeys($new) as $line) {
            $rows[] = ['line' => $line['name'], 'field' => 'removed', 'from' => $line['quantity'], 'to' => null];
        }
        foreach (self::FIELDS as $field) {
            if (!$same($before[$field], $after[$field])) {
                $rows[] = ['line' => null, 'field' => $field, 'from' => $before[$field], 'to' => $after[$field]];
            }
        }

        return $rows;
    }

    /** What saving an edit would change, without saving it: the lines, the holds it lets go, the total. */
    public static function review(SalesOrder $order, array $data): array
    {
        $holds  = OrderAllocation::holdsOf($order)->keyBy('uuid');
        $result = null;
        DB::beginTransaction();
        try {
            $before = self::snapshot($order->fresh());
            $saved  = self::save($order, $data);
            $after  = self::snapshot($saved);
            $left   = OrderAllocation::holdsOf($saved)->keyBy('uuid');
            $gone   = $holds->map(fn ($hold) => ['number' => $hold->number, 'line' => $hold->sales_order_item_uuid, 'product' => $order->items->first(fn ($item) => $item->product_uuid === $hold->product_uuid && $item->variant_uuid === $hold->variant_uuid)?->product?->name, 'sku' => $hold->product?->sku, 'lot' => $hold->batch?->batch_number, 'warehouse' => $hold->warehouse?->name, 'units' => (int) $hold->quantity - (int) ($left[$hold->uuid]->quantity ?? 0)])->where('units', '>', 0)->values();
            $result = ['changes' => self::changes($before, $after), 'before' => $before['total'], 'after' => $after['total'], 'released' => $gone->all(), 'units' => (int) $gone->sum('units')];
        } catch (StaleOrder $stale) {
            throw $stale;
        } catch (\Illuminate\Database\QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            $result = ['error' => $refused->getMessage(), 'changes' => [], 'released' => [], 'units' => 0];
        } finally {
            DB::rollBack();
        }

        return $result;
    }

    /* ── Its life ───────────────────────────────────────────────────────── */

    /** Make a draft an order. `trusted` is for orders taken elsewhere, which were agreed there. */
    public static function place(SalesOrder $order, bool $trusted = false): SalesOrder
    {
        return DB::transaction(function () use ($order, $trusted) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($order->status !== 'draft') {
                throw new \RuntimeException("{$order->order_number} was already placed.");
            }
            if (!$trusted && ($problems = self::problems($order))) {
                throw new \RuntimeException(implode(' ', $problems));
            }
            $order->fill(['status' => 'pending', 'placed_at' => now()])->save();
            self::log($order, 'Placed', 'status', ['units' => (int) $order->items->sum('quantity')]);

            return $order->fresh();
        });
    }

    /** A draft nobody needs. */
    public static function discard(SalesOrder $order): void
    {
        DB::transaction(function () use ($order) {
            if ($order->status !== 'draft') {
                throw new \RuntimeException("{$order->order_number} was placed, so it is cancelled rather than deleted.");
            }
            foreach (OrderAllocation::holdsOf($order) as $hold) {
                Holds::release($hold, null, 'Draft deleted');
            }
            SalesApproval::where('sales_order_uuid', $order->uuid)->where('status', 'waiting')->update(['status' => 'withdrawn']);
            $order->items()->get()->each->delete();
            $order->delete();
        });
    }

    public static function duplicate(SalesOrder $order): SalesOrder
    {
        $order->loadMissing(['items']);

        return self::save(null, [
            'customer_uuid' => $order->customer_uuid, 'contact' => $order->contact, 'ship_to' => $order->ship_to, 'bill_to' => $order->bill_to, 'warehouse_uuid' => $order->warehouse_uuid, 'currency' => $order->currency, 'price_list' => $order->price_list, 'delivery_method' => $order->delivery_method,
            'priority'      => $order->priority, 'allocation_rule' => $order->allocation_rule, 'min_shelf_days' => $order->min_shelf_days, 'allow_partial' => $order->allow_partial, 'short_rule' => $order->short_rule, 'shipping' => $order->shipping, 'customer_note' => $order->customer_note, 'internal_note' => $order->internal_note,
            'lines'         => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn ($item) => array_diff_key(self::line($item), ['uuid' => 1]))->filter(fn ($line) => $line['quantity'] > 0)->values()->all(),
        ]);
    }

    /** Nothing is allocated, picked or shipped until it is taken off hold. What it holds it keeps. */
    public static function hold(SalesOrder $order, ?string $reason): SalesOrder
    {
        if (in_array($order->status, SalesOrder::ENDED, true)) {
            throw new \RuntimeException("{$order->order_number} is finished, so there is nothing to hold.");
        }
        if ($order->on_hold_at) {
            throw new \RuntimeException("{$order->order_number} is already on hold.");
        }
        if (trim((string) $reason) === '') {
            throw new \RuntimeException('Say why, so whoever finds it on hold can tell.');
        }
        $order->fill(['on_hold_at' => now(), 'hold_reason' => trim($reason), 'held_by_uuid' => session('user')])->save();
        self::log($order, 'Put on hold', 'status', [], $order->hold_reason);

        return $order;
    }

    public static function resume(SalesOrder $order): SalesOrder
    {
        if (!$order->on_hold_at) {
            throw new \RuntimeException("{$order->order_number} is not on hold.");
        }
        $order->fill(['on_hold_at' => null, 'hold_reason' => null, 'held_by_uuid' => null])->save();
        self::log($order, 'Taken off hold', 'status');

        return $order;
    }

    /** `$type` is what the Activity tab groups by: stock, status, changes or emails. */
    public static function log(SalesOrder $order, string $action, string $type, array $meta = [], ?string $reason = null): void
    {
        $order->logAuditEvent(AuditEventType::SALES_ORDER, $action, $type, $reason, $meta);
    }
}
