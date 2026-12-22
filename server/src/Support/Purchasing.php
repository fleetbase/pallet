<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\PurchaseRevision;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writing a purchase order: its numbers, what it comes to, saving a draft, and making a
 * revision of one the supplier already has. Approval is in PurchaseApprovals, sending in
 * PurchaseMail, reading in PurchaseDocument.
 */
class Purchasing
{
    /** What the supplier has to bring in: sent, or taken as sent before statuses said more. */
    public const WITH_SUPPLIER = ['sent', 'confirmed', 'partial', 'partially_received', 'ordered'];
    public const DONE          = ['received', 'closed', 'closed_short', 'cancelled'];

    /** The header fields a revision compares, in the order they are read. */
    public const HEADER = ['supplier', 'warehouse', 'expected_at', 'currency', 'payment_terms', 'incoterms', 'ship_via', 'supplier_quote', 'buyer', 'contact', 'supplier_note'];

    /** True while an order is written as a whole, so its lines do not each add it up again. */
    public static bool $isSaving = false;

    /* ── Reading one ────────────────────────────────────────────────────── */

    public static function query()
    {
        return PurchaseOrder::query()->where('pallet_purchase_orders.company_uuid', session('company'));
    }

    public static function find(?string $id): PurchaseOrder
    {
        return self::query()->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('order_number', $id))->firstOrFail();
    }

    /** The status as the screens read it: orders made before drafts existed are drafts without lines, and sent with them. */
    public static function stage(PurchaseOrder $order, ?int $lines = null): string
    {
        return match ($order->status) {
            null, '', 'pending'  => ($lines ?? $order->items->count()) > 0 ? 'sent' : 'draft',
            'ordered'            => 'sent',
            'partially_received' => 'partial',
            default              => $order->status,
        };
    }

    /** Whether the supplier has some version of it. */
    public static function isWithSupplier(PurchaseOrder $order): bool
    {
        return in_array(self::stage($order), ['sent', 'confirmed', 'partial'], true);
    }

    /* ── Figures ────────────────────────────────────────────────────────── */

    /**
     * What lines and charges come to, in minor units. A discount is a percentage of the line,
     * tax is added per rate on what is left, charges carry no tax.
     *
     * @param iterable<array<string, mixed>> $lines   quantity, unit_cost, discount, tax_rate, tax_name
     * @param iterable<array<string, mixed>> $charges label, amount
     */
    public static function totals(iterable $lines, iterable $charges = []): array
    {
        $gross = $net = $units = 0;
        $taxes = [];
        foreach ($lines as $line) {
            $whole = round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_cost', 0));
            $kept  = self::net($line);
            $gross += $whole;
            $net += $kept;
            $units += (int) data_get($line, 'quantity', 0);
            $rate   = (float) data_get($line, 'tax_rate', 0);
            if ($rate > 0) {
                $name         = data_get($line, 'tax_name') ?: "Tax {$rate}%";
                $taxes[$name] = ['name' => $name, 'rate' => $rate, 'base' => ($taxes[$name]['base'] ?? 0) + $kept];
            }
        }
        $taxes   = array_map(fn ($tax) => $tax + ['amount' => (int) round($tax['base'] * $tax['rate'] / 100)], array_values($taxes));
        $charges = collect($charges)->map(fn ($charge) => ['label' => (string) data_get($charge, 'label'), 'amount' => (int) round((float) data_get($charge, 'amount', 0))])->filter(fn ($charge) => $charge['label'] !== '' || $charge['amount'] !== 0)->values()->all();
        $tax     = array_sum(array_column($taxes, 'amount'));

        return ['units' => $units, 'lines' => (int) $gross, 'discounts' => (int) ($gross - $net), 'net' => (int) $net, 'taxes' => $taxes, 'tax' => $tax, 'charges' => $charges, 'total' => (int) ($net + $tax + array_sum(array_column($charges, 'amount')))];
    }

    /** One line after its discount, in minor units. */
    public static function net(mixed $line): int
    {
        return (int) round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_cost', 0) * (1 - min(100, max(0, (float) data_get($line, 'discount', 0))) / 100));
    }

    /** A saved line as the figures read it: old lines keep their cost in unit_price. */
    public static function line(PurchaseOrderItem $item): array
    {
        return ['uuid' => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'name' => $item->product?->name ?? $item->sku ?? 'A line', 'sku' => $item->variant?->sku ?? $item->product?->sku ?? $item->sku, 'supplier_sku' => $item->supplier_sku, 'quantity' => (int) $item->quantity, 'unit_cost' => $item->line_cost, 'discount' => (float) $item->discount, 'tax_name' => $item->tax_name, 'tax_rate' => (float) $item->tax_rate];
    }

    public static function totalsOf(PurchaseOrder $order): array
    {
        return self::totals($order->items->map(fn ($item) => self::line($item)), (array) $order->charges);
    }

    /** Adds an order up again after something other than the order form changed a line. */
    public static function retotal(?string $orderUuid): void
    {
        if (self::$isSaving || !$orderUuid || !($order = PurchaseOrder::where('uuid', $orderUuid)->first())) {
            return;
        }
        PurchaseOrder::whereKey($order->getKey())->toBase()->update(['total' => self::totalsOf($order)['total']]);
    }

    /* ── Numbers ────────────────────────────────────────────────────────── */

    /** The next number by the pattern in the settings; asked for inside the transaction that uses it. */
    public static function nextNumber(?Carbon $at = null): string
    {
        $pattern = (string) (PalletSettings::get('numbers.purchase_order') ?: 'PO-{yy}{mm}-{seq:4}');
        $at      = $at ?? now();
        $text    = strtr($pattern, ['{yyyy}' => $at->format('Y'), '{yy}' => $at->format('y'), '{mm}' => $at->format('m'), '{dd}' => $at->format('d')]);
        if (!preg_match('/\{seq(?::(\d+))?\}/', $text, $found)) {
            return $text . '-' . strtoupper(Str::random(6));
        }
        [$before, $after] = explode($found[0], $text, 2);
        $last             = PurchaseOrder::withTrashed()->where('company_uuid', session('company'))->where('order_number', 'like', addcslashes($before, '%_\\') . '%')->lockForUpdate()->pluck('order_number')
            ->map(fn ($number) => preg_match('/^' . preg_quote($before, '/') . '(\d+)' . preg_quote($after, '/') . '$/', $number, $part) ? (int) $part[1] : 0)->max() ?? 0;

        return $before . str_pad((string) ($last + 1), (int) ($found[1] ?? 1), '0', STR_PAD_LEFT) . $after;
    }

    /* ── A draft ────────────────────────────────────────────────────────── */

    /**
     * Write a draft, new or again. The whole order is sent each time: a line that is not in
     * `lines` is gone.
     *
     * @param array<string, mixed> $data
     */
    public static function save(?PurchaseOrder $order, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $isNew = !$order;
            if ($order) {
                $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
                $stage = self::stage($order);
                if (!in_array($stage, ['draft', 'approved'], true)) {
                    throw new \RuntimeException($stage === 'awaiting_approval' ? "{$order->order_number} is waiting for approval. Withdraw it to change it." : "{$order->order_number} has been sent, so a change makes a revision.");
                }
                self::refuseStale($order, $data);
            }
            $before = $isNew ? null : self::snapshot($order);
            $order ??= new PurchaseOrder(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'status' => 'draft', 'revision' => 1]);
            $order->fill(self::header($data, $order));
            if ($isNew) {
                $order->source       = in_array(data_get($data, 'source'), ['low_stock', 'sales_order', 'duplicate'], true) ? $data['source'] : 'manual';
                $order->order_number = self::nextNumber();
                $order->currency ??= strtoupper((string) data_get(Supplier::where('uuid', $order->supplier_uuid)->first()?->meta, 'terms.currency')) ?: PalletSettings::currency();
            }
            if ($order->status === 'pending') {
                $order->status = 'draft';
            }
            self::write($order, $data);

            $after = self::snapshot($order);
            if ($isNew) {
                self::log($order, 'Created', 'created', ['lines' => count($after['lines']), 'source' => $order->source]);
            } elseif ($changes = self::changes($before, $after)) {
                self::log($order, 'Changed', 'changed', ['changes' => $changes]);
                if ($order->status === 'approved' && self::needsApprovalAgain($before['totals']['total'], $after['totals']['total'])) {
                    self::backToDraft($order);
                }
            }

            return $order->fresh();
        });
    }

    /** Somebody else saved it since this copy was read. */
    private static function refuseStale(PurchaseOrder $order, array $data): void
    {
        $read = data_get($data, 'read_at');
        if ($read && $order->updated_at && $order->updated_at->gt(Carbon::parse($read)->addSecond())) {
            throw new StaleOrder("{$order->order_number} changed while you were editing it.");
        }
    }

    /** The header as it is stored, with what it names checked. Only fields that were sent are touched. */
    private static function header(array $data, PurchaseOrder $order): array
    {
        $set = [];
        if (Arr::exists($data, 'supplier_uuid')) {
            $set['supplier_uuid'] = self::supplier($data['supplier_uuid'])?->uuid;
        }
        if (Arr::exists($data, 'warehouse_uuid')) {
            $set['warehouse_uuid'] = $data['warehouse_uuid'] ? Warehouses::find($data['warehouse_uuid'])->uuid : null;
        }
        foreach (['payment_terms', 'incoterms', 'ship_via', 'supplier_quote', 'supplier_note', 'internal_note'] as $field) {
            if (Arr::exists($data, $field)) {
                $set[$field] = trim((string) $data[$field]) ?: null;
            }
        }
        foreach (['expected_at' => 'expected_delivery_at', 'order_date' => 'order_created_at'] as $from => $to) {
            if (Arr::exists($data, $from)) {
                $set[$to] = $data[$from] ? Carbon::parse($data[$from]) : ($to === 'order_created_at' ? now() : null);
            }
        }
        if (Arr::exists($data, 'currency')) {
            $set['currency'] = $data['currency'] ? strtoupper(substr((string) $data['currency'], 0, 3)) : null;
        }
        if (Arr::exists($data, 'buyer_uuid') || !$order->exists) {
            $buyer                   = data_get($data, 'buyer_uuid') ?: session('user');
            $set['assigned_to_uuid'] = $buyer && ($buyer === session('user') || StockControl::staff()->contains('uuid', $buyer)) ? $buyer : null;
        }
        if (Arr::exists($data, 'contact')) {
            $set['contact'] = array_filter(Arr::only((array) $data['contact'], ['name', 'email', 'phone', 'role'])) ?: null;
        }
        if (Arr::exists($data, 'receive_into_uuid')) {
            $at                       = $set['warehouse_uuid'] ?? $order->warehouse_uuid;
            $set['receive_into_uuid'] = $data['receive_into_uuid'] && $at ? BinLocation::where('warehouse_uuid', $at)->where('uuid', $data['receive_into_uuid'])->value('uuid') : null;
        }
        if (Arr::exists($data, 'charges')) {
            $set['charges'] = self::totals([], (array) $data['charges'])['charges'];
        }

        return $set;
    }

    public static function supplier(?string $id): ?Supplier
    {
        if (!$id) {
            return null;
        }
        $supplier = Supplier::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->first();

        return $supplier ?? throw new \RuntimeException('Selected supplier could not be found.');
    }

    public static function isOnHold(?Supplier $supplier): bool
    {
        return $supplier && in_array($supplier->status, ['on_hold', 'on-hold', 'blocked'], true);
    }

    /** Writes the header, then the lines in the order they were sent, then the total. */
    private static function write(PurchaseOrder $order, array $data): void
    {
        self::$isSaving = true;
        try {
            $order->save();
            if (Arr::exists($data, 'lines')) {
                $kept  = [];
                $items = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get()->keyBy('uuid');
                $known = Product::without(['category', 'supplier', 'variants', 'files', 'photo'])->where('company_uuid', session('company'))->whereIn('uuid', array_filter(array_column((array) $data['lines'], 'product_uuid')))->get()->keyBy('uuid');
                foreach (array_values((array) $data['lines']) as $at => $line) {
                    $product = $known[data_get($line, 'product_uuid')] ?? throw new \RuntimeException('A product on this order could not be found.');
                    $item    = $items[data_get($line, 'uuid')] ?? new PurchaseOrderItem(['company_uuid' => $order->company_uuid, 'created_by_uuid' => session('user'), 'purchase_order_uuid' => $order->uuid, 'quantity_received' => 0, 'status' => 'pending']);
                    $units   = max(0, (int) data_get($line, 'quantity'));
                    if ($units < (int) $item->quantity_received) {
                        throw new \RuntimeException("{$product->name}: {$item->quantity_received} are already received, so it cannot go below that.");
                    }
                    $cost = data_get($line, 'unit_cost');
                    $cost = $cost === null || $cost === '' ? null : max(0, (float) $cost);
                    $item->fill([
                        'product_uuid' => $product->uuid, 'variant_uuid' => data_get($line, 'variant_uuid') ?: null, 'warehouse_uuid' => $order->warehouse_uuid, 'currency' => $order->currency,
                        'sku'          => $product->sku, 'supplier_sku' => trim((string) data_get($line, 'supplier_sku')) ?: null, 'unit_of_measure' => $product->uom,
                        'quantity'     => $units, 'unit_cost' => $cost, 'unit_price' => $cost ?? 0, 'discount' => min(100, max(0, (float) data_get($line, 'discount', 0))),
                        'tax_name'     => data_get($line, 'tax_name') ?: null, 'tax_rate' => max(0, (float) data_get($line, 'tax_rate', 0)), 'position' => $at,
                    ]);
                    if ($from = data_get($line, 'for_sales_order')) {
                        $item->meta = array_merge((array) $item->meta, ['for_sales_order' => $from]);
                    }
                    if ($item->exists && $item->isDirty('quantity') && (int) $item->quantity_received > 0) {
                        $item->status = $item->quantity_received >= $units ? 'received' : 'partial';
                    }
                    $item->total_price = self::net($line);
                    $item->save();
                    $kept[] = $item->uuid;
                }
                foreach ($items->whereNotIn('uuid', $kept) as $gone) {
                    if ((int) $gone->quantity_received > 0) {
                        throw new \RuntimeException("{$gone->product?->name}: {$gone->quantity_received} are already received, so the line stays.");
                    }
                    $gone->delete();
                }
            }
            $order->unsetRelations();
            $order->total = self::totalsOf($order)['total'];
            $order->save();
        } finally {
            self::$isSaving = false;
        }
    }

    /* ── Revisions ──────────────────────────────────────────────────────── */

    /** An order as a revision keeps it. */
    public static function snapshot(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'supplier', 'warehouse']);

        return [
            'supplier_uuid' => $order->supplier_uuid, 'supplier' => $order->supplier?->name, 'warehouse_uuid' => $order->warehouse_uuid, 'warehouse' => $order->warehouse?->name,
            'expected_at'   => $order->expected_delivery_at?->format('Y-m-d'), 'order_date' => $order->order_created_at ? Carbon::parse($order->order_created_at)->format('Y-m-d') : null,
            'currency'      => $order->currency, 'payment_terms' => $order->payment_terms, 'incoterms' => $order->incoterms, 'ship_via' => $order->ship_via, 'supplier_quote' => $order->supplier_quote,
            'buyer_uuid'    => $order->assigned_to_uuid, 'buyer' => StockControl::person($order->assigned_to_uuid)['name'] ?? null, 'contact' => $order->contact, 'receive_into_uuid' => $order->receive_into_uuid,
            'supplier_note' => $order->supplier_note, 'internal_note' => $order->internal_note, 'charges' => (array) $order->charges,
            'lines'         => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn ($item) => self::line($item))->values()->all(),
            'totals'        => self::totalsOf($order),
        ];
    }

    /**
     * What one version changed against another, in the order the review reads it. `value` is the
     * change in what is paid, in minor units.
     *
     * @return array<int, array{line: ?string, field: string, from: mixed, to: mixed, value: int}>
     */
    public static function changes(array $before, array $after): array
    {
        $rows  = [];
        $same  = fn ($line) => $line['uuid'] ?? $line['product_uuid'] . ':' . ($line['variant_uuid'] ?? '');
        $old   = collect($before['lines'] ?? [])->keyBy($same);
        $new   = collect($after['lines'] ?? [])->keyBy($same);
        $whole = fn ($line) => ['quantity' => $line['quantity'], 'unit_cost' => $line['unit_cost']];
        foreach ($new as $key => $line) {
            $was = $old[$key] ?? null;
            if (!$was) {
                continue;
            }
            $step = $was;
            foreach (['quantity', 'unit_cost', 'discount', 'tax_name', 'supplier_sku'] as $field) {
                if (self::differs($was[$field] ?? null, $line[$field] ?? null)) {
                    $next   = array_merge($step, [$field => $line[$field] ?? null]);
                    $rows[] = ['line' => $line['name'], 'product_uuid' => $line['product_uuid'], 'field' => $field, 'from' => $was[$field] ?? null, 'to' => $line[$field] ?? null, 'value' => self::net($next) - self::net($step)];
                    $step   = $next;
                }
            }
        }
        foreach ($old->diffKeys($new) as $line) {
            $rows[] = ['line' => $line['name'], 'product_uuid' => $line['product_uuid'], 'field' => 'removed', 'from' => $whole($line), 'to' => null, 'value' => -1 * self::net($line)];
        }
        foreach ($new->diffKeys($old) as $line) {
            $rows[] = ['line' => $line['name'], 'product_uuid' => $line['product_uuid'], 'field' => 'added', 'from' => null, 'to' => $whole($line), 'value' => self::net($line)];
        }
        foreach (self::HEADER as $field) {
            [$from, $to] = [$before[$field] ?? null, $after[$field] ?? null];
            if ($field === 'contact') {
                [$from, $to] = [data_get($from, 'name') ?? data_get($from, 'email'), data_get($to, 'name') ?? data_get($to, 'email')];
            }
            if (self::differs($from, $to)) {
                $rows[] = ['line' => null, 'field' => $field, 'from' => $from, 'to' => $to, 'value' => 0];
            }
        }
        $charge = fn ($side) => collect($side['charges'] ?? [])->groupBy('label')->map(fn ($rows) => (int) $rows->sum('amount'));
        $was    = $charge($before);
        $now    = $charge($after);
        foreach ($was->keys()->merge($now->keys())->unique() as $label) {
            if (($was[$label] ?? 0) !== ($now[$label] ?? 0)) {
                $rows[] = ['line' => null, 'field' => 'charge', 'label' => $label, 'from' => $was[$label] ?? null, 'to' => $now[$label] ?? null, 'value' => ($now[$label] ?? 0) - ($was[$label] ?? 0)];
            }
        }

        return $rows;
    }

    private static function differs(mixed $from, mixed $to): bool
    {
        return is_numeric($from) && is_numeric($to) ? abs((float) $from - (float) $to) > 0.00005 : (string) ($from ?? '') !== (string) ($to ?? '') && !(in_array($from, [null, '', 0, 0.0], true) && in_array($to, [null, '', 0, 0.0], true));
    }

    /** Whether a higher total needs the approvers again. Lower ones keep the approval. */
    public static function needsApprovalAgain(float $before, float $after): bool
    {
        return $after > $before && ($before <= 0 || ($after - $before) / $before * 100 > (float) PalletSettings::get('purchasing.approval.again_over', 5));
    }

    /** The first version, written down the first time something is compared with it. */
    public static function keepFirst(PurchaseOrder $order): PurchaseRevision
    {
        $number = max(1, (int) $order->revision);
        $kept   = PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $number)->first();
        if ($kept) {
            return $kept;
        }
        $snapshot = self::snapshot($order);
        $approved = PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'approved')->latest('id')->first();

        return PurchaseRevision::create([
            'company_uuid' => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'revision' => $number, 'status' => $order->confirmed_at ? 'confirmed' : (self::isWithSupplier($order) ? 'sent' : 'saved'),
            'snapshot'     => $snapshot, 'total' => $snapshot['totals']['total'], 'created_by_uuid' => $order->created_by_uuid, 'approved_by_uuid' => $approved?->decided_by_uuid, 'approved_at' => $order->approved_at,
            'sent_at'      => $order->sent_at, 'confirmed_at' => $order->confirmed_at, 'created_at' => $order->created_at,
        ]);
    }

    /** What an edit of an order the supplier has would change, without saving it. */
    public static function review(PurchaseOrder $order, array $data): array
    {
        $result = null;
        DB::beginTransaction();
        try {
            $before = self::snapshot($order);
            $copy   = PurchaseOrder::whereKey($order->getKey())->firstOrFail();
            $copy->fill(self::header($data, $copy));
            self::write($copy, $data);
            $after  = self::snapshot($copy);
            $again  = self::needsApprovalAgain($before['totals']['total'], $after['totals']['total']);
            $result = [
                'changes'  => self::changes($before, $after), 'before' => Arr::only($before['totals'], ['total', 'tax', 'taxes']), 'after' => Arr::only($after['totals'], ['total', 'tax', 'taxes']),
                'percent'  => $before['totals']['total'] > 0 ? round(($after['totals']['total'] - $before['totals']['total']) / $before['totals']['total'] * 100, 1) : null,
                'limit'    => (float) PalletSettings::get('purchasing.approval.again_over', 5), 'needs_approval' => $again, 'steps' => $again ? PurchaseApprovals::plan($copy->fresh()) : [],
                'incoming' => collect(self::changes($before, $after))->whereNotNull('line')->whereIn('field', ['quantity', 'added', 'removed'])->map(fn ($row) => ['line' => $row['line'], 'units' => (int) ($row['field'] === 'quantity' ? $row['to'] - $row['from'] : ($row['field'] === 'added' ? $row['to']['quantity'] : -1 * $row['from']['quantity']))])->values()->all(),
            ];
        } finally {
            DB::rollBack();
        }

        return $result;
    }

    /**
     * Save revision n + 1 of an order the supplier has. Receiving goes on against the new lines;
     * the supplier works from the old ones until it is sent.
     *
     * @param array{note?: ?string, resend?: bool, ask_confirm?: bool, approver_uuid?: ?string, lines: array, read_at?: string} $data
     */
    public static function revise(PurchaseOrder $order, array $data): array
    {
        return DB::transaction(function () use ($order, $data) {
            $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (!self::isWithSupplier($order)) {
                throw new \RuntimeException("{$order->order_number} has not been sent, so it is edited rather than revised.");
            }
            if ($order->revision_state === 'awaiting') {
                throw new \RuntimeException("Revision {$order->revision} is waiting for approval. Withdraw it to make another change.");
            }
            self::refuseStale($order, $data);
            $first  = self::keepFirst($order);
            $before = self::snapshot($order);
            $order->fill(self::header($data, $order));
            self::write($order, $data);
            $after   = self::snapshot($order);
            $changes = self::changes($before, $after);
            if (!$changes) {
                throw new \RuntimeException('Nothing changed, so there is no revision to save.');
            }
            $steps  = self::needsApprovalAgain($before['totals']['total'], $after['totals']['total']) ? PurchaseApprovals::plan($order) : [];
            $number = (int) PurchaseRevision::where('purchase_order_uuid', $order->uuid)->max('revision') + 1;
            PurchaseRevision::create([
                'company_uuid'   => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'revision' => $number, 'status' => $steps ? 'awaiting' : 'approved', 'snapshot' => $after, 'diff' => $changes, 'note' => trim((string) data_get($data, 'note')) ?: null,
                'total'          => $after['totals']['total'], 'previous_total' => $before['totals']['total'], 'created_by_uuid' => session('user'), 'approved_at' => $steps ? null : now(),
                'send'           => ['resend' => (bool) data_get($data, 'resend', true), 'ask_confirm' => (bool) data_get($data, 'ask_confirm', true), 'supersedes' => $first->revision === $number ? null : (int) $order->revision],
            ]);
            $order->revision       = $number;
            $order->revision_state = $steps ? 'awaiting' : (data_get($data, 'resend', true) ? 'to_send' : null);
            self::settle($order);
            $order->save();
            self::log($order, "Revision {$number} saved", 'changed', ['changes' => $changes, 'revision' => $number]);
            if ($steps) {
                PurchaseApprovals::ask($order, $steps, data_get($data, 'approver_uuid'), data_get($data, 'note'));
            }

            return ['order' => $order->fresh(), 'changes' => $changes, 'needs_approval' => (bool) $steps];
        });
    }

    /** Take the last revision back: the lines return to what the supplier has, what arrived stays. */
    public static function undoRevision(PurchaseOrder $order, string $status = 'rejected'): void
    {
        $now  = PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $order->revision)->first();
        $last = PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', '<', $order->revision)->where('status', '!=', 'rejected')->orderByDesc('revision')->first();
        if (!$now || !$last) {
            return;
        }
        $snapshot = $last->snapshot;
        $received = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->pluck('quantity_received', 'uuid');
        // a line the revision removed is gone, so it comes back as a new one; one that arrived since is never cut below it
        $lines = array_map(fn ($line) => array_merge($line, ['uuid' => isset($received[$line['uuid']]) ? $line['uuid'] : null, 'quantity' => max((int) $line['quantity'], (int) ($received[$line['uuid']] ?? 0))]), $snapshot['lines']);
        $kept  = array_column($lines, 'uuid');
        foreach ($received as $uuid => $units) {
            if ((int) $units > 0 && !in_array($uuid, $kept, true)) {
                $lines[] = self::line(PurchaseOrderItem::where('uuid', $uuid)->first());
            }
        }
        $order->fill(self::header($snapshot, $order));
        self::write($order, ['lines' => $lines]);
        $now->fill(['status' => $status])->save();
        $order->revision       = $last->revision;
        $order->revision_state = null;
        self::settle($order);
        $order->save();
    }

    /** A changed quantity can finish an order, or open one that was all in. */
    private static function settle(PurchaseOrder $order): void
    {
        $items    = PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get();
        $received = (int) $items->sum('quantity_received');
        if ($received > 0) {
            $order->status = $items->every(fn ($item) => $item->quantity_received >= $item->quantity) ? 'received' : 'partial';
        }
    }

    /** An approved order whose total went up needs its approvers again. */
    private static function backToDraft(PurchaseOrder $order): void
    {
        $order->fill(['status' => 'draft', 'approved_at' => null])->save();
        self::log($order, 'Approval lapsed', 'status', ['because' => 'total']);
    }

    /* ── The rest ───────────────────────────────────────────────────────── */

    public static function duplicate(PurchaseOrder $order): PurchaseOrder
    {
        $copy = self::snapshot($order);
        // a date that has passed says nothing about the next one
        $copy['expected_at'] = $order->expected_delivery_at?->isFuture() ? $copy['expected_at'] : null;

        return self::save(null, Arr::except($copy, ['order_date', 'totals']) + ['source' => 'duplicate', 'order_date' => null, 'lines' => array_map(fn ($line) => Arr::except($line, 'uuid'), $copy['lines'])]);
    }

    /** A draft is thrown away; anything the supplier or an approver has seen is cancelled instead. */
    public static function discard(PurchaseOrder $order): void
    {
        if (self::stage($order) !== 'draft' || $order->sent_at) {
            throw new \RuntimeException("{$order->order_number} is not a draft, so it cannot be deleted. Cancel it instead.");
        }
        DB::transaction(function () use ($order) {
            PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get()->each->delete();
            $order->delete();
        });
    }

    public static function moveExpected(PurchaseOrder $order, string $date, ?string $why = null): void
    {
        $from                         = $order->expected_delivery_at?->format('Y-m-d');
        $order->expected_delivery_at  = Carbon::parse($date);
        $order->save();
        self::log($order, 'Expected date moved', 'changed', ['changes' => [['line' => null, 'field' => 'expected_at', 'from' => $from, 'to' => $order->expected_delivery_at->format('Y-m-d'), 'value' => 0]]], $why);
    }

    /** One line in the order's activity. `type` is its filter: status, receipts, emails, changes or created. */
    public static function log(PurchaseOrder $order, string $action, string $type, array $meta = [], ?string $why = null): void
    {
        $order->logAuditEvent(AuditEventType::PURCHASE_ORDER, $action, $type, $why, $meta);
    }
}
