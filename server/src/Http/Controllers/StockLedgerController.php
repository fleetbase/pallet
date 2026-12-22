<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Support\ProductTimeline;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The movements ledger: every change to stock, what it came from, and whether it adds up. Read only, apart from putting leftovers aside. */
class StockLedgerController extends Controller
{
    private const KINDS = [
        'receipts'    => ['received'],
        'transfers'   => ['transferred', 'transfer_in', 'transfer_out'],
        'moves'       => ['put_away', 'moved', 'relocated'],
        'fulfilment'  => ['fulfilled', 'fulfilled_reserved', 'shipped', 'picked'],
        'kits'        => ['kit_consumed', 'kit_assembled', 'kit_disassembled', 'kit_returned'],
        'holds'       => ['reserved', 'released'],
    ];
    private const AT = 'coalesce(t.transaction_created_at, t.created_at)';

    /** GET stock-ledger?view=&query=&warehouse=&product=&row=&person=&from=&to=&page=&limit= */
    public function index(Request $request)
    {
        $page  = max(1, (int) $request->input('page', 1));
        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $query = $this->filtered($request);
        $total = (clone $query)->count();

        return response()->json([
            'data' => $this->named(ProductTimeline::movements(clone $query, $limit, ($page - 1) * $limit), $query, $limit, ($page - 1) * $limit),
            'meta' => ['total' => $total, 'current_page' => $page, 'per_page' => $limit, 'last_page' => max(1, (int) ceil($total / $limit)), 'from' => $total ? ($page - 1) * $limit + 1 : 0, 'to' => min($total, $page * $limit), 'totals' => $this->totals($query)],
        ]);
    }

    /** GET stock-ledger/counts */
    public function counts(Request $request)
    {
        $base  = $this->filtered($request, false);
        $types = (clone $base)->selectRaw('t.transaction_type as type, count(*) as n')->groupBy('t.transaction_type')->pluck('n', 'type');
        $sum   = fn (array $names) => (int) $types->only($names)->sum();
        $kinds = collect(self::KINDS)->map($sum);

        return response()->json($kinds->all() + [
            'all'         => (int) $types->sum(), 'adjustments' => (int) $types->sum() - (int) $kinds->sum(),
            'no_balance'  => $this->base()->whereNull('t.balance_after')->count(),
            'balance_from'=> ($from = $this->base()->whereNotNull('t.balance_after')->min(DB::raw(self::AT))) ? Carbon::parse($from)->toIso8601String() : null,
            'first'       => ($first = $this->base()->min(DB::raw(self::AT))) ? Carbon::parse($first)->toIso8601String() : null,
            'people'      => $this->base()->whereNotNull('u.name')->distinct()->orderBy('u.name')->get(['u.uuid as value', 'u.name as label']),
        ]);
    }

    /** GET stock-ledger/export */
    public function export(Request $request)
    {
        $query = $this->filtered($request);
        $rows  = $this->named(ProductTimeline::movements(clone $query, 50000), $query, 50000, 0);

        return ProductTimeline::csv(['When', 'Type', 'Reference', 'Reason', 'Product', 'SKU', 'Warehouse', 'Location', 'Lot', 'By', 'Change', 'Balance', 'Movement'], $rows->map(fn ($row) => [$row['at'], $row['type'], $row['reference'], $row['reason'], $row['product'], $row['sku'], $row['warehouse'], $row['location'], $row['lot'], $row['by'], $row['quantity'], $row['balance'], $row['id']]), 'movements.csv');
    }

    /** GET stock-ledger/{id}: one movement, the one it pairs with and the events of the same document */
    public function show(string $id)
    {
        $record = StockTransaction::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        $query  = $this->base()->where('t.id', $record->id);
        $row    = $this->named(ProductTimeline::movements(clone $query, 1), $query, 1, 0)->first();
        $meta   = (array) $record->meta;
        $stock  = DB::table('pallet_inventories')->where('uuid', $record->inventory_uuid)->first(['uuid', 'public_id', 'deleted_at']);
        $isHold = in_array($record->transaction_type, self::KINDS['holds']);

        return response()->json(['movement' => $row + [
            'public_id' => $record->public_id,
            'name'      => $row['reference'] ?? $row['product'] ?? $record->public_id,
            'before'    => $record->balance_after === null || $isHold ? null : (int) $record->balance_after - (int) $record->quantity,
            'is_hold'   => $isHold,
            'stock'     => $stock ? ['id' => $stock->public_id, 'is_gone' => $stock->deleted_at !== null] : null,
            'pair'      => $this->pair($record, $row),
            'events'    => $this->events($record, $row),
            'raw'       => ['transaction_type' => $record->transaction_type, 'quantity' => (int) $record->quantity, 'balance_after' => $record->balance_after, 'source_type' => class_basename((string) $record->source_type), 'inventory_uuid' => $record->inventory_uuid, 'destination_uuid' => $record->destination_uuid, 'pair_uuid' => $record->pair_uuid, 'meta' => $meta],
        ]]);
    }

