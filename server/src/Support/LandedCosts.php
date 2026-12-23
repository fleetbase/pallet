<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\LandedAllocation;
use Fleetbase\Pallet\Models\LandedCost;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\ReceiptLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Freight, duty and other bills for bringing an order in, spread over the units that
 * arrived. They raise what stock cost, never how much there is. Units already used cannot
 * be worth more, so their share is kept apart as cost of goods sold.
 */
class LandedCosts
{
    public const TYPES = ['freight', 'duty', 'insurance', 'handling', 'brokerage', 'other'];
    public const BY    = ['value', 'quantity', 'weight', 'volume', 'manual'];

    private const KILOS  = ['g' => 0.001, 'kg' => 1, 'lb' => 0.45359237, 'lbs' => 0.45359237, 'oz' => 0.028349523, 't' => 1000];
    private const METRES = ['mm' => 0.001, 'cm' => 0.01, 'm' => 1, 'in' => 0.0254, 'ft' => 0.3048];

    /**
     * Each order line with the good units it received and what they are worth, before landed costs.
     * Damaged units and units sent back carry none.
     */
    public static function lines(PurchaseOrder $order): Collection
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $all      = ReceiptLine::where('purchase_order_uuid', $order->uuid)->whereHas('receipt', fn ($query) => $query->where('status', 'posted'))->get()->groupBy('purchase_order_item_uuid');
        $received = $all->map(fn ($lines) => $lines->where('state', '!=', 'damaged')->values());

