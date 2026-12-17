<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Company;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\PurchaseRevision;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A purchase order as the list, the document and the PDF read it. */
class PurchaseDocument
{
    private const SYMBOLS = ['USD' => '$', 'SGD' => 'S$', 'MYR' => 'RM', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'CNY' => 'CN¥', 'AUD' => 'A$', 'CAD' => 'C$', 'HKD' => 'HK$', 'NZD' => 'NZ$', 'INR' => '₹', 'TWD' => 'NT$', 'PHP' => '₱', 'VND' => '₫', 'KRW' => '₩'];
    private const WHOLE   = ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'UGX', 'XAF', 'XOF', 'XPF', 'PYG', 'RWF', 'DJF', 'GNF', 'KMF', 'VUV', 'BIF'];

    /** An amount in minor units as it is printed. */
    public static function money(?float $minor, ?string $currency, int $extra = 0): string
    {
        if ($minor === null) {
            return '—';
        }
        $currency = strtoupper($currency ?: (string) PalletSettings::get('general.currency', 'USD'));
        $places   = in_array($currency, self::WHOLE, true) ? 0 : 2;
        $amount   = $minor / (10 ** $places);
        $extra    = $extra && round($amount, $places) != $amount ? $extra : 0;

        return ($amount < 0 ? '−' : '') . (self::SYMBOLS[$currency] ?? "{$currency} ") . number_format(abs($amount), $places + $extra);
    }

    /* ── The list ───────────────────────────────────────────────────────── */

    /** Orders with what the list needs beside them: lines, units ordered and units in. */
    public static function rows()
    {
        $lines = DB::table('pallet_purchase_order_items')->whereNull('deleted_at')->groupBy('purchase_order_uuid')
            ->selectRaw('purchase_order_uuid, count(*) as line_count, sum(quantity) as ordered, sum(coalesce(quantity_received, 0)) as received, sum(case when quantity > coalesce(quantity_received, 0) then quantity - coalesce(quantity_received, 0) else 0 end) as outstanding, sum(quantity * coalesce(unit_cost, unit_price, 0)) as cost');

        return PurchaseOrder::without(['items', 'items.product', 'items.variant', 'items.warehouse', 'supplier', 'warehouse'])
            ->leftJoinSub($lines, 'l', 'l.purchase_order_uuid', '=', 'pallet_purchase_orders.uuid')
            ->leftJoin('vendors as s', 's.uuid', '=', 'pallet_purchase_orders.supplier_uuid')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'pallet_purchase_orders.warehouse_uuid')
            ->where('pallet_purchase_orders.company_uuid', session('company'))
            ->select(['pallet_purchase_orders.*', 's.name as supplier_name', 's.email as supplier_email', 's.public_id as supplier_id', 'w.name as warehouse_name', 'w.public_id as warehouse_id', DB::raw('coalesce(l.line_count, 0) as line_count'), DB::raw('coalesce(l.ordered, 0) as ordered'), DB::raw('coalesce(l.received, 0) as received'), DB::raw('coalesce(l.outstanding, 0) as outstanding'), DB::raw('coalesce(pallet_purchase_orders.total, l.cost, 0) as amount')]);
    }

    /** The saved views, as conditions. An order from before drafts existed counts by whether it has lines. */
    public static function view($query, ?string $view)
    {
        $o     = 'pallet_purchase_orders';
        $open  = fn ($where) => $where->whereIn("{$o}.status", Purchasing::WITH_SUPPLIER)->orWhere(fn ($old) => $old->where("{$o}.status", 'pending')->where('l.line_count', '>', 0));

        return match ($view) {
            'to_approve'       => $query->where(fn ($where) => $where->where("{$o}.status", 'awaiting_approval')->orWhere("{$o}.revision_state", 'awaiting')),
            'to_send'          => $query->where(fn ($where) => $where->where("{$o}.status", 'approved')->orWhere("{$o}.revision_state", 'to_send')),
            'awaiting_receipt' => $query->where($open),
            'overdue'          => $query->where($open)->where("{$o}.expected_delivery_at", '<', now()->startOfDay()),
            'partial'          => $query->whereIn("{$o}.status", ['partial', 'partially_received']),
            'drafts'           => $query->where(fn ($where) => $where->where("{$o}.status", 'draft')->orWhereNull("{$o}.status")->orWhere(fn ($old) => $old->where("{$o}.status", 'pending')->whereNull('l.line_count'))),
            'to_close'         => $query->where("{$o}.status", 'received'),
            'cancelled'        => $query->where("{$o}.status", 'cancelled'),
            default            => $query,
        };
    }

    public const VIEWS = ['to_approve', 'to_send', 'awaiting_receipt', 'overdue', 'partial', 'drafts', 'to_close', 'cancelled', 'all'];

    public static function filter($query, array $by)
    {
        $o = 'pallet_purchase_orders';
        foreach (['supplier' => 'supplier_uuid', 'warehouse' => 'warehouse_uuid', 'owner' => 'assigned_to_uuid', 'source' => 'source'] as $key => $column) {
            if (!empty($by[$key])) {
                $by[$key] === 'none' ? $query->whereNull("{$o}.{$column}") : $query->whereIn("{$o}.{$column}", (array) $by[$key]);
            }
        }
        if (!empty($by['expected_from'])) {
            $query->where("{$o}.expected_delivery_at", '>=', Carbon::parse($by['expected_from'])->startOfDay());
        }
        if (!empty($by['expected_to'])) {
            $query->where("{$o}.expected_delivery_at", '<=', Carbon::parse($by['expected_to'])->endOfDay());
        }
        if (!empty($by['ids'])) {
            $query->whereIn("{$o}.uuid", (array) $by['ids']);
        }
        if (trim((string) ($by['query'] ?? '')) !== '') {
            $like = StockControl::like($by['query']);
            $query->where(fn ($where) => $where->where("{$o}.order_number", 'like', $like)->orWhere("{$o}.public_id", 'like', $like)->orWhere("{$o}.reference_code", 'like', $like)->orWhere("{$o}.supplier_reference", 'like', $like)->orWhere("{$o}.supplier_quote", 'like', $like)->orWhere('s.name', 'like', $like)
                ->orWhereExists(fn ($exists) => $exists->from('pallet_purchase_order_items as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->whereColumn('i.purchase_order_uuid', "{$o}.uuid")->whereNull('i.deleted_at')->where(fn ($any) => $any->where('p.sku', 'like', $like)->orWhere('p.name', 'like', $like)->orWhere('i.supplier_sku', 'like', $like)->orWhere('p.barcode', 'like', $like))));
        }

        return $query;
    }

    /** A row of the list. `$asked` names who each order waits for. */
    public static function row($order, ?Collection $asked = null, ?Collection $issues = null): array
    {
        $stage = Purchasing::stage($order, (int) $order->line_count);

        return [
            'uuid'        => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $stage, 'revision' => max(1, (int) $order->revision), 'revision_state' => $order->revision_state,
            'supplier'    => $order->supplier_uuid ? ['uuid' => $order->supplier_uuid, 'id' => $order->supplier_id, 'name' => $order->supplier_name, 'email' => data_get($order->contact, 'email') ?: $order->supplier_email] : null,
            'warehouse'   => $order->warehouse_uuid ? ['uuid' => $order->warehouse_uuid, 'id' => $order->warehouse_id, 'name' => $order->warehouse_name] : null,
            'owner'       => StockControl::person($order->assigned_to_uuid), 'source' => $order->source ?: 'manual', 'currency' => $order->currency, 'total' => (float) $order->amount,
            'lines'       => (int) $order->line_count, 'ordered' => (int) $order->ordered, 'received' => (int) $order->received, 'outstanding' => (int) $order->outstanding,
            'expected_at' => $order->expected_delivery_at?->format('Y-m-d'), 'created_at' => $order->created_at?->toIso8601String(),
            'badges'      => self::chips($order, $stage), 'next' => self::next($order, $stage, (int) $order->line_count, (int) $order->outstanding, (bool) $order->supplier_uuid, $asked[$order->uuid] ?? null, (int) ($issues[$order->uuid] ?? 0)),
        ];
    }

    public static function daysLate(PurchaseOrder $order, string $stage): int
    {
        $due = $order->expected_delivery_at;

        return $due && in_array($stage, ['sent', 'confirmed', 'partial'], true) && $due->copy()->startOfDay()->lt(now()->startOfDay()) ? (int) $due->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
    }

    /** What is true beside the status: late, rejected, send failed, confirmed, or a revision on its way. */
    public static function chips(PurchaseOrder $order, string $stage): array
    {
        return array_values(array_filter([
            self::daysLate($order, $stage) > 0 ? 'late' : null,
            $stage === 'draft' && $order->rejected_at ? 'rejected' : null,
            $stage === 'approved' && $order->send_error ? 'send_failed' : null,
            $stage === 'partial' && $order->confirmed_at ? 'confirmed' : null,
            $order->revision_state === 'awaiting' ? 'revision_awaiting' : null,
            $order->revision_state === 'to_send' ? 'revision_to_send' : null,
        ]));
    }

    /** What has to happen now, as a name the screens word: the one action that moves the order on. */
    public static function next(PurchaseOrder $order, string $stage, int $lines, int $outstanding, bool $hasSupplier, ?string $asked, int $issues): array
    {
        $late = self::daysLate($order, $stage);
        $due  = $order->expected_delivery_at?->format('Y-m-d');
        if ($order->revision_state === 'awaiting') {
            return ['do' => 'approve', 'who' => $asked];
        }
        if ($order->revision_state === 'to_send') {
            return ['do' => 'send_revision', 'revision' => (int) $order->revision];
        }

        return match (true) {
            $stage === 'draft' && $lines === 0              => ['do' => 'add_lines'],
            $stage === 'draft'                              => ['do' => 'submit'],
            $stage === 'awaiting_approval'                  => ['do' => 'approve', 'who' => $asked],
            $stage === 'approved'                           => ['do' => 'send'],
            $late > 0                                       => ['do' => 'chase', 'days' => $late],
            $stage === 'sent'                               => ['do' => 'await_confirmation'],
            in_array($stage, ['confirmed', 'partial'])      => ['do' => 'receive', 'units' => $outstanding, 'due' => $due],
            $stage === 'received' && !$hasSupplier          => ['do' => 'add_supplier'],
            $stage === 'received' && $issues > 0            => ['do' => 'resolve', 'count' => $issues],
            $stage === 'received'                           => ['do' => 'close'],
            default                                         => ['do' => null],
        };
    }

    /** Who each waiting order waits for, by order. */
    public static function asked(Collection $orders): Collection
    {
        return PurchaseApproval::whereIn('purchase_order_uuid', $orders)->where('status', 'waiting')->get()->mapWithKeys(fn ($step) => [$step->purchase_order_uuid => StockControl::person($step->approver_uuid)['name'] ?? null]);
    }

    /** Open discrepancies by order, once receiving keeps them. */
    public static function issues(Collection $orders): Collection
    {
        static $isKept;
        $isKept ??= Schema::hasTable('pallet_discrepancies') && Schema::hasColumns('pallet_discrepancies', ['purchase_order_uuid', 'status']);

        return $isKept ? DB::table('pallet_discrepancies')->whereIn('purchase_order_uuid', $orders)->where('status', 'open')->groupBy('purchase_order_uuid')->selectRaw('purchase_order_uuid, count(*) as n')->pluck('n', 'purchase_order_uuid') : collect();
    }

    /* ── The document ───────────────────────────────────────────────────── */

    public static function show(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'supplier', 'warehouse']);
        $stage   = Purchasing::stage($order);
        $totals  = Purchasing::totalsOf($order);
        $steps   = PurchaseApprovals::steps($order);
        $current = $steps->firstWhere('status', 'waiting');
        $items   = $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $left    = (int) $items->sum(fn ($item) => max(0, $item->quantity - $item->quantity_received));
        $receipt = Audit::forSubject($order->uuid, PurchaseOrder::class)->where('event_type', 'po_received')->count();
        $issues  = (int) (self::issues(collect([$order->uuid]))[$order->uuid] ?? 0);
        $supply  = self::supply($items->pluck('product_uuid')->filter()->unique(), $order->supplier_uuid, $order->warehouse_uuid, $order->uuid);
        $asked   = $current ? StockControl::person($current->approver_uuid)['name'] ?? null : null;
        $files   = File::where('company_uuid', $order->company_uuid)->where('subject_uuid', $order->uuid)->count();

        return [
            'uuid'      => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $stage, 'raw_status' => $order->status,
            'revision'  => max(1, (int) $order->revision), 'revision_state' => $order->revision_state, 'badges' => self::chips($order, $stage), 'days_late' => self::daysLate($order, $stage),
            'next'      => self::next($order, $stage, $items->count(), $left, (bool) $order->supplier_uuid, $asked, $issues), 'source' => $order->source ?: 'manual',
            'supplier'  => $order->supplier ? ['uuid' => $order->supplier->uuid, 'id' => $order->supplier->public_id, 'name' => $order->supplier->name, 'email' => $order->supplier->email, 'is_on_hold' => Purchasing::isOnHold($order->supplier), 'contacts' => self::contacts($order->supplier)] : null,
            'contact'   => $order->contact ?: ($order->supplier ? self::contacts($order->supplier)[0] ?? null : null), 'supplier_reference' => $order->supplier_reference,
            'warehouse' => self::warehouse($order->warehouse, $order->receive_into_uuid), 'over_receipt' => self::overReceipt($order),
            'currency'  => $order->currency, 'payment_terms' => $order->payment_terms, 'incoterms' => $order->incoterms, 'ship_via' => $order->ship_via, 'supplier_quote' => $order->supplier_quote,
            'supplier_note' => $order->supplier_note, 'internal_note' => $order->internal_note ?: $order->comments, 'charges' => (array) $order->charges,
            'buyer'     => StockControl::person($order->assigned_to_uuid ?: $order->created_by_uuid), 'receive_into_uuid' => $order->receive_into_uuid,
            'ordered_at' => ($order->order_created_at ?? $order->created_at)?->format('Y-m-d'), 'expected_at' => $order->expected_delivery_at?->format('Y-m-d'), 'created_at' => $order->created_at?->toIso8601String(), 'read_at' => $order->updated_at?->toIso8601String(),
            'submitted_at' => $order->submitted_at?->toIso8601String(), 'approved_at' => $order->approved_at?->toIso8601String(), 'sent_at' => $order->sent_at?->toIso8601String(), 'sent_to' => $order->sent_to, 'send_error' => $order->send_error, 'confirmed_at' => $order->confirmed_at?->toIso8601String(), 'is_incoming' => (bool) ($order->is_incoming ?? true),
            'totals'    => $totals, 'units' => ['ordered' => (int) $items->sum('quantity'), 'received' => (int) $items->sum('quantity_received'), 'outstanding' => $left],
            'lines'     => $items->map(fn ($item) => self::lineOf($item, $supply))->all(),
            'approval'  => self::approval($steps, $order),
            'checks'    => $current ? self::checks($items, $supply) : [], 'budget' => $current ? self::budget($order, $totals['total']) : null,
            'counts'    => ['receipts' => $receipt, 'discrepancies' => $issues, 'attachments' => $files + ($order->sent_at ? 1 : 0), 'activity' => count(PurchaseTimeline::events($order)), 'revisions' => ($order->sent_at || $order->revision > 1) ? max(1, (int) $order->revision, (int) PurchaseRevision::where('purchase_order_uuid', $order->uuid)->count()) : 0],
            'changed'   => self::changed($order), 'can_delete' => $stage === 'draft' && !$order->sent_at,
            'closed'    => data_get($order->meta, 'closed_reason') || data_get($order->meta, 'closed_at') ? ['reason' => data_get($order->meta, 'closed_reason'), 'at' => data_get($order->meta, 'closed_at')] : null,
            'has_rules' => (bool) collect(PurchaseApprovals::rules())->contains(fn ($rule) => (bool) $rule['steps']),
        ];
    }

    /** How much over an order may be received, as the supplier or the settings say it. */
    private static function overReceipt(PurchaseOrder $order): ?float
    {
        $own = data_get($order->supplier?->meta, 'terms.over_receipt') ?? PalletSettings::get('receiving.over_tolerance');

        return is_numeric($own) ? (float) $own : null;
    }

    public static function contacts($supplier): array
    {
        $people = collect((array) data_get($supplier->meta, 'contacts', []))->filter(fn ($person) => data_get($person, 'email') || data_get($person, 'name'))
            ->sortByDesc(fn ($person) => (int) (bool) data_get($person, 'gets_pos'))->map(fn ($person) => ['name' => data_get($person, 'name'), 'role' => data_get($person, 'role'), 'email' => data_get($person, 'email'), 'phone' => data_get($person, 'phone'), 'gets_pos' => (bool) data_get($person, 'gets_pos')])->values()->all();

        return $people ?: ($supplier->email ? [['name' => null, 'role' => null, 'email' => $supplier->email, 'phone' => $supplier->phone, 'gets_pos' => true]] : []);
    }

    private static function warehouse(?Warehouse $warehouse, ?string $into): ?array
    {
        if (!$warehouse) {
            return null;
        }
        $into = $into ? BinLocation::where('uuid', $into)->first() : Warehouses::defaultLocation($warehouse, 'receiving');
        $dock = DB::table('pallet_warehouse_docks')->where('warehouse_uuid', $warehouse->uuid)->whereNull('deleted_at')->where(fn ($where) => $where->whereNull('direction')->orWhereIn('direction', ['inbound', 'both']))->orderBy('dock_number')->value('dock_number');

        return ['uuid' => $warehouse->uuid, 'id' => $warehouse->public_id, 'name' => $warehouse->name, 'address' => self::address($warehouse), 'dock' => $dock, 'receive_into' => $into ? ['uuid' => $into->uuid, 'name' => $into->bin_number, 'zone' => $into->zone?->name] : null];
    }

    public static function address($of): ?string
    {
        $place = $of->relationLoaded('place') ? $of->place : ($of->place_uuid ? DB::table('places')->where('uuid', $of->place_uuid)->first() : null);

        return $place ? (implode(' · ', array_filter([$place->street1 ?? null, $place->street2 ?? null, trim(implode(' ', array_filter([$place->city ?? null, $place->postal_code ?? null]))), $place->country ?? null])) ?: null) : null;
    }

    /** What is known about each product here: its supplier's terms, what is free and when to reorder. */
    public static function supply(Collection $products, ?string $supplier, ?string $warehouse, ?string $except = null): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }
        $terms  = $supplier ? ProductSupplier::whereIn('product_uuid', $products)->where('supplier_uuid', $supplier)->get()->keyBy('product_uuid') : collect();
        $stock  = DB::table('pallet_inventories')->where('company_uuid', session('company'))->whereIn('product_uuid', $products)->whereNull('deleted_at')->whereIn('status', StockControl::USABLE)->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))->groupBy('product_uuid')->selectRaw('product_uuid, sum(coalesce(quantity, 0) - coalesce(reserved_quantity, 0)) as free, max(reorder_point) as point')->get()->keyBy('product_uuid');
        $points = $warehouse ? DB::table('pallet_product_warehouse_settings')->where('warehouse_uuid', $warehouse)->whereIn('product_uuid', $products)->whereNull('deleted_at')->pluck('reorder_point', 'product_uuid') : collect();
        $own    = DB::table('pallet_products')->whereIn('uuid', $products)->get(['uuid', 'reorder_point', 'unit_cost'])->keyBy('uuid');
        $coming = DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->where('o.company_uuid', session('company'))->whereIn('i.product_uuid', $products)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', Warehouses::INCOMING_PURCHASE)->where('o.is_incoming', true)->when($warehouse, fn ($query) => $query->where('o.warehouse_uuid', $warehouse))->groupBy('i.product_uuid')->selectRaw('i.product_uuid, sum(case when i.quantity > i.quantity_received then i.quantity - i.quantity_received else 0 end) as units')->pluck('units', 'product_uuid');
        $last   = DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->where('o.company_uuid', session('company'))->whereIn('i.product_uuid', $products)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereNotIn('o.status', ['draft', 'awaiting_approval', 'cancelled'])->when($supplier, fn ($query) => $query->where('o.supplier_uuid', $supplier))->when($except, fn ($query) => $query->where('o.uuid', '!=', $except))->where('i.unit_cost', '>', 0)->orderBy('i.id')->pluck('i.unit_cost', 'i.product_uuid');

        return $products->mapWithKeys(fn ($id) => [$id => [
            'is_listed'     => isset($terms[$id]), 'supplier_sku' => $terms[$id]->supplier_sku ?? null, 'minimum' => $terms[$id]->min_order_quantity ?? null, 'pack' => $terms[$id]->pack_size ?? null, 'lead_days' => $terms[$id]->lead_time_days ?? null,
            'last_cost'     => (float) (($terms[$id]->unit_cost ?? null) ?: ($last[$id] ?? 0)) ?: null, 'available' => (int) ($stock[$id]->free ?? 0), 'on_order' => (int) ($coming[$id] ?? 0),
            'reorder_point' => (int) ($points[$id] ?? ((($stock[$id]->point ?? 0) ?: null) ?? $own[$id]->reorder_point ?? 0)),
        ]]);
    }

    private static function lineOf(PurchaseOrderItem $item, Collection $supply): array
    {
        $product = $item->product;

        return Purchasing::line($item) + [
            'id'       => $item->public_id, 'product_id' => $product?->public_id, 'photo' => $product?->photo_url, 'received' => (int) $item->quantity_received, 'net' => Purchasing::net(Purchasing::line($item)), 'unit' => $item->unit_of_measure ?: $product?->uom,
            'tracking' => array_values(array_filter([$product?->is_lot_tracked ? 'lot' : null, $product?->is_perishable ? 'expiry' : null, $product?->is_serialized ? 'serial' : null, $product?->requires_quality_check ? 'qc' : null])),
            'status'   => $item->quantity_received >= $item->quantity && $item->quantity > 0 ? 'received' : ($item->quantity_received > 0 ? 'partial' : 'open'), 'closed_short' => (int) data_get($item->meta, 'closed_short', 0), 'for_sales_order' => data_get($item->meta, 'for_sales_order'),
            'confirmed' => $item->confirmed_quantity !== null ? ['quantity' => (int) $item->confirmed_quantity, 'date' => $item->confirmed_for_at?->format('Y-m-d')] : null, 'approver_note' => $item->approver_note,
        ] + ($supply[$item->product_uuid] ?? []);
    }

    /** The approval of the last time it was asked, and what this person may do about it. */
    private static function approval(Collection $steps, PurchaseOrder $order): ?array
    {
        if ($steps->isEmpty()) {
            return null;
        }
        $current = $steps->firstWhere('status', 'waiting');
        $isMine  = $current && ($current->requested_by_uuid === session('user') || $order->assigned_to_uuid === session('user') || Warehouses::runsEverything());

        return [
            'steps'        => $steps->map(fn ($step) => ['uuid' => $step->uuid, 'step' => $step->step, 'rule' => $step->rule, 'label' => PurchaseApprovals::label((string) $step->who), 'approver' => StockControl::person($step->decided_by_uuid ?: $step->approver_uuid), 'status' => $step->status, 'asked_at' => $step->asked_at?->toIso8601String(), 'decided_at' => $step->decided_at?->toIso8601String(), 'reason' => $step->reason, 'comment' => $step->comment])->values()->all(),
            'done'         => $steps->where('status', 'approved')->count(), 'of' => $steps->count(), 'is_waiting' => (bool) $current, 'waits_for' => $current ? StockControl::person($current->approver_uuid) : null, 'current' => $current?->step, 'message' => $current?->message,
            'requested_by' => StockControl::person($steps->last()->requested_by_uuid), 'is_requester' => $steps->last()->requested_by_uuid === session('user'), 'expires_at' => $current?->expires_at?->toIso8601String(),
            'is_asked'     => $current && $current->approver_uuid === session('user'), 'cannot_decide' => $current ? PurchaseApprovals::cannotDecide($current) : null, 'can_withdraw' => $isMine, 'has_earlier' => $steps->where('status', 'approved')->isNotEmpty(),
        ];
    }

    /** What an approver looks at: the price against the last one, and whether the stock is needed. */
    private static function checks(Collection $items, Collection $supply): array
    {
        return $items->map(function ($item) use ($supply) {
            $known = $supply[$item->product_uuid] ?? [];
            $cost  = $item->line_cost;
            $last  = $known['last_cost'] ?? null;
            $point = (int) ($known['reorder_point'] ?? 0);

            return ['uuid' => $item->uuid, 'name' => $item->product?->name ?? $item->sku, 'quantity' => (int) $item->quantity, 'unit_cost' => $cost, 'last_cost' => $last, 'change' => $last && $cost !== null ? round(($cost - $last) / $last * 100, 1) : null, 'available' => $known['available'] ?? 0, 'reorder_point' => $point, 'is_enough' => $point > 0 && ($known['available'] ?? 0) > $point];
        })->values()->all();
    }

    private static function budget(PurchaseOrder $order, int $total): array
    {
        $placed = fn () => self::rows()->whereNotIn('pallet_purchase_orders.status', ['draft', 'awaiting_approval', 'approved', 'cancelled'])->where('pallet_purchase_orders.uuid', '!=', $order->uuid);
        $spent  = $order->supplier_uuid ? (float) $placed()->where('pallet_purchase_orders.supplier_uuid', $order->supplier_uuid)->where('pallet_purchase_orders.currency', $order->currency)->whereRaw('coalesce(pallet_purchase_orders.order_created_at, pallet_purchase_orders.created_at) >= ?', [now()->startOfMonth()])->get()->sum('amount') : 0.0;

        return ['spent' => $spent, 'after' => $spent + $total, 'open_orders' => $order->warehouse_uuid ? self::view(self::rows(), 'awaiting_receipt')->where('pallet_purchase_orders.warehouse_uuid', $order->warehouse_uuid)->count() : 0];
    }

    /** The share the last revision changed the total by. */
    private static function changed(PurchaseOrder $order): ?array
    {
        $last = $order->revision > 1 ? PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $order->revision)->first() : null;

        return $last ? ['percent' => (float) $last->previous_total > 0 ? round(($last->total - $last->previous_total) / $last->previous_total * 100, 1) : null, 'amount' => (float) $last->total - (float) $last->previous_total, 'against' => (int) data_get($last->send, 'supersedes', $last->revision - 1), 'note' => $last->note, 'send' => $last->send] : null;
    }

    /* ── On paper ───────────────────────────────────────────────────────── */

    /** Everything the PDF prints, worded: the preview on the screen draws the same. */
    public static function paper(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'supplier', 'warehouse']);
        $company  = Company::where('uuid', $order->company_uuid)->first();
        $set      = (array) PalletSettings::get('purchasing.pdf', [], $order->company_uuid);
        $totals   = Purchasing::totalsOf($order);
        $house    = self::warehouse($order->warehouse, $order->receive_into_uuid);
        $contact  = $order->contact ?: ($order->supplier ? self::contacts($order->supplier)[0] ?? null : null);
        $date     = fn ($value) => $value ? Carbon::parse($value)->format('M j, Y') : '—';
        $money    = fn ($amount) => self::money($amount, $order->currency);
        $revision = max(1, (int) $order->revision);
        $last     = $revision > 1 ? PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $revision)->first() : null;
        $before   = $last ? PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', data_get($last->send, 'supersedes'))->first() : null;
        $approved = PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'approved')->orderByDesc('decided_at')->first();

        return [
            'number'     => $order->order_number, 'revision' => $revision, 'printed_on' => now()->format('M j, Y'), 'company' => $set['company_name'] ?? null ?: $company?->name, 'address' => $set['address'] ?? null ?: ($company ? self::address($company) : null), 'tax_number' => $set['tax_number'] ?? null, 'footer' => $set['footer'] ?? null,
            'logo'       => ($set['show_logo'] ?? true) ? self::logo($company) : null,
            'supersedes' => $before ? ['revision' => $before->revision, 'date' => $date($before->sent_at ?? $before->created_at), 'changes' => array_map(fn ($row) => self::sentence($row, $order->currency), (array) $last->diff), 'note' => $last->note] : null,
            'supplier'   => ['name' => $order->supplier?->name ?? '—', 'lines' => array_values(array_filter([data_get($contact, 'name') ? 'Attn ' . data_get($contact, 'name') : null, data_get($contact, 'email') ?: $order->supplier?->email, data_get($contact, 'phone')]))],
            'ship_to'    => ['name' => $house['name'] ?? '—', 'lines' => array_values(array_filter([$house['address'] ?? null, isset($house['dock']) ? "Dock {$house['dock']}" : null]))],
            'terms'      => array_values(array_filter([implode(' · ', array_filter([$order->payment_terms, $order->incoterms])), $order->ship_via, $order->supplier_quote ? "Your quote {$order->supplier_quote}" : null])) ?: ['—'],
            'facts'      => [['label' => 'Order date', 'value' => $date($order->order_created_at ?? $order->created_at)], ['label' => 'Deliver by', 'value' => $date($order->expected_delivery_at)], ['label' => 'Buyer', 'value' => StockControl::person($order->assigned_to_uuid ?: $order->created_by_uuid)['name'] ?? '—'], ['label' => 'Currency', 'value' => $order->currency ?: '—']],
            'lines'      => $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values()->map(fn ($item, $at) => ['at' => $at + 1, 'supplier_sku' => $item->supplier_sku ?: '—', 'sku' => $item->variant?->sku ?? $item->product?->sku ?? $item->sku ?? '—', 'name' => trim(($item->product?->name ?? $item->sku) . ($item->variant ? " · {$item->variant->name}" : '')), 'quantity' => number_format($item->quantity), 'unit' => $item->unit_of_measure ?: $item->product?->uom ?: 'ea', 'unit_cost' => self::money($item->line_cost, $order->currency, 2), 'discount' => (float) $item->discount > 0 ? (float) $item->discount . '%' : '—', 'amount' => $money(Purchasing::net(Purchasing::line($item)))])->all(),
            'notes'      => trim(($order->supplier_note ? "{$order->supplier_note}\n" : '') . "Quote {$order->order_number} on the delivery note and invoice."),
            'sums'       => array_values(array_filter([
                ['label' => 'Lines', 'value' => $money($totals['lines']), 'is_total' => false],
                $totals['discounts'] ? ['label' => 'Discounts', 'value' => $money(-1 * $totals['discounts']), 'is_total' => false] : null,
                ...array_map(fn ($tax) => ['label' => $tax['name'], 'value' => $money($tax['amount']), 'is_total' => false], $totals['taxes']),
                ...array_map(fn ($charge) => ['label' => $charge['label'], 'value' => $money($charge['amount']), 'is_total' => false], $totals['charges']),
                ['label' => trim("Total {$order->currency}"), 'value' => $money($totals['total']), 'is_total' => true],
            ])),
            'approved'   => $approved ? 'Approved by ' . (StockControl::person($approved->decided_by_uuid)['name'] ?? '—') . ', ' . $date($approved->decided_at) : null,
            'total'      => $totals['total'], 'currency' => $order->currency,
        ];
    }

    /** The company's logo inside the document, so it prints without fetching anything. */
    private static function logo(?Company $company): ?string
    {
        $file = $company?->logo_uuid ? File::where('uuid', $company->logo_uuid)->first() : null;
        if (!$file || !preg_match('#^image/(png|jpe?g|gif)$#', (string) $file->content_type) || (int) $file->file_size > 1500000) {
            return null;
        }
        try {
            return "data:{$file->content_type};base64," . base64_encode((string) $file->getFilesystem()->get($file->path));
        } catch (\Throwable $missing) {
            return null;
        }
    }

    /** One change of a revision in words, as the supplier reads it. */
    public static function sentence(array $row, ?string $currency): string
    {
        $money = fn ($amount) => self::money($amount === null ? null : (float) $amount, $currency, 2);
        $name  = $row['line'] ?? null;
        $names = ['supplier' => 'Supplier', 'warehouse' => 'Ship to', 'expected_at' => 'Deliver by', 'currency' => 'Currency', 'payment_terms' => 'Payment terms', 'incoterms' => 'Incoterms', 'ship_via' => 'Ship via', 'supplier_quote' => 'Quote', 'buyer' => 'Buyer', 'contact' => 'Contact', 'supplier_note' => 'Notes'];

        return match ($row['field']) {
            'quantity'     => "{$name}: quantity " . number_format((int) $row['from']) . ' → ' . number_format((int) $row['to']),
            'unit_cost'    => "{$name}: unit cost {$money($row['from'])} → {$money($row['to'])}",
            'discount'     => "{$name}: discount " . (float) $row['from'] . '% → ' . (float) $row['to'] . '%',
            'tax_name'     => "{$name}: tax " . ($row['from'] ?: 'none') . ' → ' . ($row['to'] ?: 'none'),
            'supplier_sku' => "{$name}: your SKU " . ($row['from'] ?: 'none') . ' → ' . ($row['to'] ?: 'none'),
            'removed'      => "{$name}: removed (" . number_format((int) data_get($row, 'from.quantity')) . ' × ' . $money(data_get($row, 'from.unit_cost')) . ')',
            'added'        => "{$name}: added, " . number_format((int) data_get($row, 'to.quantity')) . ' × ' . $money(data_get($row, 'to.unit_cost')),
            'charge'       => ($row['label'] ?: 'Charge') . ": {$money($row['from'] ?? 0)} → {$money($row['to'] ?? 0)}",
            default        => ($names[$row['field']] ?? $row['field']) . ': ' . ($row['from'] ?: 'none') . ' → ' . ($row['to'] ?: 'none'),
        };
    }

    public static function product(Product $product): array
    {
        return ['product_uuid' => $product->uuid, 'product_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'photo' => $product->photo_url, 'unit' => $product->uom, 'currency' => $product->currency, 'is_kit' => (bool) $product->is_kit];
    }
}