    /** GET stock-ledger/reconcile */
    public function reconcile()
    {
        $rows    = $this->compare();
        $orphans = $this->orphans();

        return response()->json([
            'at'       => now()->toIso8601String(), 'rows' => $rows,
            'ledger'   => $this->base()->count(),
            'orphans'  => $orphans,
            'archived' => $this->base(true)->whereNotNull('t.archived_at')->count(),
        ]);
    }

    /** POST stock-ledger/reconcile/archive { row, restore }: put aside (or bring back) the movements of a stock row that is gone */
    public function archive(Request $request)
    {
        $row = (string) $request->input('row');
        if ($row === '' || DB::table('pallet_inventories')->where('uuid', $row)->whereNull('deleted_at')->exists()) {
            return response()->error('That stock row still exists, so its movements stay in the ledger.', 422);
        }
        $count = StockTransaction::where('company_uuid', session('company'))->where('inventory_uuid', $row)->{$request->boolean('restore') ? 'whereNotNull' : 'whereNull'}('archived_at')->update(['archived_at' => $request->boolean('restore') ? null : now()]);
        if ($count) {
            Audit::create(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'performed_by_uuid' => session('user'), 'auditable_uuid' => $row, 'auditable_type' => \Fleetbase\Pallet\Models\Inventory::class, 'event_type' => 'manual', 'action' => $request->boolean('restore') ? 'Ledger Rows Brought Back' : 'Ledger Rows Put Aside', 'meta' => ['rows' => $count, 'inventory_uuid' => $row], 'completed_at' => now()]);
        }