        return $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(function ($item) use ($all, $received, $order) {
            $lines = $received->get($item->uuid, collect());
            // units taken in before receipts were kept have no lines of their own
            $older = max(0, (int) $item->quantity_received - (int) $all->get($item->uuid, collect())->sum('quantity'));
            $units = $older + (int) $lines->sum(fn ($line) => max(0, $line->quantity - $line->returned));
            if ($units <= 0) {
                return null;
            }
            $product = $item->product;
            $cost    = Receiving::unitCost($item, $order);
            $value   = round($older * ($cost ?? 0) + $lines->sum(fn ($line) => max(0, $line->quantity - $line->returned) * ($line->unit_cost ?? $cost ?? 0)), 4);
            $rows    = self::rows($item, $lines->pluck('warehouse_uuid')->when($older || $lines->isEmpty(), fn ($houses) => $houses->push($item->warehouse_uuid ?: $order->warehouse_uuid))->filter()->unique()->values()->all(), $older ? [] : $lines->pluck('lot_number')->filter()->unique()->values()->all(), $older ? [] : $lines->pluck('serial_number')->filter()->values()->all());

            return [
                'item'     => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'name' => $product?->name ?? $item->sku, 'product_id' => $product?->public_id, 'units' => $units, 'value' => $value, 'unit_cost' => round($value / $units, 4),
                'weight'   => self::weight($product), 'volume' => self::volume($product), 'in_stock' => min($units, (int) $rows->sum('quantity')), 'rows' => $rows,
            ];
        })->filter()->values();
    }

    /** Stock rows these units are in now: the same product in the same warehouses, and the same lots or serials where it has them. Newest first, because older stock is used first. */
    private static function rows($item, array $warehouses, array $lots, array $serials): Collection
    {
        return Inventory::withOnly([])->where('company_uuid', session('company'))->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->whereIn('warehouse_uuid', $warehouses)->where('quantity', '>', 0)->where(fn ($query) => $query->whereNull('damaged')->orWhere('damaged', 0))
            ->when($serials, fn ($query) => $query->whereIn('serial_number', $serials))->when($lots && !$serials, fn ($query) => $query->where(fn ($where) => $where->whereIn('lot_number', $lots)->orWhereHas('batch', fn ($batch) => $batch->whereIn('batch_number', $lots))))
            ->orderByRaw('coalesce(received_at, created_at) desc')->orderByDesc('id')->get();
    }

    private static function weight($product): ?float
    {
        $one = (float) $product?->weight;

        return $one > 0 ? $one * (self::KILOS[strtolower((string) $product->weight_unit)] ?? 1) : null;
    }

    private static function volume($product): ?float
    {
        $unit = self::METRES[strtolower((string) $product?->dimensions_unit)] ?? 0.01;
        $size = (float) $product?->length * (float) $product?->width * (float) $product?->height;

        return $size > 0 ? $size * $unit ** 3 : null;
    }

    /** Whole minor units that add up to the amount, the odd ones to the largest shares. */
    private static function share(float $amount, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0) {
            return array_map(fn () => 0, $weights);
        }
        $exact = array_map(fn ($weight) => $amount * $weight / $sum, $weights);
        $whole = array_map(fn ($part) => (int) floor($part), $exact);
        $rest  = (int) round($amount) - array_sum($whole);
        $order = array_keys($exact);
        usort($order, fn ($a, $b) => ($exact[$b] - $whole[$b]) <=> ($exact[$a] - $whole[$a]));
        foreach (array_slice($order, 0, max(0, $rest)) as $key) {
            $whole[$key]++;
        }

        return $whole;
    }

    /**
     * What the costs would do. A cost: type, billed_by, invoice, amount, tax_name, tax_rate, allocate_by, and
     * for "manual" `shares` {item: amount}.
     */
    public static function preview(PurchaseOrder $order, array $costs): array
    {
        $lines    = self::lines($order);
        $problems = $lines->isEmpty() ? ['Nothing has been received yet, so there is nothing to put a cost on.'] : [];
        $spread   = [];
        $clean    = [];
        foreach (array_values($costs) as $at => $cost) {
            $type   = in_array($cost['type'] ?? null, self::TYPES, true) ? $cost['type'] : 'other';
            $amount = is_numeric($cost['amount'] ?? null) ? round((float) $cost['amount']) : 0;
            $by     = in_array($cost['allocate_by'] ?? null, self::BY, true) ? $cost['allocate_by'] : 'value';
            $name   = ucfirst($type);
            if ($amount <= 0) {
                $problems[] = "{$name}: enter an amount.";
            }
            $weights = match ($by) {
                'quantity'         => $lines->mapWithKeys(fn ($line) => [$line['item'] => $line['units']])->all(),
                'weight', 'volume' => $lines->mapWithKeys(fn ($line) => [$line['item'] => ($line[$by] ?? 0) * $line['units']])->all(),
                'manual'           => $lines->mapWithKeys(fn ($line) => [$line['item'] => max(0, (float) data_get($cost, "shares.{$line['item']}", 0))])->all(),
                default            => $lines->mapWithKeys(fn ($line) => [$line['item'] => $line['value']])->all(),
            };
            if (in_array($by, ['weight', 'volume'], true) && ($none = $lines->whereNull($by)->pluck('name'))->isNotEmpty()) {
                $problems[] = "{$name}: {$none->implode(', ')} " . ($none->count() === 1 ? 'has' : 'have') . " no {$by}, so it cannot be split by {$by}.";
            }
            if ($by === 'manual' && $amount > 0 && (int) round(array_sum($weights)) !== (int) $amount) {
                $problems[] = "{$name}: the amounts by hand add up to " . PurchaseDocument::money(array_sum($weights), PalletSettings::currency()) . ' of ' . PurchaseDocument::money($amount, PalletSettings::currency()) . '.';
            }
            if ($by === 'value' && $lines->isNotEmpty() && array_sum($weights) <= 0) {
                $problems[] = "{$name}: the lines have no cost, so split it by quantity.";
            }
            $spread[$at] = self::share($amount, $weights);
            $clean[$at]  = ['type' => $type, 'billed_by' => trim((string) ($cost['billed_by'] ?? '')) ?: null, 'billed_by_uuid' => $cost['billed_by_uuid'] ?? null, 'invoice' => trim((string) ($cost['invoice'] ?? '')) ?: null, 'amount' => $amount, 'tax_name' => $cost['tax_name'] ?? null, 'tax_rate' => (float) ($cost['tax_rate'] ?? 0), 'allocate_by' => $by];
        }
        $worth = $lines->sum('value');
        $rows  = $lines->map(function ($line) use ($spread, $worth) {
            $parts  = array_map(fn ($shares) => $shares[$line['item']] ?? 0, $spread);
            $landed = array_sum($parts);
            $used   = $line['units'] - $line['in_stock'];
            $toUsed = $line['units'] ? round($landed * $used / $line['units']) : 0;

            return array_diff_key($line, ['rows' => 1]) + ['share' => $worth > 0 ? round($line['value'] / $worth * 100, 1) : null, 'parts' => array_values($parts), 'landed' => $landed, 'landed_unit' => round($line['unit_cost'] + $landed / $line['units'], 4), 'used' => $used, 'to_used' => $toUsed, 'to_stock' => $landed - $toUsed];
        })->values();

        return ['costs' => $clean, 'spread' => $spread, 'lines' => $rows->all(), 'total' => (int) array_sum(array_column($clean, 'amount')), 'units' => (int) $lines->sum('units'), 'to_stock' => (int) $rows->sum('to_stock'), 'to_used' => (int) $rows->sum('to_used'), 'problems' => array_values(array_unique($problems)), 'currency' => PalletSettings::currency(), 'no_weight' => $lines->whereNull('weight')->count(), 'no_volume' => $lines->whereNull('volume')->count(), 'outstanding' => (int) $order->items->sum('outstanding_quantity')];
    }

    /** @return Collection<int, LandedCost> */
    public static function post(PurchaseOrder $order, array $costs): Collection
    {
        return DB::transaction(function () use ($order, $costs) {
            $order = PurchaseOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            if (in_array(Purchasing::stage($order), ['closed', 'closed_short', 'cancelled'], true)) {
                throw new \RuntimeException("{$order->order_number} is closed. Reopen it to add landed costs.");
            }
            if (!$costs) {
                throw new \RuntimeException('Add a cost first.');
            }
            $lines = self::lines($order);
            Inventory::whereIn('uuid', $lines->flatMap(fn ($line) => $line['rows']->pluck('uuid')))->lockForUpdate()->get();
            $plan = self::preview($order, $costs);
            if ($plan['problems']) {
                throw new \RuntimeException(implode(' ', $plan['problems']));
            }
            $before = $lines->mapWithKeys(fn ($line) => [$line['item'] => AverageCost::now($line['product_uuid'], $line['variant_uuid'])]);
            $made   = collect();
            foreach ($plan['costs'] as $at => $cost) {
                $record = LandedCost::create($cost + ['company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'currency' => PalletSettings::currency(), 'status' => 'posted', 'posted_by_uuid' => session('user'), 'posted_at' => now()]);
                foreach ($lines as $line) {
                    $amount = $plan['spread'][$at][$line['item']] ?? 0;
                    if (!$amount) {
                        continue;
                    }
                    $toUsed = round($amount * ($line['units'] - $line['in_stock']) / $line['units']);
                    LandedAllocation::create(['company_uuid' => $order->company_uuid, 'landed_cost_uuid' => $record->uuid, 'purchase_order_item_uuid' => $line['item'], 'product_uuid' => $line['product_uuid'], 'variant_uuid' => $line['variant_uuid'], 'units' => $line['units'], 'in_stock' => $line['in_stock'], 'amount' => $amount, 'to_stock' => $amount - $toUsed, 'to_used' => $toUsed, 'stock_rows' => self::raise($line, $amount - $toUsed)]);
                }
                $sums = LandedAllocation::where('landed_cost_uuid', $record->uuid)->selectRaw('sum(to_stock) as stock, sum(to_used) as used')->first();
                $record->fill(['to_stock' => (float) $sums->stock, 'to_used' => (float) $sums->used])->save();
                $made->push($record);
            }
            $names = $made->pluck('type')->unique();
            foreach (collect($plan['lines'])->where('landed', '>', 0)->where('in_stock', '>', 0) as $line) {
                $mine = $made->filter(fn ($record, $at) => ($plan['spread'][$at][$line['item']] ?? 0) > 0)->pluck('type')->unique()->implode(', ');
                AverageCost::keep($line['product_uuid'], $line['variant_uuid'], $before[$line['item']], ['type' => 'landed', 'uuid' => $made[0]->uuid, 'label' => $mine, 'order' => $order->uuid, 'quantity' => $line['in_stock'], 'unit_cost' => round($line['landed'] / $line['units'], 4)]);
            }
            Purchasing::log($order, 'Landed costs posted', 'landed_costs', ['total' => $plan['total'], 'types' => $names->all(), 'to_stock' => $plan['to_stock'], 'to_used' => $plan['to_used']]);

            return $made;
        });
    }

    /** Put an amount on the rows that hold a line's units. @return array<int, array{uuid: string, units: int, amount: float}> */
    private static function raise(array $line, float $amount): array
    {
        $left = $line['in_stock'];
        $each = $left > 0 ? $amount / $left : 0;
        $done = [];
        foreach ($line['rows'] as $row) {
            if ($left <= 0) {
                break;
            }
            $row             = Inventory::with('product')->where('uuid', $row->uuid)->first();
            $units           = min($left, (int) $row->quantity);
            $row->unit_cost  = round((float) (StockControl::cost($row) ?? 0) + $each * $units / (int) $row->quantity, 4);
            $row->save();
            $left -= $units;
            $done[] = ['uuid' => $row->uuid, 'units' => $units, 'amount' => round($each * $units, 4)];
        }

        return $done;
    }

    /** Take a landed cost back off whatever is still here. */
    public static function reverse(LandedCost $cost): LandedCost
    {
        return DB::transaction(function () use ($cost) {
            $cost = LandedCost::with('allocations')->where('uuid', $cost->uuid)->lockForUpdate()->firstOrFail();
            if ($cost->status !== 'posted') {
                throw new \RuntimeException('That cost is already reversed.');
            }
            $order = PurchaseOrder::where('uuid', $cost->purchase_order_uuid)->firstOrFail();
            if (in_array(Purchasing::stage($order), ['closed', 'closed_short'], true)) {
                throw new \RuntimeException("{$order->order_number} is closed. Reopen it first.");
            }
            foreach ($cost->allocations as $part) {
                $before = AverageCost::now($part->product_uuid, $part->variant_uuid);
                $taken  = 0;
                foreach ((array) $part->stock_rows as $put) {
                    $row = Inventory::where('uuid', $put['uuid'])->lockForUpdate()->first();
                    if ($row && (int) $row->quantity > 0 && $row->unit_cost !== null) {
                        $units          = min((int) $put['units'], (int) $row->quantity);
                        $row->unit_cost = max(0, round((float) $row->unit_cost - ($put['amount'] / $put['units']) * $units / (int) $row->quantity, 4));
                        $row->save();
                        $taken += $units;
                    }
                }
                $taken && AverageCost::keep($part->product_uuid, $part->variant_uuid, $before, ['type' => 'landed', 'uuid' => $cost->uuid, 'label' => "{$cost->type}, reversed", 'order' => $order->uuid, 'quantity' => $taken, 'unit_cost' => -1 * round($part->amount / max(1, $part->units), 4)]);
            }
            $cost->fill(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by_uuid' => session('user')])->save();
            Purchasing::log($order, 'Landed cost reversed', 'landed_costs', ['type' => $cost->type, 'invoice' => $cost->invoice, 'amount' => $cost->amount]);

            return $cost;
        });
    }

    /** The Costs tab. */
    public static function show(PurchaseOrder $order): array
    {
        $costs  = LandedCost::with('allocations')->where('purchase_order_uuid', $order->uuid)->orderBy('id')->get();
        $posted = $costs->where('status', 'posted');
        $items  = $order->items->keyBy('uuid');
        $used   = $posted->flatMap->allocations->groupBy('purchase_order_item_uuid')->map(fn ($parts) => $parts->max(fn ($part) => $part->units - $part->in_stock))->sum();
        $value  = (float) DB::table('pallet_receipts')->where('purchase_order_uuid', $order->uuid)->where('status', 'posted')->sum('value');

        return [
            'currency'  => PalletSettings::currency(), 'order_currency' => $order->currency, 'order_total' => Purchasing::totalsOf($order)['total'], 'received_value' => $value, 'receipts' => DB::table('pallet_receipts')->where('purchase_order_uuid', $order->uuid)->where('status', 'posted')->count(),
            'landed'    => (float) $posted->sum('amount'), 'types' => $posted->pluck('type')->unique()->values()->all(), 'to_stock' => (float) $posted->sum('to_stock'), 'to_used' => (float) $posted->sum('to_used'), 'used_units' => (int) $used, 'landed_total' => $value + (float) $posted->sum('amount'),
            'is_locked' => in_array(Purchasing::stage($order), ['closed', 'closed_short', 'cancelled'], true),
            'costs'     => $costs->map(fn ($cost) => ['uuid' => $cost->uuid, 'type' => $cost->type, 'billed_by' => $cost->billed_by, 'invoice' => $cost->invoice, 'amount' => $cost->amount, 'tax_name' => $cost->tax_name, 'allocate_by' => $cost->allocate_by, 'on' => $cost->allocate_by === 'manual' ? $cost->allocations->map(fn ($part) => $items->get($part->purchase_order_item_uuid)?->product?->name)->filter()->values()->all() : [], 'status' => $cost->status, 'posted_at' => $cost->posted_at?->toIso8601String(), 'posted_by' => StockControl::person($cost->posted_by_uuid)['name'] ?? null, 'reversed_at' => $cost->reversed_at?->toIso8601String()])->all(),
            'history'   => AverageCost::history(['order' => $order->uuid], 100),
        ];
    }
}
