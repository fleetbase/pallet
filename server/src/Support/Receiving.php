<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CostHistory;
use Fleetbase\Pallet\Models\Discrepancy;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\LandedCost;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\ReceiptLine;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\SupplierReturn;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Taking a delivery in. `plan` says what a receipt would write and everything that stops it;
 * `post` runs the same plan on locked rows and writes it: stock, ledger, the order's lines,
 * what was wrong, the average costs and the trail, in one transaction. `reverse` takes a
 * receipt back. What the sheet reads is in ReceivingSheet.
 */
class Receiving
{
    /** Order statuses nothing can be received against. */
    public const ENDED = ['received', 'cancelled', 'closed', 'closed_short'];

    public const ACTIONS = ['return', 'keep', 'write_off'];

    /* ── The rules ──────────────────────────────────────────────────────── */

    /** How far over the order a line may go, in percent: the supplier's own, else the company's. */
    public static function tolerance(PurchaseOrder $order): float
    {
        $own = data_get($order->supplier?->meta, 'terms.over_receipt');

        return is_numeric($own) ? max(0, (float) $own) : max(0, (float) PalletSettings::get('receiving.over_tolerance', 5));
    }

    /** Units over the order one line may still take without somebody accepting them. */
    public static function allowance(PurchaseOrderItem $item, float $tolerance): int
    {
        $isOver = max(0, (int) $item->quantity_received + (int) $item->closed_short - (int) $item->quantity);

        return max(0, (int) floor((int) $item->quantity * $tolerance / 100) - $isOver);
    }

    /** The permission to take more than the tolerance allows. */
    public const ACCEPT_OVER = 'accept-over-receipt-for purchase-order';

    /** The permission to take a receipt back. */
    public const REVERSE = 'reverse-receipt-for purchase-order';

    /** Whether a product is checked before it can be used: always, or while its supplier is new and its terms ask for it. */
    public static function needsCheck(PurchaseOrder $order, ?Product $product): bool
    {
        return (bool) $product?->requires_quality_check || self::isEarly($order);
    }

    /** One of the first deliveries of a supplier whose first ones are checked. */
    public static function isEarly(PurchaseOrder $order): bool
    {
        static $known = null;
        $known ??= new \WeakMap();

        return $known[$order] ??= $order->supplier_uuid && data_get($order->supplier?->meta, 'terms.qc_first') && Receipt::where('company_uuid', $order->company_uuid)->where('supplier_uuid', $order->supplier_uuid)->where('status', 'posted')->count() < Suppliers::FIRST_DELIVERIES;
    }