        return response()->json(['rows' => $count]);
    }

    /** Each stock row's on hand against the sum of its movements; holds change no on hand, so they are left out. */
    public function compare(): array
    {
        $moved = "sum(case when t.transaction_type in ('reserved', 'released') then 0 else t.quantity end)";

        return DB::table('pallet_inventories as i')->leftJoin('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')
            ->leftJoin('pallet_stock_transactions as t', fn ($join) => $join->on('t.inventory_uuid', '=', 'i.uuid')->whereNull('t.deleted_at'))
            ->where('i.company_uuid', session('company'))->whereNull('i.deleted_at')
            ->groupBy('i.id', 'i.uuid', 'i.public_id', 'i.quantity', 'p.name', 'p.uuid', 'p.public_id', 'w.name', 'b.bin_number')
            ->selectRaw("i.id as row_id, i.uuid, i.public_id, coalesce(i.quantity, 0) as on_hand, p.name as product, p.uuid as product_uuid, p.public_id as product_id, w.name as warehouse, b.bin_number as location, coalesce({$moved}, 0) as ledger, coalesce(sum(t.quantity), 0) as naive, count(t.id) as movements")
            ->orderBy('p.name')->orderBy('row_id')->get()
            ->map(fn ($row) => ['uuid' => $row->uuid, 'public_id' => $row->public_id, 'product' => $row->product, 'product_uuid' => $row->product_uuid, 'product_id' => $row->product_id, 'warehouse' => $row->warehouse, 'location' => $row->location, 'on_hand' => (int) $row->on_hand, 'ledger' => (int) $row->ledger, 'naive' => (int) $row->naive, 'movements' => (int) $row->movements, 'off' => (int) $row->on_hand - (int) $row->ledger])->all();
    }

    protected function orphans(): array
    {
        return DB::table('pallet_stock_transactions as t')->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_products as p', 'p.uuid', '=', 't.product_uuid')
            ->where('t.company_uuid', session('company'))->whereNull('t.deleted_at')->whereNull('t.archived_at')->whereNotNull('t.inventory_uuid')->where(fn ($where) => $where->whereNull('i.uuid')->orWhereNotNull('i.deleted_at'))
            ->orderBy('t.id')->get(['t.inventory_uuid', 't.transaction_type', 't.quantity', 'p.name as product', DB::raw(self::AT . ' as at')])->groupBy('inventory_uuid')
            ->map(fn ($rows, $id) => ['row' => $id, 'product' => $rows[0]->product, 'rows' => $rows->count(), 'net' => (int) $rows->whereNotIn('transaction_type', self::KINDS['holds'])->sum('quantity'), 'at' => Carbon::parse($rows[0]->at)->toIso8601String(), 'movements' => $rows->groupBy('transaction_type')->map(fn ($same, $type) => ['type' => $type, 'quantity' => (int) $same->sum('quantity')])->values()])->values()->all();
    }

    /** The ledger joined to what its rows name; movements put aside are left out. */
    protected function base(bool $aside = false)
    {
        return DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_bin_locations as tb', 'tb.uuid', '=', 't.bin_location_uuid')
            ->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')->leftJoin('pallet_products as p', 'p.uuid', '=', 't.product_uuid')
            ->where('t.company_uuid', session('company'))->whereNull('t.deleted_at')->when(!$aside, fn ($query) => $query->whereNull('t.archived_at'));
    }

    protected function filtered(Request $request, bool $byView = true)
    {
        $view  = $byView ? $request->input('view') : null;
        $like  = '%' . addcslashes(trim((string) $request->input('query')), '%_\\') . '%';
        $named = array_merge(...array_values(self::KINDS));

        return $this->base()
            ->when(isset(self::KINDS[$view]), fn ($query) => $query->whereIn('t.transaction_type', self::KINDS[$view]))
            ->when($view === 'adjustments', fn ($query) => $query->whereNotIn('t.transaction_type', $named))
            ->when($request->input('direction'), fn ($query, $way) => $query->where('t.quantity', $way === 'in' ? '>' : '<', 0)->whereNotIn('t.transaction_type', self::KINDS['holds']))
            ->when($request->input('warehouse'), fn ($query, $id) => $query->where(fn ($where) => $where->where('w.uuid', $id)->orWhere('w.public_id', $id)))
            ->when($request->input('product'), fn ($query, $id) => $query->where(fn ($where) => $where->where('p.uuid', $id)->orWhere('p.public_id', $id)))
            ->when($request->input('row'), fn ($query, $id) => $query->where(fn ($where) => $where->where('i.uuid', $id)->orWhere('i.public_id', $id)->orWhere('t.inventory_uuid', $id)))
            ->when($request->input('person'), fn ($query, $id) => $query->where('t.created_by_uuid', $id))
            ->when($request->input('pair'), fn ($query, $id) => $query->where('t.pair_uuid', $id))
            ->when($request->input('from'), fn ($query, $day) => $query->whereRaw(self::AT . ' >= ?', [Carbon::parse($day)->startOfDay()->format('Y-m-d H:i:s')]))
            ->when($request->input('to'), fn ($query, $day) => $query->whereRaw(self::AT . ' <= ?', [Carbon::parse($day)->endOfDay()->format('Y-m-d H:i:s')]))
            ->when($like !== '%%', fn ($query) => $query->where(function ($where) use ($like) {
                foreach (['p.name', 'p.sku', 'v.sku', 'i.lot_number', 'l.batch_number', 't.lot_number', 'tb.bin_number', 't.public_id', 't.meta'] as $column) {
                    $where->orWhere($column, 'like', $like);
                }
                // documents a movement points at by id
                foreach (['purchase_order_uuid' => ['pallet_purchase_orders', 'order_number'], 'sales_order_uuid' => ['pallet_sales_orders', 'order_number'], 'transfer_uuid' => ['pallet_stock_transfers', 'transfer_number'], 'cycle_count_uuid' => ['pallet_cycle_counts', 'count_number']] as $key => [$table, $number]) {
                    $ids = DB::table($table)->where('company_uuid', session('company'))->where($number, 'like', $like)->limit(50)->pluck('uuid');
                    $ids->isNotEmpty() && $where->orWhereIn("t.meta->{$key}", $ids);
                }
            }));
    }

    protected function totals($query): array
    {
        $holds = "t.transaction_type in ('reserved', 'released')";
        $sum   = (clone $query)->selectRaw("coalesce(sum(case when {$holds} then 0 when t.quantity > 0 then t.quantity else 0 end), 0) as came, coalesce(sum(case when {$holds} then 0 when t.quantity < 0 then -t.quantity else 0 end), 0) as went, sum(case when {$holds} then 1 else 0 end) as holds")->first();

        return ['in' => (int) $sum->came, 'out' => (int) $sum->went, 'net' => (int) $sum->came - (int) $sum->went, 'holds' => (int) $sum->holds];
    }

    /** Adds to each line its product, where it was then, and the document of older rows that kept none. */
    protected function named(Collection $lines, $query, int $limit, int $offset): Collection
    {
        $more  = (clone $query)->orderByDesc(DB::raw(self::AT))->orderByDesc('t.id')->offset($offset)->limit($limit)
            ->get(['t.public_id as id', 't.uuid', 'p.name as product', 'p.public_id as product_id', 'p.uuid as product_uuid', 'p.sku', 't.inventory_uuid', 'i.public_id as row_id', 'tb.bin_number as location', 't.bin_location_uuid', 't.lot_number', 't.pair_uuid', 'w.public_id as warehouse_id', 't.meta'])->keyBy('id');
        $found = $this->inferred($lines->filter(fn ($line) => !$line['reference'] && !in_array($line['type'], [...self::KINDS['holds'], 'put_away', 'moved'])), $more);

        return $lines->map(function ($line) use ($more, $found) {
            $row              = $more[$line['id']];
            $meta             = json_decode($row->meta ?? 'null', true) ?: [];
            $line             = ['product' => $row->product, 'product_id' => $row->product_id, 'product_uuid' => $row->product_uuid, 'sku' => $row->sku, 'inventory_uuid' => $row->inventory_uuid, 'row_id' => $row->row_id, 'pair_id' => $row->pair_uuid, 'warehouse_id' => $row->warehouse_id] + $line;
            $line['location'] = $row->location ?? ($row->bin_location_uuid ? null : $line['location']);
            $line['lot'] ??= $row->lot_number;
            $line['route'] = isset($meta['from_location']) || isset($meta['to_location']) ? [$meta['from_location'] ?? null, $meta['to_location'] ?? null] : null;
            if (isset($meta['adjustment_number'])) {
                $line['link'] ??= ['kind' => 'adjustment', 'id' => $meta['adjustment_number']];
            }
            if (isset($meta['kit_build'])) {
                $line['link'] ??= ['kind' => 'kit-build', 'id' => $meta['kit_build']];
            }

            return isset($found[$line['id']]) ? ['reference' => $found[$line['id']]['number'], 'link' => $found[$line['id']]['link'], 'is_inferred' => true] + $line : $line + ['is_inferred' => false];
        });
    }

    /** Older movements name no document; the audit event or adjustment written in the same moment does. */
    protected function inferred(Collection $lines, Collection $more): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $first   = Carbon::parse($lines->min('at'))->subSeconds(10);
        $last    = Carbon::parse($lines->max('at'))->addSeconds(10);
        $adjusts = DB::table('pallet_stock_adjustment')->where('company_uuid', session('company'))->whereBetween('created_at', [$first, $last])->get(['number', 'inventory_uuid', 'quantity', 'created_at', 'reason']);
        $events  = Audit::where('company_uuid', session('company'))->whereBetween('created_at', [$first, $last])->whereIn('event_type', ['po_received', 'so_fulfilled', 'stock_transfer', 'cycle_count'])->get();
        $fits    = ['po_received' => self::KINDS['receipts'], 'so_fulfilled' => self::KINDS['fulfilment'], 'stock_transfer' => self::KINDS['transfers'], 'cycle_count' => ['adjusted']];
        $kinds   = ['po_received' => 'purchase-order', 'so_fulfilled' => 'sales-order', 'stock_transfer' => 'transfer', 'cycle_count' => 'count'];
        $found   = [];
        foreach ($lines as $line) {
            $at     = Carbon::parse($line['at']);
            $near   = fn ($one) => abs(Carbon::parse($one->created_at)->diffInSeconds($at, true)) <= 5;
            $adjust = $line['type'] === 'adjusted' ? $adjusts->first(fn ($one) => $one->inventory_uuid === $more[$line['id']]->inventory_uuid && (int) $one->quantity === $line['quantity'] && $near($one)) : null;
            if ($adjust?->number) {
                $found[$line['id']] = ['number' => $adjust->number, 'link' => ['kind' => 'adjustment', 'id' => $adjust->number]];
                continue;
            }
            $event  = $events->first(fn ($one) => in_array($line['type'], $fits[$one->event_type], true) && $near($one));
            $number = $event ? collect(['order_number', 'transfer_number', 'count_number', 'public_id'])->map(fn ($key) => data_get($event->meta, $key))->first(fn ($value) => is_string($value) && $value !== '') : null;
            $target = $event && class_exists((string) $event->auditable_type) ? $event->auditable_type::withoutGlobalScopes()->where('uuid', $event->auditable_uuid)->first() : null;
            $number ??= $target?->order_number ?? $target?->public_id;
            if ($number) {
                $found[$line['id']] = ['number' => $number, 'link' => $target ? ['kind' => $kinds[$event->event_type], 'id' => $target->public_id] : null];
            }
        }

        return $found;
    }

    /** The other side of a movement that has one, or that it has none. */
    protected function pair(StockTransaction $record, array $row): ?array
    {
        $type = $record->transaction_type;
        if (in_array($type, self::KINDS['moves'])) {
            $others = $record->pair_uuid ? StockTransaction::where('pair_uuid', $record->pair_uuid)->where('id', '!=', $record->id)->get() : StockTransaction::where('company_uuid', $record->company_uuid)->where('transaction_type', $type)->where('product_uuid', $record->product_uuid)->where('quantity', -$record->quantity)->where('id', '!=', $record->id)->whereBetween('created_at', [$record->created_at->copy()->subSeconds(5), $record->created_at->copy()->addSeconds(5)])->limit(1)->get();

            return $this->sides($record, $others, 'move');
        }
        if (in_array($type, self::KINDS['transfers'])) {
            $transfer = data_get($record->meta, 'transfer_uuid') ?? (($row['link']['kind'] ?? null) === 'transfer' ? DB::table('pallet_stock_transfers')->where('public_id', $row['link']['id'])->value('uuid') : null);
            $facts    = $transfer ? DB::table('pallet_stock_transfers as t')->leftJoin('pallet_warehouses as f', 'f.uuid', '=', 't.from_warehouse_uuid')->leftJoin('pallet_warehouses as g', 'g.uuid', '=', 't.to_warehouse_uuid')->where('t.uuid', $transfer)->first(['t.public_id', 't.transfer_number', 't.status', 't.shipped_at', 't.received_at', 'f.name as from', 'g.name as to', 't.from_warehouse_uuid', 't.to_warehouse_uuid']) : null;
            $others   = !$transfer ? collect() : StockTransaction::where('company_uuid', $record->company_uuid)->whereIn('transaction_type', self::KINDS['transfers'])->where('product_uuid', $record->product_uuid)->where('id', '!=', $record->id)->where('quantity', $record->quantity < 0 ? '>' : '<', 0)
                ->where(fn ($where) => $where->where('meta->transfer_uuid', $transfer)->orWhere(fn ($old) => $old->whereNull('meta->transfer_uuid')->whereBetween('created_at', [Carbon::parse($facts->shipped_at ?? $record->created_at)->subSeconds(10), Carbon::parse($facts->received_at ?? $record->created_at)->addSeconds(10)])))->get();

            return $this->sides($record, $others, 'transfer') + ['transfer' => $facts ? ['id' => $facts->public_id, 'number' => $facts->transfer_number, 'status' => $facts->status, 'from' => $facts->from, 'to' => $facts->to, 'received_at' => $facts->received_at ? Carbon::parse($facts->received_at)->toIso8601String() : null] : null];
        }

        return null;
    }

    private function sides(StockTransaction $record, Collection $others, string $kind): array
    {
        $rows = $others->isEmpty() ? collect() : StockTransaction::with(['warehouse', 'binLocation'])->whereIn('id', $others->pluck('id'))->get();

        return ['kind' => $kind, 'is_out' => $record->quantity < 0, 'rows' => $rows->map(fn ($one) => ['id' => $one->public_id, 'quantity' => (int) $one->quantity, 'balance' => $one->balance_after, 'warehouse' => $one->warehouse?->name, 'location' => $one->binLocation?->bin_number, 'at' => $one->created_at?->toIso8601String()])->values()->all(), 'gap' => $rows->isEmpty() ? (int) $record->quantity : null];
    }

    /** What the audit trail holds about the same document, newest first. */
    protected function events(StockTransaction $record, array $row): array
    {
        $number = $row['reference'] ?? null;

        return Audit::where('company_uuid', session('company'))->where(fn ($where) => $where
            ->when($number, fn ($query) => $query->orWhere('meta', 'like', '%' . addcslashes($number, '%_\\') . '%'))
            ->when($record->pair_uuid, fn ($query) => $query->orWhere('meta->pair_uuid', $record->pair_uuid))
            ->when(($row['link']['kind'] ?? null) === 'adjustment', fn ($query) => $query->orWhereIn('auditable_uuid', DB::table('pallet_stock_adjustment')->where('company_uuid', session('company'))->where('number', $row['link']['id'])->select('uuid')))
            ->orWhere(fn ($query) => $query->where('auditable_type', \Fleetbase\Pallet\Models\Inventory::class)->where('auditable_uuid', $record->inventory_uuid ?? '-')->whereBetween('created_at', [$record->created_at->copy()->subSeconds(5), $record->created_at->copy()->addSeconds(5)])))
            ->orderByDesc('id')->limit(10)->get()->map(fn ($event) => ['id' => $event->public_id, 'action' => $event->action, 'by' => $event->performedBy?->name, 'at' => $event->created_at?->toIso8601String(), 'has_values' => !empty($event->old_values) || !empty($event->new_values)])->all();
    }
}
