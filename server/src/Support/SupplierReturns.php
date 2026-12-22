<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Discrepancy;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\ReceiptLine;
use Fleetbase\Pallet\Models\SupplierReturn;
use Fleetbase\Pallet\Models\SupplierReturnLine;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What was wrong with a delivery, and sending units back. Creating a return puts the units
 * aside in returns staging; shipping it takes them out of stock with a ledger row; the credit
 * settles it. A replacement asks for the units again on the order's line instead.
 */
class SupplierReturns
{
    public const SETTLE = ['credit_note', 'refund', 'replacement'];
    public const TYPES  = ['damaged', 'missing', 'over', 'shelf_life', 'wrong_item', 'quality', 'price'];
    /** Still to be settled one way or another. */
    public const OPEN = ['open', 'awaiting_bill', 'returning', 'returned'];

    /* ── Discrepancies ──────────────────────────────────────────────────── */

    public static function find(string $id, string $model = Discrepancy::class)
    {
        return $model::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    public static function discrepancies(PurchaseOrder $order): array
    {
        $rows     = Discrepancy::with('product')->where('purchase_order_uuid', $order->uuid)->orderBy('number')->get();
        $stock    = Inventory::with('binLocation')->whereIn('uuid', $rows->pluck('inventory_uuid')->filter())->get()->keyBy('uuid');
        $receipts = DB::table('pallet_receipts')->whereIn('uuid', $rows->pluck('receipt_uuid')->filter())->pluck('number', 'uuid');
        $returns  = SupplierReturn::whereIn('uuid', $rows->pluck('supplier_return_uuid')->filter())->get()->keyBy('uuid');
        $files    = DB::table('files')->whereIn('uuid', $rows->flatMap(fn ($row) => (array) data_get($row->meta, 'files')))->get()->keyBy('uuid');

        return [
            'rows'     => $rows->map(function ($row) use ($stock, $receipts, $returns, $files) {
                $held = $stock->get($row->inventory_uuid);

                return [
                    'uuid'        => $row->uuid, 'public_id' => $row->public_id, 'number' => (int) $row->number, 'type' => $row->type, 'product' => $row->product?->name, 'product_id' => $row->product?->public_id, 'product_uuid' => $row->product_uuid, 'item_uuid' => $row->purchase_order_item_uuid, 'quantity' => (int) $row->quantity, 'value' => $row->value, 'currency' => $row->currency,
                    'resolution'  => $row->resolution, 'status' => $row->status, 'is_open' => in_array($row->status, self::OPEN, true), 'reason' => $row->reason, 'note' => $row->note, 'billed' => data_get($row->meta, 'billed'), 'billed_price' => data_get($row->meta, 'billed_price'), 'price' => data_get($row->meta, 'price'),
                    'receipt'     => $receipts[$row->receipt_uuid] ?? null, 'location' => $held?->binLocation?->bin_number, 'in_stock' => $held ? (int) $held->quantity : 0, 'is_held' => $held?->status === StockControl::HELD, 'by' => StockControl::person($row->created_by_uuid)['name'] ?? null, 'at' => $row->created_at?->toIso8601String(),
                    'resolved_by' => StockControl::person($row->resolved_by_uuid)['name'] ?? null, 'resolved_at' => $row->resolved_at?->toIso8601String(), 'return' => ($back = $returns->get($row->supplier_return_uuid)) ? ['uuid' => $back->uuid, 'number' => $back->number, 'status' => $back->status] : null,
                    'photos'      => collect((array) data_get($row->meta, 'files'))->map(fn ($uuid) => $files->get($uuid))->filter()->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => \Fleetbase\Models\File::where('uuid', $file->uuid)->first()?->url])->values()->all(),
                ];
            })->all(),
            'returns'  => SupplierReturn::with(['lines.product', 'supplier'])->where('purchase_order_uuid', $order->uuid)->orderByDesc('id')->get()->map(fn ($row) => self::row($row))->all(),
            'supplier' => ['name' => $order->supplier?->name, 'id' => $order->supplier?->public_id, 'email' => $order->supplier?->email, 'damaged' => $order->supplier_uuid ? Discrepancy::where('company_uuid', $order->company_uuid)->where('supplier_uuid', $order->supplier_uuid)->where('type', 'damaged')->where('created_at', '>=', now()->subYear())->distinct()->count('receipt_uuid') : 0],
        ];
    }

    /** Write down something that was wrong and did not come from a receipt: a price on the bill, the wrong item. */
    public static function report(PurchaseOrder $order, array $data): Discrepancy
    {
        $item = $order->items->firstWhere('uuid', $data['item'] ?? null) ?? throw new \RuntimeException('Choose the line it is about.');
        $type = in_array($data['type'] ?? null, self::TYPES, true) ? $data['type'] : throw new \RuntimeException('Choose what is wrong.');
        $most = (int) $item->quantity_received;
        $many = max(0, (int) ($data['quantity'] ?? 0));
        if ($many < 1 || ($type !== 'missing' && $many > $most)) {
            throw new \RuntimeException($most ? "Enter between 1 and {$most} units." : 'Nothing of that line has been received yet.');
        }
        $cost  = Receiving::unitCost($item, $order) ?? 0;
        $bill  = $type === 'price' ? (is_numeric($data['billed_price'] ?? null) ? (float) $data['billed_price'] : throw new \RuntimeException('Enter the price on the bill.')) : null;
        $price = $bill !== null ? (float) $item->line_cost * (1 - (float) $item->discount / 100) : null;

        return Discrepancy::create([
            'company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'purchase_order_item_uuid' => $item->uuid, 'supplier_uuid' => $order->supplier_uuid, 'product_uuid' => $item->product_uuid, 'number' => (int) Discrepancy::withTrashed()->where('purchase_order_uuid', $order->uuid)->max('number') + 1,
            'type'         => $type, 'quantity' => $many, 'value' => round($bill !== null ? ($bill - $price) * $many : $cost * $many), 'currency' => $bill !== null ? ($order->currency ?: PalletSettings::currency()) : PalletSettings::currency(), 'status' => $bill !== null && $bill <= $price ? 'info' : 'open', 'resolution' => null, 'reason' => trim((string) ($data['reason'] ?? '')) ?: null, 'created_by_uuid' => session('user'),
            'meta'         => array_filter(['files' => array_values(array_filter((array) ($data['files'] ?? []))), 'billed_price' => $bill, 'price' => $price], fn ($value) => $value !== null && $value !== []),
        ]);
    }

    /**
     * Settle one without sending anything back: a credit while the stock stays, a write-off,
     * taken as it is, or closed (the bill agreed, the rest turned up).
     */
    public static function resolve(Discrepancy $one, string $how, ?string $note = null): Discrepancy
    {
        return DB::transaction(function () use ($one, $how, $note) {
            $one = Discrepancy::where('uuid', $one->uuid)->lockForUpdate()->firstOrFail();
            if (!in_array($one->status, ['open', 'awaiting_bill', 'info'], true)) {
                throw new \RuntimeException('That is settled already.');
            }
            $row = $one->inventory_uuid ? Inventory::with('product')->where('uuid', $one->inventory_uuid)->lockForUpdate()->first() : null;
            if ($how === 'write_off') {
                if (!$row || (int) $row->quantity < (int) $one->quantity) {
                    throw new \RuntimeException('The units are no longer where they were put, so they cannot be written off here. Adjust the stock instead.');
                }
                Receiving::writeOff($row->uuid, (int) $one->quantity, $one->reason, "Discrepancy #{$one->number}", (array) data_get($one->meta, 'files'));
            } elseif ($how === 'accept') {
                // fit for sale after all: the hold comes off where they are
                if ($row && $row->status === StockControl::HELD && (int) $row->quantity === (int) $one->quantity) {
                    $row->fill(['status' => 'active', 'damaged' => 0, 'meta' => array_diff_key((array) $row->meta, ['held_for' => 1])])->save();
                }
            } elseif (!in_array($how, ['credit', 'close'], true)) {
                throw new \RuntimeException('Choose how to settle it.');
            }
            $one->fill(['resolution' => ['write_off' => 'write_off', 'accept' => 'accepted', 'credit' => 'credit', 'close' => $one->resolution ?: 'closed'][$how], 'status' => $how === 'credit' ? 'awaiting_bill' : 'closed', 'note' => $note ?: $one->note, 'resolved_at' => now(), 'resolved_by_uuid' => session('user')])->save();
            if ($order = $one->purchaseOrder) {
                Purchasing::log($order, "Discrepancy #{$one->number} settled", 'discrepancy', ['type' => $one->type, 'resolution' => $one->resolution, 'units' => $one->quantity], $note);
            }

            return $one;
        });
    }

    /* ── Returns ────────────────────────────────────────────────────────── */

    public static function row(SupplierReturn $return): array
    {
        $isCredit = $return->settle_as !== 'replacement';

        return [
            'uuid'       => $return->uuid, 'public_id' => $return->public_id, 'number' => $return->number, 'status' => $return->status, 'supplier' => $return->supplier?->name, 'supplier_id' => $return->supplier?->public_id, 'order' => ($order = $return->purchaseOrder) ? ['uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number] : null,
            'rma_number' => $return->rma_number, 'ship_by' => $return->ship_by, 'pickup_at' => $return->pickup_at?->format('Y-m-d'), 'driver' => $return->driver, 'settle_as' => $return->settle_as, 'units' => (int) $return->units, 'value' => $return->value, 'tax' => $return->tax, 'tax_name' => $return->tax_name, 'currency' => $return->currency,
            'credit'     => $isCredit ? round((float) $return->value + (float) $return->tax) : null, 'credit_amount' => $return->credit_amount, 'credit_reference' => $return->credit_reference, 'credited_at' => $return->credited_at?->toIso8601String(),
            'created_at' => $return->created_at?->toIso8601String(), 'created_by' => StockControl::person($return->created_by_uuid)['name'] ?? null, 'shipped_at' => $return->shipped_at?->toIso8601String(), 'shipped_by' => StockControl::person($return->shipped_by_uuid)['name'] ?? null,
            'lines'      => $return->lines->map(fn ($line) => ['uuid' => $line->uuid, 'receipt_line' => $line->receipt_line_uuid, 'discrepancy' => $line->discrepancy_uuid, 'product' => $line->product?->name, 'product_id' => $line->product?->public_id, 'sku' => $line->product?->sku, 'from' => $line->from_location, 'lot' => $line->lot_number, 'reason' => $line->reason, 'quantity' => (int) $line->quantity, 'unit_cost' => $line->unit_cost, 'credit' => $isCredit ? round((float) $line->unit_cost * $line->quantity) : 0, 'movement' => $line->movement])->all(),
        ];
    }

    /** What can go back on an order: every received line with units still where they were put. */
    public static function returnable(PurchaseOrder $order): array
    {
        $lines = ReceiptLine::with(['product', 'receipt'])->where('purchase_order_uuid', $order->uuid)->whereHas('receipt', fn ($query) => $query->where('status', 'posted'))->get();
        $stock = Inventory::with('binLocation')->whereIn('uuid', $lines->pluck('inventory_uuid'))->get()->keyBy('uuid');
        $issue = Discrepancy::where('purchase_order_uuid', $order->uuid)->whereIn('status', ['open'])->get()->keyBy('receipt_line_uuid');
        $tax   = $order->items->first(fn ($item) => (float) $item->tax_rate > 0);

        return [
            'number'    => Receiving::nextNumber('RTS-', 'pallet_supplier_returns'), 'currency' => PalletSettings::currency(), 'tax' => $tax ? ['name' => $tax->tax_name, 'rate' => (float) $tax->tax_rate] : null,
            'warehouse' => ($house = $order->warehouse) ? ['uuid' => $house->uuid, 'name' => $house->name, 'returns' => StockControl::bin(Warehouses::defaultLocation($house, 'returns'))] : null,
            'lines'     => $lines->map(function ($line) use ($stock, $issue) {
                $row  = $stock->get($line->inventory_uuid);
                $free = $row ? max(0, (int) $row->quantity - (int) $row->reserved_quantity) : 0;
                $one  = $issue->get($line->uuid);

                return ['receipt_line' => $line->uuid, 'receipt' => $line->receipt?->number, 'product' => $line->product?->name, 'product_id' => $line->product?->public_id, 'sku' => $line->product?->sku, 'lot' => $line->lot_number, 'serial' => $line->serial_number, 'location' => $row?->binLocation?->bin_number, 'state' => $line->state, 'received' => (int) $line->quantity, 'most' => max(0, min($free, (int) $line->quantity - (int) $line->returned)), 'unit_cost' => $line->unit_cost, 'discrepancy' => $one ? ['uuid' => $one->uuid, 'number' => (int) $one->number, 'type' => $one->type, 'reason' => $one->reason, 'quantity' => (int) $one->quantity] : null];
            })->filter(fn ($line) => $line['most'] > 0)->values()->all(),
        ];
    }

    /**
     * Keep a return, and with `post` put its units aside.
     *
     * @param array{rma_number?: ?string, ship_by?: ?string, pickup_at?: ?string, settle_as?: string, lines: array<int, array{receipt_line: string, quantity: int, reason: ?string}>} $data
     */
    public static function save(PurchaseOrder $order, array $data, bool $post, ?SupplierReturn $return = null): SupplierReturn
    {
        return DB::transaction(function () use ($order, $data, $post, $return) {
            if ($return && $return->status !== 'draft') {
                throw new \RuntimeException("{$return->number} is already on its way.");
            }
            $can = collect(self::returnable($order)['lines'])->keyBy('receipt_line');
            $tax = $order->items->first(fn ($item) => (float) $item->tax_rate > 0);
            $return ??= new SupplierReturn(['company_uuid' => $order->company_uuid, 'supplier_uuid' => $order->supplier_uuid, 'purchase_order_uuid' => $order->uuid, 'warehouse_uuid' => $order->warehouse_uuid, 'number' => Receiving::nextNumber('RTS-', 'pallet_supplier_returns'), 'status' => 'draft', 'created_by_uuid' => session('user')]);
            $return->fill(['rma_number' => trim((string) ($data['rma_number'] ?? '')) ?: null, 'ship_by' => trim((string) ($data['ship_by'] ?? '')) ?: null, 'pickup_at' => ($data['pickup_at'] ?? null) ? Carbon::parse($data['pickup_at']) : null, 'settle_as' => in_array($data['settle_as'] ?? null, self::SETTLE, true) ? $data['settle_as'] : 'credit_note', 'currency' => PalletSettings::currency()])->save();
            SupplierReturnLine::where('supplier_return_uuid', $return->uuid)->get()->each->delete();
            $value = $units = 0;
            foreach ((array) ($data['lines'] ?? []) as $line) {
                $many = max(0, (int) ($line['quantity'] ?? 0));
                if (!$many) {
                    continue;
                }
                $from = $can->get($line['receipt_line'] ?? null) ?? throw new \RuntimeException('A line on this return is no longer in stock where it was received.');
                if ($many > $from['most']) {
                    throw new \RuntimeException("{$from['product']}: {$from['most']} can go back, not {$many}.");
                }
                if ($post && !trim((string) ($line['reason'] ?? ''))) {
                    throw new \RuntimeException("{$from['product']}: choose why it goes back.");
                }
                $source = ReceiptLine::where('uuid', $from['receipt_line'])->firstOrFail();
                SupplierReturnLine::create(['company_uuid' => $order->company_uuid, 'supplier_return_uuid' => $return->uuid, 'receipt_line_uuid' => $source->uuid, 'purchase_order_item_uuid' => $source->purchase_order_item_uuid, 'discrepancy_uuid' => data_get($from, 'discrepancy.uuid'), 'product_uuid' => $source->product_uuid, 'variant_uuid' => $source->variant_uuid, 'from_inventory_uuid' => $source->inventory_uuid, 'from_location' => $from['location'], 'lot_number' => $source->lot_number ?: $source->serial_number, 'reason' => $line['reason'] ?? null, 'quantity' => $many, 'unit_cost' => $source->unit_cost]);
                $units += $many;
                $value += $many * (float) $source->unit_cost;
            }
            if ($post && !$units) {
                throw new \RuntimeException('Say how many units go back.');
            }
            if ($post && !$return->rma_number) {
                throw new \RuntimeException('Their return authorisation (RMA) number is needed.');
            }
            $return->fill(['units' => $units, 'value' => round($value), 'tax_name' => $tax?->tax_name, 'tax' => $return->settle_as === 'replacement' ? 0 : round($value * (float) $tax?->tax_rate / 100)])->save();
            $post && self::setAside($return->fresh(['lines']), $order);

            return $return->fresh(['lines.product', 'supplier']);
        });
    }

    /** Units move to returns staging, held, until they are picked up. */
    private static function setAside(SupplierReturn $return, PurchaseOrder $order): void
    {
        $house = Warehouse::where('uuid', $return->warehouse_uuid)->first();
        $bin   = $house ? Warehouses::defaultLocation($house, 'returns') : null;
        foreach ($return->lines as $line) {
            $from = Inventory::with('binLocation')->where('uuid', $line->from_inventory_uuid)->lockForUpdate()->firstOrFail();
            $to   = $bin ?? $from->binLocation;
            $ref  = ['pair_uuid' => (string) \Illuminate\Support\Str::uuid(), 'reason' => "Return {$return->number}", 'reference_type' => 'supplier_return', 'reference' => $order->public_id, 'reference_number' => $return->number, 'from_location' => $from->binLocation?->bin_number, 'to_location' => $to?->bin_number];
            StockControl::change($from, -(int) $line->quantity, 'moved', $ref);
            $from->damaged = max(0, (int) $from->damaged - (int) $line->quantity);
            $from->save();
            $held = Inventory::create(['company_uuid' => $from->company_uuid, 'created_by_uuid' => session('user'), 'supplier_uuid' => $from->supplier_uuid, 'product_uuid' => $from->product_uuid, 'variant_uuid' => $from->variant_uuid, 'batch_uuid' => $from->batch_uuid, 'lot_number' => $from->lot_number, 'serial_number' => $from->serial_number, 'expiry_date_at' => $from->expiry_date_at, 'warehouse_uuid' => $from->warehouse_uuid, 'bin_location_uuid' => $to?->uuid, 'zone_uuid' => $to?->zone_uuid ?? $from->zone_uuid, 'quantity' => 0, 'available_quantity' => 0, 'reserved_quantity' => 0, 'unit_cost' => $from->unit_cost, 'received_at' => $from->received_at, 'status' => StockControl::HELD, 'meta' => ['held_for' => 'return', 'supplier_return' => $return->number]]);
            StockControl::change($held, (int) $line->quantity, 'moved', $ref);
            $line->fill(['inventory_uuid' => $held->uuid])->save();
            ReceiptLine::where('uuid', $line->receipt_line_uuid)->increment('returned', (int) $line->quantity);
            $line->discrepancy_uuid && Discrepancy::where('uuid', $line->discrepancy_uuid)->first()?->fill(['status' => 'returning', 'resolution' => 'return', 'supplier_return_uuid' => $return->uuid])->save();
        }
        $return->fill(['status' => 'awaiting_pickup'])->save();
        Purchasing::log($order, "Return {$return->number} created", 'supplier_return', ['return' => $return->number, 'units' => $return->units, 'rma' => $return->rma_number]);
    }

    /** It left: the units go out of stock, and a replacement puts them back on the order. */
    public static function ship(SupplierReturn $return, array $data = []): SupplierReturn
    {
        return DB::transaction(function () use ($return, $data) {
            $return = SupplierReturn::with('lines')->where('uuid', $return->uuid)->lockForUpdate()->firstOrFail();
            if ($return->status !== 'awaiting_pickup') {
                throw new \RuntimeException("{$return->number} is not waiting for pickup.");
            }
            $order = PurchaseOrder::where('uuid', $return->purchase_order_uuid)->lockForUpdate()->firstOrFail();
            foreach ($return->lines as $line) {
                $row    = Inventory::where('uuid', $line->inventory_uuid)->lockForUpdate()->firstOrFail();
                $before = AverageCost::now($row->product_uuid, $row->variant_uuid);
                StockControl::change($row, -(int) $line->quantity, 'returned_to_supplier', ['reason' => "Returned to {$return->supplier?->name}", 'reference_type' => 'supplier_return', 'reference' => $order->public_id, 'reference_number' => $return->number, 'purchase_order_uuid' => $order->uuid]);
                $line->fill(['movement' => $row->transactions()->where('transaction_type', 'returned_to_supplier')->latest('id')->value('public_id')])->save();
                $row->batch_uuid && Batch::where('uuid', $row->batch_uuid)->update(['quantity' => DB::raw('case when coalesce(quantity, 0) > ' . (int) $line->quantity . ' then quantity - ' . (int) $line->quantity . ' else 0 end')]);
                AverageCost::keep($row->product_uuid, $row->variant_uuid, $before, ['type' => 'return', 'uuid' => $return->uuid, 'label' => $return->number, 'order' => $order->uuid, 'quantity' => -(int) $line->quantity, 'unit_cost' => $line->unit_cost]);
                if ($return->settle_as === 'replacement' && ($item = PurchaseOrderItem::where('uuid', $line->purchase_order_item_uuid)->lockForUpdate()->first())) {
                    $item->quantity_received = max(0, (int) $item->quantity_received - (int) $line->quantity);
                    $item->status            = $item->outstanding_quantity > 0 ? 'partial' : 'received';
                    $item->save();
                }
                $line->discrepancy_uuid && Discrepancy::where('uuid', $line->discrepancy_uuid)->first()?->fill($return->settle_as === 'replacement' ? ['status' => 'closed', 'resolution' => 'replacement', 'resolved_at' => now(), 'resolved_by_uuid' => session('user')] : ['status' => 'returned'])->save();
            }
            if ($return->settle_as === 'replacement' && in_array($order->status, ['received', 'closed', 'closed_short'], true)) {
                $order->fill(['status' => 'partial'])->save();
            }
            $return->fill(['status' => $return->settle_as === 'replacement' ? 'credited' : 'shipped', 'shipped_at' => ($data['shipped_at'] ?? null) ? Carbon::parse($data['shipped_at']) : now(), 'shipped_by_uuid' => session('user'), 'driver' => trim((string) ($data['driver'] ?? '')) ?: $return->driver])->save();
            Purchasing::log($order, "Return {$return->number} shipped", 'supplier_return', ['return' => $return->number, 'units' => $return->units]);

            return $return->fresh(['lines.product', 'supplier']);
        });
    }

    public static function credit(SupplierReturn $return, array $data): SupplierReturn
    {
        return DB::transaction(function () use ($return, $data) {
            $return = SupplierReturn::with('lines')->where('uuid', $return->uuid)->lockForUpdate()->firstOrFail();
            if ($return->status !== 'shipped') {
                throw new \RuntimeException($return->status === 'credited' ? "{$return->number} is already credited." : "{$return->number} has not left yet.");
            }
            $reference = trim((string) ($data['reference'] ?? ''));
            if ($reference === '' || !is_numeric($data['amount'] ?? null) || (float) $data['amount'] <= 0) {
                throw new \RuntimeException('The credit note’s number and amount are needed.');
            }
            $return->fill(['status' => 'credited', 'credit_amount' => (float) $data['amount'], 'credit_reference' => $reference, 'credited_at' => ($data['date'] ?? null) ? Carbon::parse($data['date']) : now()])->save();
            Discrepancy::where('supplier_return_uuid', $return->uuid)->get()->each(fn ($one) => $one->fill(['status' => 'closed', 'resolved_at' => now(), 'resolved_by_uuid' => session('user')])->save());
            $return->purchaseOrder && Purchasing::log($return->purchaseOrder, "Return {$return->number} credited", 'supplier_return', ['return' => $return->number, 'reference' => $reference, 'amount' => $return->credit_amount]);

            return $return->fresh(['lines.product', 'supplier']);
        });
    }

    /** Not going back after all: the units go back where they came from, as they were held. */
    public static function cancel(SupplierReturn $return): SupplierReturn
    {
        return DB::transaction(function () use ($return) {
            $return = SupplierReturn::with('lines')->where('uuid', $return->uuid)->lockForUpdate()->firstOrFail();
            if (!in_array($return->status, ['draft', 'awaiting_pickup'], true)) {
                throw new \RuntimeException("{$return->number} has left, so it cannot be cancelled.");
            }
            foreach ($return->status === 'draft' ? [] : $return->lines as $line) {
                $held = Inventory::where('uuid', $line->inventory_uuid)->lockForUpdate()->firstOrFail();
                $from = Inventory::withTrashed()->with('binLocation')->where('uuid', $line->from_inventory_uuid)->lockForUpdate()->firstOrFail();
                $from->trashed() && $from->restore();
                $ref  = ['pair_uuid' => (string) \Illuminate\Support\Str::uuid(), 'reason' => "Return {$return->number} cancelled", 'reference_type' => 'supplier_return', 'reference_number' => $return->number];
                StockControl::change($held, -(int) $line->quantity, 'moved', $ref);
                StockControl::change($from, (int) $line->quantity, 'moved', $ref);
                if (data_get($from->meta, 'held_for') === 'damaged') {
                    $from->damaged = (int) $from->damaged + (int) $line->quantity;
                    $from->save();
                }
                ReceiptLine::where('uuid', $line->receipt_line_uuid)->decrement('returned', (int) $line->quantity);
                $line->discrepancy_uuid && Discrepancy::where('uuid', $line->discrepancy_uuid)->first()?->fill(['status' => 'open', 'supplier_return_uuid' => null])->save();
            }
            $return->fill(['status' => 'cancelled'])->save();
            $return->purchaseOrder && Purchasing::log($return->purchaseOrder, "Return {$return->number} cancelled", 'supplier_return', ['return' => $return->number]);

            return $return->fresh(['lines.product', 'supplier']);
        });
    }
}