    /** Days a product must still have when it arrives, or null when nobody said. */
    public static function shelfDays(?Product $product): ?int
    {
        $days = $product?->min_receive_days ?? PalletSettings::get('receiving.min_shelf_days');

        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /** What a unit of a line cost after its discount, in the currency stock is valued in. Null when there is no rate for the order's. */
    public static function unitCost(PurchaseOrderItem $item, PurchaseOrder $order): ?float
    {
        $cost = $item->line_cost;
        if ($cost === null || $cost <= 0) {
            return null;
        }
        $net = PurchaseApprovals::inCompanyCurrency($cost * (1 - min(100, max(0, (float) $item->discount)) / 100), $order->currency ?: $item->currency);

        return $net === null ? null : round($net, 4);
    }

    /* ── The plan ───────────────────────────────────────────────────────── */

    /**
     * What posting this would write. Nothing is written here.
     *
     * A line: item, quantity (good and damaged together), lots [{lot, quantity, expires, made}], serials,
     * location or splits [{location, quantity}], damaged, damage {reason, action, files}, missing, refused,
     * shelf (accept or quarantine), over (accept), close_short, note.
     *
     * @return array{problems: array, movements: Collection, averages: array, discrepancies: array, closing: array, confirm: array, taken: array<string, int>}
     */
    public static function plan(PurchaseOrder $order, array $data): array
    {
        $items     = $order->items->keyBy('uuid');
        $isStrict  = (bool) ($data['is_checked'] ?? true);
        $later     = (bool) ($data['put_away_later'] ?? false);
        $tolerance = self::tolerance($order);
        $plan      = ['problems' => [], 'confirm' => [], 'movements' => collect(), 'discrepancies' => [], 'closing' => [], 'averages' => [], 'taken' => []];
        $serials   = [];
        $houses    = [];
        $places    = [];
        $say       = function (string $code, string $message, ?PurchaseOrderItem $item = null) use (&$plan) {
            $plan['problems'][] = ['code' => $code, 'item' => $item?->uuid, 'message' => $message];
        };

        foreach ((array) ($data['lines'] ?? []) as $line) {
            $item    = $items->get(data_get($line, 'item')) ?? $items->firstWhere('public_id', data_get($line, 'item'));
            $units   = max(0, (int) data_get($line, 'quantity'));
            $refused = max(0, (int) data_get($line, 'refused'));
            $missing = max(0, (int) data_get($line, 'missing'));
            $closes  = (bool) data_get($line, 'close_short');
            if ($units + $refused + $missing === 0 && !$closes) {
                continue;
            }
            if (!$item) {
                $say('line', 'A line on this receipt is not on the order.');
                continue;
            }
            $product = $item->product;
            $name    = $product?->name ?? $item->sku ?? 'A line';
            $left    = (int) $item->outstanding_quantity;
            $cost    = self::unitCost($item, $order);
            $house   = $item->warehouse_uuid ?: $order->warehouse_uuid;
            if (!$house) {
                $say('warehouse', 'A warehouse is required before purchase order items can be received.', $item);
                continue;
            }
            $warehouse = $houses[$house] ??= Warehouse::where('uuid', $house)->first();
            $problem   = function (string $type, int $quantity, string $resolution, string $status, array $more = []) use (&$plan, $item, $cost) {
                $plan['discrepancies'][] = $more + ['item' => $item, 'type' => $type, 'quantity' => $quantity, 'resolution' => $resolution, 'status' => $status, 'value' => round(($cost ?? 0) * $quantity)];
            };
            if ($refused) {
                $problem(data_get($line, 'refused_for') === 'shelf_life' ? 'shelf_life' : 'over', $refused, 'refused', 'info');
            }
            if ($missing) {
                $problem('missing', $missing, '', 'open', ['note' => data_get($line, 'note')]);
            }
            if ($closes && ($short = max(0, $left - $units)) > 0) {
                $plan['closing'][] = ['item' => $item, 'name' => $name, 'units' => $short];
            }
            if (!$units) {
                continue;
            }
            if ($product && $warehouse && !$product->mayBeStockedIn($house)) {
                $say('stocked', "{$name} may not be stocked in that warehouse. Its edit sheet says where it may.", $item);
            }

            // More than was ordered
            $over = max(0, $units - $left);
            if ($over) {
                $isAccepted = ($data['accept_over'] ?? false) || in_array(data_get($line, 'over'), ['accept', true], true);
                $isWithin   = $over <= self::allowance($item, $tolerance);
                if ($isStrict && !$isWithin && data_get($line, 'over') !== 'accept') {
                    $say('over', "{$name}: {$units} of {$left}. {$over} over is above the " . (float) $tolerance . '% over-receipt tolerance.', $item);
                } elseif (!$isStrict && !$isAccepted) {
                    $say('over', "{$name}: {$units} is more than the {$left} outstanding. Accept the extra units or enter {$left}.", $item);
                } elseif (!$isWithin && !Access::can(self::ACCEPT_OVER)) {
                    $say('permission', "{$name}: {$over} over is above the " . (float) $tolerance . '% tolerance. Anyone with permission to accept over-receipts can take them.', $item);
                } elseif (!$isAccepted) {
                    $plan['confirm'][] = ['item' => $item->uuid, 'name' => $name, 'over' => $over];
                }
                $problem('over', $over, 'accepted', 'awaiting_bill', ['billed' => $units]);
            }

            // Lots: one for the whole line, or several that add up to it
            $lots = collect((array) data_get($line, 'lots'))->map(fn ($lot) => ['lot' => trim((string) data_get($lot, 'lot')) ?: null, 'quantity' => max(0, (int) data_get($lot, 'quantity')), 'expires' => data_get($lot, 'expires') ?: null, 'made' => data_get($lot, 'made') ?: null])->filter(fn ($lot) => $lot['quantity'] > 0)->values();
            $lots = $lots->isNotEmpty() ? $lots : collect([['lot' => trim((string) data_get($line, 'lot')) ?: null, 'quantity' => $units, 'expires' => data_get($line, 'expires') ?: null, 'made' => data_get($line, 'made') ?: null]]);
            if ($lots->sum('quantity') !== $units) {
                $say('lots', "{$name}: the lots hold {$lots->sum('quantity')} of the {$units} received.", $item);
            }
            if ($product?->is_lot_tracked && $lots->contains(fn ($lot) => !$lot['lot'])) {
                $say('lot', "{$name} is lot-tracked; enter a lot number.", $item);
            }
            if ($product?->is_perishable && $lots->contains(fn ($lot) => !$lot['expires'])) {
                $say('expiry', "{$name} is perishable; enter an expiry date.", $item);
            }
            $known = Batch::where('company_uuid', $order->company_uuid)->where('product_uuid', $item->product_uuid)->whereIn('batch_number', $lots->pluck('lot')->filter())->get()->keyBy('batch_number');
            foreach ($lots as $lot) {
                $had = $known->get($lot['lot'])?->expiry_date_at;
                if ($isStrict && $had && $lot['expires'] && !Carbon::parse($had)->isSameDay(Carbon::parse($lot['expires']))) {
                    $say('lot_expiry', "Lot {$lot['lot']} of {$name} is already here with the expiry " . Carbon::parse($had)->format('M j, Y') . '. Check the label.', $item);
                }
            }

            // Short shelf life
            $shelf    = data_get($line, 'shelf');
            $soonest  = $lots->pluck('expires')->filter()->min();
            $daysLeft = $soonest ? (int) now()->startOfDay()->diffInDays(Carbon::parse($soonest)->startOfDay(), false) : null;
            $minimum  = self::shelfDays($product);
            $isShort  = $minimum && $daysLeft !== null && $daysLeft < $minimum;
            if ($isShort && $isStrict && !in_array($shelf, ['accept', 'quarantine'], true)) {
                $say('shelf', "{$name} expires {$soonest}: {$daysLeft} days left. The minimum remaining shelf life on receipt is {$minimum} days.", $item);
            }
            if ($isShort) {
                $problem('shelf_life', $units, $shelf === 'quarantine' ? 'quarantine' : 'use_first', $shelf === 'quarantine' ? 'open' : 'closed', ['note' => "{$daysLeft} days left; {$minimum} are asked for"]);
            }

            // Serials
            $mine = collect((array) data_get($line, 'serials'))->map(fn ($serial) => trim((string) $serial))->filter()->values();
            if ($product?->is_serialized && $mine->count() !== $units) {
                $say('serials', "{$name}: {$units} " . ($units === 1 ? 'serial is' : 'serials are') . " needed and {$mine->count()} " . ($mine->count() === 1 ? 'is' : 'are') . ' entered.', $item);
            }
            foreach ($mine->countBy()->filter(fn ($count, $serial) => $count > 1 || isset($serials[$serial])) as $serial => $count) {
                $say('serial', "{$serial} is on this receipt twice.", $item);
            }
            foreach (self::serialsHeld($mine->all(), $order->company_uuid) as $serial => $where) {
                $say('serial', "{$serial} is already in stock at {$where}, so it cannot be received again. Check the label.", $item);
            }
            $serials += $mine->flip()->all();

            // Condition
            $damaged = max(0, (int) data_get($line, 'damaged'));
            $action  = in_array(data_get($line, 'damage.action'), self::ACTIONS, true) ? $line['damage']['action'] : 'return';
            if ($damaged > $units) {
                $say('damage', "{$name}: {$damaged} damaged is more than the {$units} received.", $item);
                $damaged = $units;
            }
            if ($damaged) {
                if (!trim((string) data_get($line, 'damage.reason'))) {
                    $say('damage', "{$name}: say what is wrong with the {$damaged} damaged.", $item);
                }
                if ($isStrict && !array_filter((array) data_get($line, 'damage.files'))) {
                    $say('photos', "{$name}: damaged units need a photo.", $item);
                }
                $problem('damaged', $damaged, $action, $action === 'return' ? 'open' : 'closed', ['reason' => trim((string) data_get($line, 'damage.reason')), 'files' => array_values(array_filter((array) data_get($line, 'damage.files'))), 'state' => 'damaged']);
            }

            // Where each goes
            $zone   = data_get($line, 'zone');
            $chosen = $zone && !data_get($line, 'location') ? null : data_get($line, 'location');
            if ($zone) {
                $zone = WarehouseZone::where('company_uuid', $order->company_uuid)->where('warehouse_uuid', $house)->where(fn ($where) => $where->where('uuid', $zone)->orWhere('public_id', $zone))->value('uuid') ?? $say('zone', 'Selected receiving zone could not be found for this warehouse.', $item);
            }
            $find = function (?string $id) use ($house, $item, $say) {
                $bin = $id ? Locations::find($id, $house) : null;
                $id && !$bin && $say('location', 'Selected receiving bin could not be found for this warehouse.', $item);

                return $bin;
            };
            $needsCheck = self::needsCheck($order, $product);
            $why        = $needsCheck ? 'quality_check' : ($shelf === 'quarantine' ? 'shelf_life' : null);
            $apart      = Warehouses::defaultLocation($warehouse, 'quarantine');
            $broken     = Warehouses::defaultLocation($warehouse, 'damaged') ?? $apart;
            $bin        = $find($chosen);
            $splits     = collect((array) data_get($line, 'splits'))->map(fn ($split) => ['bin' => $find(data_get($split, 'location')), 'quantity' => max(0, (int) data_get($split, 'quantity'))])->filter(fn ($split) => $split['quantity'] > 0)->values();
            $good       = $units - $damaged;
            if ($splits->isNotEmpty() && !$why && !$later && $splits->sum('quantity') !== $good) {
                $say('splits', "{$name}: {$splits->sum('quantity')} of {$good} have a location.", $item);
            }
            if (!$bin && !$zone && !$later && $splits->isEmpty()) {
                $bin = ReceivingSheet::landsIn($order, $warehouse, $product);
            }
            $goods = match (true) {
                (bool) $why            => [['bin' => $needsCheck ? ($find($chosen) ?? $apart ?? $bin) : ($apart ?? $bin), 'quantity' => $good]],
                $later                 => [['bin' => null, 'quantity' => $good]],
                $splits->isNotEmpty()  => $splits->all(),
                default                => [['bin' => $bin, 'quantity' => $good]],
            };
            $parts = [];
            foreach ($goods as $part) {
                $parts[] = $part + ['state' => $why ? 'quarantine' : 'available', 'why' => $why];
            }
            $damaged && $parts[] = ['bin' => $broken ?? $bin, 'quantity' => $damaged, 'state' => 'damaged', 'why' => 'damaged'];

            // Lots and serials are dealt out over the places in order, damaged units last
            $rest   = $lots->all();
            $tags   = $mine->all();
            $single = !$product?->is_serialized ? (data_get($line, 'serial') ?: null) : null;
            foreach ($parts as $part) {
                $open = $part['quantity'];
                if ($part['bin'] && $product) {
                    $taking = ($places[$part['bin']->uuid] ?? 0) + $part['quantity'];
                    $stop   = Locations::stop($part['bin'], 'putaway') ?? ($part['state'] === 'available' && $isStrict ? self::noRoom($warehouse, $part['bin'], $taking) ?? PutAway::mixRefusal($warehouse, $part['bin'], $product, null, $lots->first()['lot']) : null);
                    $stop && $say('location', "{$name}: {$stop}", $item);
                    $places[$part['bin']->uuid] = $taking;
                }
                while ($open > 0 && $rest) {
                    $lot   = &$rest[array_key_first($rest)];
                    $take  = min($open, $lot['quantity']);
                    $batch = $known->get($lot['lot']);
                    $isOut = $batch && in_array($batch->status, StockOnHand::HELD, true) && $part['state'] === 'available';
                    $base  = [
                        'item' => $item, 'product' => $product, 'name' => $name, 'warehouse' => $house, 'bin' => $part['bin'], 'zone' => $part['bin']?->zone_uuid ?? ($zone ?: null), 'state' => $isOut ? 'quarantine' : $part['state'], 'why' => $isOut ? 'lot' : $part['why'],
                        'lot'  => $lot['lot'], 'expires' => $lot['expires'], 'made' => $lot['made'], 'serial' => $single, 'unit_cost' => $cost, 'note' => data_get($line, 'note'), 'action' => $part['state'] === 'damaged' ? $action : null, 'damage' => data_get($line, 'damage'), 'shelf' => $isShort,
                    ];
                    if ($product?->is_serialized && $tags) {
                        foreach (array_splice($tags, 0, $take) as $serial) {
                            $plan['movements']->push(['quantity' => 1, 'serial' => $serial] + $base);
                        }
                    } else {
                        $plan['movements']->push(['quantity' => $take] + $base);
                    }
                    $open -= $take;
                    $lot['quantity'] -= $take;
                    if ($lot['quantity'] <= 0) {
                        array_shift($rest);
                    }
                    unset($lot);
                }
            }
            $plan['taken'][$item->uuid] = ($plan['taken'][$item->uuid] ?? 0) + $units;
        }

        foreach ($plan['movements']->groupBy(fn ($move) => $move['item']->product_uuid . '|' . $move['item']->variant_uuid) as $key => $moves) {
            [$product, $variant] = explode('|', $key) + [1 => null];
            $before              = AverageCost::now($product, $variant ?: null);
            $in                  = (int) $moves->sum('quantity');
            $priced              = $moves->whereNotNull('unit_cost');
            $at                  = $priced->sum('quantity') ? round($priced->sum(fn ($move) => $move['quantity'] * $move['unit_cost']) / $priced->sum('quantity'), 4) : null;
            $plan['averages'][]  = ['product_uuid' => $product, 'variant_uuid' => $variant ?: null, 'name' => $moves[0]['name'], 'on_hand' => $before['on_hand'], 'before' => $before['average'], 'in' => $in, 'at' => $at, 'after' => AverageCost::after($before, $in, $at)];
        }

        return $plan;
    }

    private static function noRoom(Warehouse $warehouse, BinLocation $bin, int $units): ?string
    {
        $free = Locations::whenFull($warehouse) === 'block' ? Locations::free($bin) : null;

        return $free !== null && $units > $free ? "{$bin->bin_number} has room for " . max(0, (int) $free) . ", not {$units}." : null;
    }

    /** Serials that are somewhere in the company's stock, with where. */
    public static function serialsHeld(array $serials, ?string $company = null): array
    {
        return !$serials ? [] : Inventory::withOnly([])->with('warehouse')->where('company_uuid', $company ?: session('company'))->whereIn('serial_number', $serials)->where('quantity', '>', 0)->get()
            ->mapWithKeys(fn ($row) => [$row->serial_number => $row->warehouse?->name ?? 'another warehouse'])->all();
    }

    /* ── Posting ────────────────────────────────────────────────────────── */

    public static function post(PurchaseOrder $order, array $data): Receipt
    {
        return DB::transaction(function () use ($order, $data) {
            $order = PurchaseOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            $order->setRelation('items', PurchaseOrderItem::with(['product', 'variant'])->where('purchase_order_uuid', $order->uuid)->lockForUpdate()->get());
            if ($why = self::refusal($order)) {
                throw new \RuntimeException($why);
            }
            $plan = self::plan($order, $data);
            if ($plan['problems']) {
                throw new \RuntimeException(implode(' ', array_unique(array_column($plan['problems'], 'message'))));
            }
            if ($plan['confirm']) {
                $one = $plan['confirm'][0];
                throw new \RuntimeException("{$one['name']}: {$one['over']} more than ordered. Accept the extra units or enter fewer.");
            }
            if ($plan['movements']->isEmpty() && !$plan['closing'] && !$plan['discrepancies']) {
                throw new \RuntimeException('No items provided for receipt.');
            }

            $moves   = $plan['movements'];
            $count   = fn (string $state) => (int) $moves->where('state', $state)->sum('quantity');
            $receipt = self::draftOf($order) ?? new Receipt(['company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'started_by_uuid' => session('user'), 'started_at' => now(), 'number' => self::nextNumber()]);
            $receipt->fill([
                'supplier_uuid'  => $order->supplier_uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'status' => 'posted', 'draft' => null,
                'delivery_note'  => trim((string) ($data['delivery_note'] ?? '')) ?: null, 'dock_uuid' => ($data['dock_uuid'] ?? null) ?: null, 'arrived_at' => ($data['arrived_at'] ?? null) ? Carbon::parse($data['arrived_at']) : now(), 'put_away_later' => (bool) ($data['put_away_later'] ?? false),
                'line_count'     => $moves->pluck('item.uuid')->unique()->count(), 'units' => (int) $moves->sum('quantity'), 'accepted' => $count('available'), 'quarantined' => $count('quarantine'), 'damaged' => $count('damaged'),
                'value'          => round($moves->sum(fn ($move) => $move['quantity'] * ($move['unit_cost'] ?? 0))), 'currency' => PalletSettings::currency(), 'posted_by_uuid' => session('user'), 'posted_at' => now(),
            ])->save();

            $before = collect($plan['averages'])->mapWithKeys(fn ($row) => [$row['product_uuid'] . '|' . $row['variant_uuid'] => AverageCost::now($row['product_uuid'], $row['variant_uuid'])]);
            $lines  = collect();
            foreach ($moves as $move) {
                $lines->push([$move, self::write($order, $receipt, $move)]);
            }
            $summary = self::onTheOrder($order, $plan, $lines);
            self::raise($order, $receipt, $plan, $lines);
            foreach ($plan['averages'] as $row) {
                AverageCost::keep($row['product_uuid'], $row['variant_uuid'], $before[$row['product_uuid'] . '|' . $row['variant_uuid']], ['type' => 'receipt', 'uuid' => $receipt->uuid, 'label' => $receipt->number, 'order' => $order->uuid, 'quantity' => $row['in'], 'unit_cost' => $row['at']]);
            }

            $about = ['receipt_number' => $receipt->number, 'receipt' => $receipt->public_id, 'delivery_note' => $receipt->delivery_note, 'units' => $receipt->units, 'discrepancies' => count($plan['discrepancies'])];
            $order->unsetRelation('items');
            self::settle($order, $summary, $about);

            return $receipt->fresh(['lines']);
        });
    }

    public static function refusal(PurchaseOrder $order): ?string
    {
        $stage     = Purchasing::stage($order);
        $warehouse = $order->warehouse;

        return match (true) {
            in_array($order->status, self::ENDED, true)                                            => "Purchase order [{$order->public_id}] cannot be received because its status is '{$order->status}'.",
            in_array($stage, ['draft', 'awaiting_approval'], true) && $order->status !== 'pending' => "{$order->order_number} is not approved yet, so nothing can be received against it.",
            default                                                                                => $warehouse ? Warehouses::refusal($warehouse, 'receive') : Access::refusal('receive purchase-order'),
        };
    }

    /** One movement: the stock row, the ledger and the receipt's own line. */
    private static function write(PurchaseOrder $order, Receipt $receipt, array $move): ReceiptLine
    {
        $item  = $move['item'];
        $batch = null;
        if ($move['lot']) {
            $batch = Batch::firstOrCreate(
                ['company_uuid' => $order->company_uuid, 'product_uuid' => $item->product_uuid, 'batch_number' => $move['lot']],
                ['created_by_uuid' => session('user'), 'variant_uuid' => $item->variant_uuid, 'quantity' => 0, 'expiry_date_at' => $move['expires'] ? Carbon::parse($move['expires']) : null, 'manufacture_date_at' => $move['made'] ? Carbon::parse($move['made']) : null]
            );
            if (!$batch->expiry_date_at && $move['expires']) {
                $batch->update(['expiry_date_at' => Carbon::parse($move['expires'])]);
            }
            Batch::where('uuid', $batch->uuid)->update(['quantity' => DB::raw('coalesce(quantity, 0) + ' . (int) $move['quantity'])]);
        }
        $row = self::stockRow($order, $receipt, $move, $batch);
        // every movement names the order, line and receipt it came from, so the ledger can say where units came from
        $row->add($move['quantity'], 'received', array_filter([
            'source'                   => 'purchase_order_receipt', 'reference_type' => 'purchase_order', 'reference' => $order->public_id, 'reference_number' => $order->order_number, 'purchase_order_uuid' => $order->uuid, 'purchase_order_item_uuid' => $item->uuid,
            'receipt'                  => $receipt->number, 'lot_number' => $move['lot'], 'expiry_date' => $move['expires'], 'note' => $move['note'], 'reason' => ['damaged' => 'Arrived damaged', 'quality_check' => 'Needs a quality check', 'shelf_life' => 'Short shelf life', 'lot' => 'The lot is on hold'][$move['why']] ?? null,
        ], fn ($value) => $value !== null && $value !== ''));
        if ($move['note']) {
            $row->comments = $move['note'];
            $row->save();
        }

        return ReceiptLine::create([
            'company_uuid'   => $order->company_uuid, 'receipt_uuid' => $receipt->uuid, 'purchase_order_uuid' => $order->uuid, 'purchase_order_item_uuid' => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $move['warehouse'],
            'inventory_uuid' => $row->uuid, 'batch_uuid' => $batch?->uuid, 'bin_location_uuid' => $row->bin_location_uuid, 'lot_number' => $move['lot'], 'serial_number' => $move['serial'], 'expiry_date_at' => $move['expires'], 'quantity' => $move['quantity'], 'state' => $move['state'], 'unit_cost' => $move['unit_cost'],
        ]);
    }

    /**
     * The row units join: the same stock in the same place, or a new one. A blank lot, serial or bin means
     * "none", not "any". Held units always get a row of their own, so each can be judged by itself.
     */
    private static function stockRow(PurchaseOrder $order, Receipt $receipt, array $move, ?Batch $batch): Inventory
    {
        $item = $move['item'];
        if ($move['state'] === 'available') {
            $row = Inventory::where('company_uuid', $order->company_uuid)->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->where('warehouse_uuid', $move['warehouse'])
                ->when($batch, fn ($query) => $query->where(fn ($where) => $where->where('batch_uuid', $batch->uuid)->orWhere('lot_number', $move['lot'])), fn ($query) => $query->whereNull('lot_number')->whereNull('batch_uuid')
                    ->where(fn ($where) => $move['expires'] ? $where->whereNull('expiry_date_at')->orWhereDate('expiry_date_at', Carbon::parse($move['expires'])->format('Y-m-d')) : $where->whereNull('expiry_date_at')))
                ->where('serial_number', $move['serial'])->where('bin_location_uuid', $move['bin']?->uuid)->whereIn('status', StockControl::USABLE)->lockForUpdate()->first();
            if ($row) {
                $had = (int) $row->quantity;
                // units of different cost sharing a row are carried at their average
                if ($move['unit_cost'] !== null) {
                    $row->unit_cost = $row->unit_cost === null || $had <= 0 ? $move['unit_cost'] : round(($had * (float) $row->unit_cost + $move['quantity'] * $move['unit_cost']) / ($had + $move['quantity']), 4);
                }
                $row->batch_uuid ??= $batch?->uuid;

                return $row;
            }
        }

        // made empty and received into, so the one movement it has carries the order
        return Inventory::create([
            'company_uuid'   => $order->company_uuid, 'created_by_uuid' => session('user'), 'supplier_uuid' => $order->supplier_uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'batch_uuid' => $batch?->uuid,
            'warehouse_uuid' => $move['warehouse'], 'bin_location_uuid' => $move['bin']?->uuid, 'zone_uuid' => $move['zone'], 'quantity' => 0, 'available_quantity' => 0, 'reserved_quantity' => 0, 'unit_cost' => $move['unit_cost'], 'lot_number' => $move['lot'], 'serial_number' => $move['serial'],
            'expiry_date_at' => $move['expires'] ? Carbon::parse($move['expires']) : null, 'manufactured_date_at' => $move['made'] ? Carbon::parse($move['made']) : null, 'received_at' => now(), 'comments' => $move['note'], 'status' => $move['state'] === 'available' ? 'active' : StockControl::HELD,
            'damaged'        => $move['state'] === 'damaged' ? $move['quantity'] : 0, 'meta' => $move['why'] ? ['held_for' => $move['why'], 'receipt' => $receipt->number, 'order' => $order->order_number] : ($move['shelf'] ? ['use_first' => true] : null),
        ]);
    }

    /** What the order's lines say now. */
    private static function onTheOrder(PurchaseOrder $order, array $plan, Collection $lines): array
    {
        $summary = [];
        foreach ($plan['taken'] as $uuid => $units) {
            $item = $order->items->firstWhere('uuid', $uuid);
            $over = max(0, $units - (int) $item->outstanding_quantity);
            if ($over) {
                $item->meta = array_merge((array) $item->meta, ['over_received' => (int) data_get($item->meta, 'over_received', 0) + $over]);
            }
            $item->quantity_received = (int) $item->quantity_received + $units;
            $item->received_at       = now();
            $item->status            = $item->outstanding_quantity > 0 ? 'partial' : 'received';
            $item->save();
            ProductSupplier::costReceived($item->product, $order->supplier_uuid, $item->line_cost, $item->currency ?? $order->currency);
            $first     = $lines->first(fn ($pair) => $pair[0]['item']->uuid === $uuid);
            $summary[] = ['item_uuid' => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'quantity_received' => $units, 'inventory_uuid' => $first[1]->inventory_uuid ?? null, 'status' => $item->status];
        }
        foreach ($plan['closing'] as $close) {
            self::closeLine($close['item']);
        }

        return $summary;
    }

    /** Stop expecting what is left of a line. */
    public static function closeLine(PurchaseOrderItem $item): int
    {
        $left = (int) $item->outstanding_quantity;
        if ($left > 0) {
            $item->closed_short = (int) $item->closed_short + $left;
            $item->meta         = array_merge((array) $item->meta, ['closed_short' => $item->closed_short]);
            $item->status       = (int) $item->quantity_received > 0 ? 'received' : 'closed_short';
            $item->save();
        }

        return $left;
    }

    /** Write down what was wrong, and write off what is thrown away. */
    private static function raise(PurchaseOrder $order, Receipt $receipt, array $plan, Collection $lines): void
    {
        $number = (int) Discrepancy::withTrashed()->where('purchase_order_uuid', $order->uuid)->max('number');
        foreach ($plan['discrepancies'] as $one) {
            $item = $one['item'];
            $mine = $lines->filter(fn ($pair) => $pair[0]['item']->uuid === $item->uuid);
            $at   = isset($one['state']) ? $mine->first(fn ($pair) => $pair[0]['state'] === $one['state']) : $mine->first();
            $row  = Discrepancy::create([
                'company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'purchase_order_item_uuid' => $item->uuid, 'supplier_uuid' => $order->supplier_uuid, 'receipt_uuid' => $receipt->uuid, 'receipt_line_uuid' => $at[1]->uuid ?? null, 'inventory_uuid' => $at[1]->inventory_uuid ?? null, 'product_uuid' => $item->product_uuid,
                'number'       => ++$number, 'type' => $one['type'], 'quantity' => $one['quantity'], 'value' => $one['value'], 'currency' => PalletSettings::currency(), 'resolution' => $one['resolution'] ?: null, 'status' => $one['status'], 'reason' => $one['reason'] ?? null, 'note' => $one['note'] ?? null, 'created_by_uuid' => session('user'),
                'resolved_at'  => $one['status'] === 'closed' ? now() : null, 'resolved_by_uuid' => $one['status'] === 'closed' ? session('user') : null, 'meta' => array_filter(['files' => $one['files'] ?? null, 'billed' => $one['billed'] ?? null]),
            ]);
            if ($one['files'] ?? null) {
                // they stay with the order, whose attachments say which receipt took them
                File::where('company_uuid', $order->company_uuid)->whereIn('uuid', $one['files'])->get()->each(fn ($file) => $file->fill(['meta' => array_merge((array) $file->meta, ['kind' => 'photo', 'receipt' => $receipt->number, 'discrepancy' => $row->uuid])])->save());
            }
            if ($one['type'] === 'damaged' && $one['resolution'] === 'write_off') {
                foreach ($mine->filter(fn ($pair) => $pair[0]['state'] === 'damaged') as [, $line]) {
                    self::writeOff($line->inventory_uuid, (int) $line->quantity, $one['reason'], $receipt->number, $one['files'] ?? []);
                }
            }
        }
    }

    /** Take damaged units out of stock with an adjustment, which the company's own limits may hold for approval. */
    public static function writeOff(string $inventory, int $units, ?string $reason, ?string $reference, array $files = []): \Fleetbase\Pallet\Models\StockAdjustment
    {
        $row = Inventory::with('product')->where('company_uuid', session('company'))->where('uuid', $inventory)->firstOrFail();

        return StockAdjustments::make(['inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'variant_uuid' => $row->variant_uuid, 'reason' => $reason ?: 'Arrived damaged', 'reason_code' => 'Damaged', 'note' => $reason ?: 'Arrived damaged', 'reference' => $reference, 'files' => $files], 'damage', $units, $row->product);
    }

    /** Where the order stands once its lines changed, and the line in its trail. */
    private static function settle(PurchaseOrder $order, array $summary, array $about): void
    {
        $items = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get();
        $isAll = $items->isNotEmpty() && $items->every(fn ($item) => $item->outstanding_quantity <= 0);
        if (!$summary) {
            $isAll && $order->fill(['status' => $items->sum('quantity_received') > 0 ? 'received' : 'closed_short'])->save();
            Purchasing::log($order, 'Lines closed short', 'changed', $about);
        } elseif ($isAll) {
            $order->markAsReceived($summary, $about);
        } else {
            $order->markAsPartiallyReceived($summary, $about);
        }
    }

    /* ── Drafts and numbers ─────────────────────────────────────────────── */

    public static function draftOf(PurchaseOrder $order): ?Receipt
    {
        return Receipt::where('company_uuid', $order->company_uuid)->where('purchase_order_uuid', $order->uuid)->where('status', 'draft')->latest('id')->first();
    }

    public static function nextNumber(string $pattern = 'RC-', string $table = 'pallet_receipts'): string
    {
        $last = DB::table($table)->where('company_uuid', session('company'))->where('number', 'like', "{$pattern}%")->orderByRaw('length(number) desc')->orderByDesc('number')->value('number');

        return $pattern . str_pad((string) ((int) substr((string) $last, strlen($pattern)) + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Keep what was counted so far. Nothing is stock until it is posted. */
    public static function saveDraft(PurchaseOrder $order, array $data): Receipt
    {
        return DB::transaction(function () use ($order, $data) {
            $order = PurchaseOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order)) {
                throw new \RuntimeException($why);
            }
            $receipt = self::draftOf($order) ?? new Receipt(['company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'supplier_uuid' => $order->supplier_uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'number' => self::nextNumber(), 'status' => 'draft', 'started_by_uuid' => session('user'), 'started_at' => now()]);
            $receipt->fill(['delivery_note' => trim((string) ($data['delivery_note'] ?? '')) ?: null, 'dock_uuid' => ($data['dock_uuid'] ?? null) ?: null, 'arrived_at' => ($data['arrived_at'] ?? null) ? Carbon::parse($data['arrived_at']) : null, 'put_away_later' => (bool) ($data['put_away_later'] ?? false), 'draft' => ['lines' => (array) ($data['lines'] ?? []), 'log' => array_slice((array) ($data['log'] ?? []), 0, 100), 'asked' => data_get($receipt->draft, 'asked')]])->save();

            return $receipt;
        });
    }

    /* ── Taking a receipt back ──────────────────────────────────────────── */

    /** Why a receipt cannot be taken back, or null. */
    public static function irreversible(Receipt $receipt): ?string
    {
        if ($receipt->status !== 'posted') {
            return "{$receipt->number} is not posted.";
        }
        if ($why = Access::refusal(self::REVERSE)) {
            return $why;
        }
        if (LandedCost::where('purchase_order_uuid', $receipt->purchase_order_uuid)->where('status', 'posted')->where('posted_at', '>=', $receipt->posted_at)->exists()) {
            return "Landed costs were posted after {$receipt->number}. Reverse them first.";
        }
        if (SupplierReturn::whereHas('lines', fn ($query) => $query->whereIn('receipt_line_uuid', $receipt->lines->pluck('uuid')))->where('status', '!=', 'cancelled')->exists()) {
            return "Units of {$receipt->number} are on a return to the supplier. Cancel the return first.";
        }
        $rows = Inventory::withTrashed()->with('product')->whereIn('uuid', $receipt->lines->pluck('inventory_uuid'))->get()->keyBy('uuid');
        foreach ($receipt->lines->groupBy('inventory_uuid') as $uuid => $lines) {
            $row  = $rows->get($uuid);
            $free = $row ? (int) $row->quantity - (int) $row->reserved_quantity : 0;
            if ($free < $lines->sum('quantity')) {
                return "{$row?->product?->name}: {$lines->sum('quantity')} were received and {$free} are still free where they were put. Stock that was moved, reserved or used cannot be taken back; return or adjust it instead.";
            }
        }

        return null;
    }

    public static function reverse(Receipt $receipt, string $reason): Receipt
    {
        return DB::transaction(function () use ($receipt, $reason) {
            $receipt = Receipt::with('lines')->where('uuid', $receipt->uuid)->lockForUpdate()->firstOrFail();
            $order   = PurchaseOrder::where('uuid', $receipt->purchase_order_uuid)->lockForUpdate()->firstOrFail();
            if (trim($reason) === '') {
                throw new \RuntimeException('Say why the receipt is reversed.');
            }
            Inventory::whereIn('uuid', $receipt->lines->pluck('inventory_uuid'))->lockForUpdate()->get();
            if ($why = self::irreversible($receipt)) {
                throw new \RuntimeException($why);
            }
            if (in_array($order->status, ['closed', 'closed_short'], true)) {
                throw new \RuntimeException("{$order->order_number} is closed. Reopen it first.");
            }
            $products = $receipt->lines->groupBy(fn ($line) => $line->product_uuid . '|' . $line->variant_uuid);
            $before   = $products->map(fn ($lines) => AverageCost::now($lines[0]->product_uuid, $lines[0]->variant_uuid));
            foreach ($receipt->lines as $line) {
                $row  = Inventory::where('uuid', $line->inventory_uuid)->firstOrFail();
                $had  = (int) $row->quantity;
                $left = $had - (int) $line->quantity;
                // take the units out at what they came in at, so what stays keeps its own cost
                if ($left > 0 && $row->unit_cost !== null && $line->unit_cost !== null) {
                    $row->unit_cost = max(0, round(($had * (float) $row->unit_cost - $line->quantity * $line->unit_cost) / $left, 4));
                }
                $row->damaged = $line->state === 'damaged' ? max(0, (int) $row->damaged - (int) $line->quantity) : $row->damaged;
                StockControl::change($row, -(int) $line->quantity, 'received', ['source' => 'purchase_order_receipt_reversed', 'reference_type' => 'purchase_order', 'reference' => $order->public_id, 'reference_number' => $order->order_number, 'purchase_order_uuid' => $order->uuid, 'purchase_order_item_uuid' => $line->purchase_order_item_uuid, 'receipt' => $receipt->number, 'reason' => "{$receipt->number} reversed: {$reason}"]);
                $line->batch_uuid && Batch::where('uuid', $line->batch_uuid)->update(['quantity' => DB::raw('case when coalesce(quantity, 0) > ' . (int) $line->quantity . ' then quantity - ' . (int) $line->quantity . ' else 0 end')]);
            }
            foreach ($receipt->lines->groupBy('purchase_order_item_uuid') as $uuid => $lines) {
                $item                    = PurchaseOrderItem::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
                $item->quantity_received = max(0, (int) $item->quantity_received - (int) $lines->sum('quantity'));
                $item->meta              = array_merge((array) $item->meta, ['over_received' => max(0, (int) $item->quantity_received - (int) $item->quantity)]);
                $item->status            = $item->outstanding_quantity <= 0 ? 'received' : ((int) $item->quantity_received > 0 ? 'partial' : 'pending');
                $item->save();
            }
            foreach ($products as $key => $lines) {
                AverageCost::keep($lines[0]->product_uuid, $lines[0]->variant_uuid, $before[$key], ['type' => 'reversal', 'uuid' => $receipt->uuid, 'label' => "{$receipt->number} reversed", 'order' => $order->uuid, 'quantity' => -(int) $lines->sum('quantity'), 'unit_cost' => $lines->avg('unit_cost')]);
            }
            Discrepancy::where('receipt_uuid', $receipt->uuid)->whereIn('status', ['open', 'awaiting_bill', 'info', 'closed'])->get()->each(fn ($one) => $one->fill(['status' => 'closed', 'resolution' => 'receipt_reversed', 'resolved_at' => now(), 'resolved_by_uuid' => session('user')])->save());
            $receipt->fill(['status' => 'reversed', 'reversed_by_uuid' => session('user'), 'reversed_at' => now(), 'reverse_reason' => $reason])->save();
            $items         = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get();
            $order->status = $items->sum('quantity_received') > 0 ? ($items->every(fn ($item) => $item->outstanding_quantity <= 0) ? 'received' : 'partial') : ($order->confirmed_at ? 'confirmed' : 'sent');
            $order->save();
            $order->logAuditEvent(AuditEventType::PURCHASE_ORDER, 'Receipt reversed', 'receipt_reversed', $reason, ['receipt_number' => $receipt->number, 'units' => $receipt->units]);

            return $receipt->fresh(['lines']);
        });
    }

    /* ── Reading receipts ───────────────────────────────────────────────── */

    public static function row(Receipt $receipt, ?string $warehouseUuid = null): array
    {
        return [
            'uuid'          => $receipt->uuid, 'public_id' => $receipt->public_id, 'number' => $receipt->number, 'status' => $receipt->status, 'at' => ($receipt->posted_at ?? $receipt->started_at)?->toIso8601String(), 'by' => StockControl::person($receipt->posted_by_uuid ?: $receipt->started_by_uuid)['name'] ?? null, 'delivery_note' => $receipt->delivery_note,
            'arrived_at'    => $receipt->arrived_at?->toIso8601String(), 'dock' => $receipt->dock_uuid ? DB::table('pallet_warehouse_docks')->where('uuid', $receipt->dock_uuid)->value('dock_number') : null,
            'lines'         => (int) $receipt->line_count, 'units' => (int) $receipt->units, 'accepted' => (int) $receipt->accepted, 'quarantined' => (int) $receipt->quarantined, 'damaged' => (int) $receipt->damaged, 'value' => $receipt->value, 'currency' => $receipt->currency,
            'reversed_at'   => $receipt->reversed_at?->toIso8601String(), 'reversed_by' => StockControl::person($receipt->reversed_by_uuid)['name'] ?? null, 'reverse_reason' => $receipt->reverse_reason,
        ];
    }

    /** A receipt whole: each line it wrote, with the movement in the ledger. */
    public static function show(Receipt $receipt): array
    {
        $receipt->load(['lines.product', 'lines.location']);
        $moves = StockTransaction::whereIn('inventory_uuid', $receipt->lines->pluck('inventory_uuid'))->where('transaction_type', 'received')->where('meta->receipt', $receipt->number)->get(['uuid', 'public_id', 'inventory_uuid', 'quantity'])->groupBy('inventory_uuid');

        return self::row($receipt) + [
            'cannot_reverse' => $receipt->status === 'posted' ? self::irreversible($receipt) : null,
            'movements'      => $receipt->lines->map(fn ($line) => ['uuid' => $line->uuid, 'product' => $line->product?->name, 'product_id' => $line->product?->public_id, 'product_uuid' => $line->product_uuid, 'sku' => $line->product?->sku, 'lot' => $line->lot_number, 'serial' => $line->serial_number, 'expires' => $line->expiry_date_at?->format('Y-m-d'), 'location' => $line->location?->bin_number, 'quantity' => (int) $line->quantity, 'returned' => (int) $line->returned, 'state' => $line->state, 'unit_cost' => $line->unit_cost, 'value' => $line->unit_cost !== null ? round($line->unit_cost * $line->quantity) : null, 'movement' => $moves->get($line->inventory_uuid)?->first()?->public_id])->all(),
            'costs'          => CostHistory::with('product')->where('source_uuid', $receipt->uuid)->where('source_type', 'receipt')->orderBy('id')->get()->map(fn ($row) => ['name' => $row->product?->name, 'on_hand' => (int) $row->on_hand, 'before' => $row->average_before, 'in' => (int) $row->quantity, 'at' => $row->unit_cost, 'after' => $row->average_after])->all(),
        ];
    }
}
