<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\LotInspection;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Support\Lots;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\PutAway;
use Fleetbase\Pallet\Support\Recalls;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Lots: the list, the lot document, expiry by product, quality control, and the recall trace. */
class LotController extends Controller
{
    private const TABLE = 'pallet_batches';

    /* ── The list ─────────────────────────────────────────────────────── */

    private function listed(Request $request, ?string $view)
    {
        $query = Batch::query()->with('product')->where(self::TABLE . '.company_uuid', session('company'))->select(self::TABLE . '.*')->selectRaw('(select coalesce(sum(i.quantity), 0) from pallet_inventories i where i.batch_uuid = ' . self::TABLE . '.uuid and i.deleted_at is null) as on_hand');
        $soon  = now()->startOfDay()->addDays(Lots::WARN_DAYS);
        match ($view) {
            'released' => $query->where(fn ($where) => $where->whereNull('status')->orWhere('status', 'released')),
            'held'     => $query->whereIn('status', ['quarantine', 'hold', 'recalled']),
            'expiring' => $query->whereNotNull('expiry_date_at')->whereBetween('expiry_date_at', [now()->startOfDay(), $soon]),
            'expired'  => $query->whereNotNull('expiry_date_at')->where('expiry_date_at', '<', now()->startOfDay()),
            default    => null,
        };
        $query->when($request->input('product'), fn ($where, $product) => $where->where('product_uuid', $product));
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('batch_number', 'like', $like)->orWhere('supplier_lot', 'like', $like)->orWhere('public_id', 'like', $like)->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)->orWhere('sku', 'like', $like)));
        }

        return $query;
    }

    /** GET lots?view&query&product&sort */
    public function index(Request $request)
    {
        $query = $this->listed($request, $request->input('view'));
        StockControl::sort($query, $request->input('sort'), ['number' => 'batch_number', 'expiry' => 'expiry_date_at', 'made' => 'manufacture_date_at', 'created_at' => 'created_at', 'on_hand' => 'on_hand'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($batch) => $this->row($batch));
    }

    private function row(Batch $batch): array
    {
        $expires = $batch->expiry_date_at ? Carbon::parse($batch->expiry_date_at) : null;

        return [
            'uuid'    => $batch->uuid, 'public_id' => $batch->public_id, 'number' => $batch->batch_number, 'product' => $batch->product ? StockControl::product($batch->product) : null, 'status' => Lots::statusOf($batch), 'status_reason' => $batch->status_reason, 'supplier_lot' => $batch->supplier_lot,
            'on_hand' => (int) ($batch->on_hand ?? Lots::rows($batch)->sum('quantity')), 'expires' => StockControl::at($expires), 'made' => StockControl::at($batch->manufacture_date_at), 'shelf' => $batch->product ? Lots::shelf($expires, $batch->product) : null, 'created_at' => StockControl::at($batch->created_at), 'updated_at' => StockControl::at($batch->updated_at),
        ];
    }

    public function counts(Request $request)
    {
        return response()->json(['views' => collect(['all', 'released', 'held', 'expiring', 'expired'])->mapWithKeys(fn ($view) => [$view => $this->listed($request, $view)->toBase()->getCountForPagination()])]);
    }

    public function export(Request $request)
    {
        $rows = $this->listed($request, $request->input('view'))->orderByDesc('id')->limit(5000)->get()->map(fn ($batch) => $this->row($batch))->map(fn ($row) => [$row['number'], $row['product']['name'] ?? '', $row['product']['sku'] ?? '', $row['status'], $row['on_hand'], $row['made'], $row['expires'], $row['supplier_lot']]);

        return ProductTimeline::csv(['Lot', 'Product', 'SKU', 'Status', 'On hand', 'Made', 'Expires', 'Supplier lot'], $rows, 'lots.csv');
    }

    /* ── The document ─────────────────────────────────────────────────── */

    public function show(string $id)
    {
        return response()->json($this->document(Lots::find($id)));
    }

    private function document(Batch $batch): array
    {
        $batch->load('product');
        $first = ProductTimeline::movements(Lots::ledger($batch)->whereIn('t.transaction_type', ProductTimeline::GROUPS['receipts']), 5000)->last();
        $order = ($first['link']['kind'] ?? null) === 'purchase-order' ? DB::table('pallet_purchase_orders as o')->leftJoin('vendors as s', 's.uuid', '=', 'o.supplier_uuid')->where('o.public_id', $first['link']['id'])->first(['s.name']) : null;
        $total = Lots::ledger($batch)->count();

        return $this->row($batch) + [
            'figures'     => Lots::figures($batch), 'supplier' => $order?->name, 'first_receipt' => $first, 'movements' => $total,
            'places'      => Lots::rows($batch)->where(fn ($query) => $query->where('quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))->get()->map(fn ($row) => ['uuid' => $row->uuid, 'warehouse' => $row->warehouse?->name, 'location' => $row->binLocation?->bin_number, 'on_hand' => (int) $row->quantity, 'free' => (int) $row->available_quantity, 'reserved' => (int) $row->reserved_quantity, 'status' => $row->status, 'held_by_lot' => data_get($row->meta, 'held_by_lot') === $batch->uuid])->values(),
            'untagged'    => Lots::untagged($batch)->map(fn ($row) => ['uuid' => $row->uuid, 'warehouse' => $row->warehouse?->name, 'location' => $row->binLocation?->bin_number, 'on_hand' => (int) $row->quantity])->values(),
            'files'       => File::where('subject_uuid', $batch->uuid)->where('subject_type', Batch::class)->get()->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $file->url]),
            'inspections' => LotInspection::where('batch_uuid', $batch->uuid)->orderByDesc('id')->limit(20)->get()->map(fn ($look) => ['id' => $look->public_id, 'status' => $look->status, 'sample' => $look->sample, 'failed' => $look->failed, 'released' => $look->released, 'rejected' => $look->rejected, 'at' => StockControl::at($look->posted_at ?? $look->created_at), 'by' => StockControl::person($look->posted_by_uuid ?? $look->created_by_uuid)['name'] ?? null]),
            'created_by'  => StockControl::person($batch->created_by_uuid), 'split_from' => ($from = data_get($batch->meta, 'split_from')) ? Batch::where('uuid', $from)->first(['public_id', 'batch_number'])?->only(['public_id', 'batch_number']) : null, 'trail' => StockControl::trail($batch->uuid, Batch::class),
        ];
    }

    /** GET lots/{id}/movements: with the lot's own balance after each, whatever row it was on. */
    public function movements(Request $request, string $id)
    {
        $batch   = Lots::find($id);
        $limit   = min(500, max(1, (int) $request->input('limit', 7)));
        $rows    = ProductTimeline::movements(Lots::ledger($batch), 5000);
        $balance = 0;
        $rows    = $rows->reverse()->values()->map(function ($move) use (&$balance) {
            $balance += $move['group'] === 'holds' ? 0 : $move['quantity'];

            return $move + ['lot_balance' => $balance];
        })->reverse()->values();

        return response()->json(['rows' => $rows->take($limit)->values(), 'total' => $rows->count(), 'agrees' => $balance === (int) Lots::rows($batch)->sum('quantity'), 'balance' => $balance]);
    }

    /* ── Changing one ─────────────────────────────────────────────────── */

    private function step(string $id, callable $change)
    {
        return StockControl::attempt(function () use ($id, $change) {
            $batch = Lots::find($id);
            $change($batch);

            return $this->document($batch->refresh());
        });
    }

    /** POST lots/{id}/status {status, reason, untagged: [], dry_run} */
    public function status(Request $request, string $id)
    {
        $status = (string) $request->input('status');
        if (!in_array($status, Lots::STATUSES)) {
            return response()->error('Choose released, quarantine, on hold or recalled.', 422);
        }
        if ($request->boolean('dry_run')) {
            return response()->json(Lots::status(Lots::find($id), $status, $request->input('reason'), (array) $request->input('untagged', []), true));
        }

        return $this->step($id, fn ($batch) => Lots::status($batch, $status, $request->input('reason'), (array) $request->input('untagged', [])));
    }

    public function retag(Request $request, string $id)
    {
        return $this->step($id, fn ($batch) => Lots::retag($batch, (array) $request->input('rows', [])));
    }

    public function split(Request $request, string $id)
    {
        return StockControl::attempt(fn () => $this->document(Lots::split(Lots::find($id), (string) $request->input('row'), (int) $request->input('quantity'), $request->only(['batch_number', 'expiry_date_at', 'supplier_lot']))));
    }

    public function update(Request $request, string $id)
    {
        return $this->step($id, fn ($batch) => Lots::edit($batch, $request->only(['expiry_date_at', 'manufacture_date_at', 'supplier_lot'])));
    }

    public function certificate(Request $request, string $id)
    {
        return $this->step($id, function ($batch) use ($request) {
            $file = File::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('file'))->orWhere('public_id', $request->input('file')))->first();
            if (!$file) {
                throw new \RuntimeException('Upload the file first.');
            }
            $file->update(['subject_uuid' => $batch->uuid, 'subject_type' => Batch::class]);
            $batch->logAuditEvent(AuditEventType::LOT, 'Certificate Added', 'certificate', null, ['file' => $file->original_filename]);
        });
    }

    /* ── Expiry ───────────────────────────────────────────────────────── */

    private function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** GET lots/expiry/{product}?warehouse&by=expiry|received&quantity */
    public function expiry(Request $request, string $product)
    {
        $product   = $this->product($product);
        $warehouse = $request->input('warehouse');
        $rows      = Inventory::with(['batch', 'binLocation', 'warehouse'])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->where('quantity', '>', 0)->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))->get();
        $lots      = $rows->groupBy(fn ($row) => $row->batch_uuid ?: 'lot:' . StockControl::lot($row))->map(function ($set) use ($product) {
            $first    = $set->first();
            $expires  = $first->batch?->expiry_date_at ?? $set->pluck('expiry_date_at')->filter()->min();
            $expires  = $expires ? Carbon::parse($expires) : null;
            $received = $set->pluck('received_at')->filter()->min() ?? $first->batch?->created_at ?? $set->min('created_at');

            return ['id' => $first->batch?->public_id, 'lot' => StockControl::lot($first), 'units' => (int) $set->sum('quantity'), 'free' => (int) $set->sum('available_quantity'), 'status' => $first->batch ? Lots::statusOf($first->batch) : 'released', 'made' => StockControl::at($first->batch?->manufacture_date_at), 'received' => StockControl::at($received), 'expires' => StockControl::at($expires), 'shelf' => Lots::shelf($expires, $product), 'warehouses' => $set->map(fn ($row) => $row->warehouse?->name)->unique()->values()];
        })->sortBy(fn ($lot) => $request->input('by') === 'received' ? $lot['received'] : ($lot['expires'] ?? '9'))->values();
        $quantity  = max(1, (int) $request->input('quantity', min(120, max(1, (int) $rows->sum('available_quantity')))));

        return response()->json([
            'product'    => StockControl::product($product) + ['shelf_life_days' => $product->shelf_life_days, 'is_perishable' => (bool) $product->is_perishable], 'lots' => $lots, 'allocation' => Lots::nextAllocation($product, $warehouse, $quantity),
            'warehouses' => Inventory::where('product_uuid', $product->uuid)->where('pallet_inventories.company_uuid', session('company'))->where('quantity', '>', 0)->join('pallet_warehouses as w', 'w.uuid', '=', 'pallet_inventories.warehouse_uuid')->toBase()->distinct()->get(['w.uuid', 'w.name']),
            'rules'      => ['pick_order' => $product->pick_order, 'min_ship_days' => (int) $product->min_ship_days, 'expiry_warn_days' => (int) ($product->expiry_warn_days ?? Lots::WARN_DAYS), 'on_expiry' => Lots::onExpiry($product)],
        ]);
    }

    /** PUT lots/expiry/{product} */
    public function expiryRules(Request $request, string $product)
    {
        $product = $this->product($product);
        $order   = $request->input('pick_order') ?: null;
        $then    = $request->input('on_expiry') ?: null;
        $days    = fn (string $key) => $request->input($key) === null || $request->input($key) === '' ? null : (int) $request->input($key);
        if (($order && !in_array($order, Lots::ORDERS)) || ($then && !in_array($then, Lots::ON_EXPIRY)) || collect(['min_ship_days', 'expiry_warn_days'])->contains(fn ($key) => $days($key) !== null && ($days($key) < 0 || $days($key) > 3650))) {
            return response()->error('Check the rules: days go from 0 to 3,650.', 422);
        }
        $product->update(['pick_order' => $order, 'min_ship_days' => $days('min_ship_days'), 'expiry_warn_days' => $days('expiry_warn_days'), 'on_expiry' => $then]);

        return $this->expiry($request, $product->uuid);
    }

    /* ── Quality control ──────────────────────────────────────────────── */

    private function queue(Request $request)
    {
        return Inventory::query()->with(['product', 'batch', 'binLocation', 'warehouse'])->where('pallet_inventories.company_uuid', session('company'))->where('pallet_inventories.status', StockControl::HELD)->where('quantity', '>', 0)
            ->when($request->input('warehouse'), fn ($query, $warehouse) => $query->where('warehouse_uuid', $warehouse))
            ->when($request->input('query'), fn ($query, $search) => $query->where(fn ($where) => $where->where('lot_number', 'like', StockControl::like($search))->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', 'like', StockControl::like($search)))->orWhereHas('product', fn ($product) => $product->where('name', 'like', StockControl::like($search))->orWhere('sku', 'like', StockControl::like($search)))));
    }

    private function posted(Request $request, string $view)
    {
        return LotInspection::with(['inventory.batch', 'inventory.binLocation', 'inventory.warehouse', 'product'])->where('company_uuid', session('company'))->where('status', 'posted')
            ->when($view === 'released', fn ($query) => $query->where('released', '>', 0)->where('posted_at', '>=', now()->startOfDay()), fn ($query) => $query->where('rejected', '>', 0))
            ->when($request->input('query'), fn ($query, $search) => $query->whereHas('product', fn ($product) => $product->where('name', 'like', StockControl::like($search))));
    }

    /** GET lots/quality?view=queue|released|rejected */
    public function quality(Request $request)
    {
        $view = $request->input('view', 'queue');
        if (in_array($view, ['released', 'rejected'])) {
            return StockControl::page($request, $this->posted($request, $view)->orderByDesc('posted_at'), fn ($look) => $this->held($look->inventory, $look));
        }

        return StockControl::page($request, $this->queue($request)->orderBy('pallet_inventories.id'), fn ($row) => $this->held($row, LotInspection::where('inventory_uuid', $row->uuid)->where('status', 'inspecting')->first()));
    }

    private function held(Inventory $row, ?LotInspection $look): array
    {
        $came  = StockTransaction::where('inventory_uuid', $row->uuid)->where('quantity', '>', 0)->whereNotIn('transaction_type', ['reserved', 'released'])->orderByDesc('id')->first();
        $refs  = $came ? ProductTimeline::movements(ProductTimeline::ledger($row->product)->where('t.uuid', $came->uuid), 1)->first() : null;
        $since = $came?->created_at ?? $row->created_at;

        return [
            'uuid'     => $row->uuid, 'public_id' => $row->public_id, 'name' => StockControl::lot($row) ?: $row->product?->name, 'lot' => StockControl::lot($row), 'batch_id' => $row->batch?->public_id, 'lot_status' => $row->batch ? Lots::statusOf($row->batch) : null, 'product' => StockControl::product($row->product), 'warehouse' => ['uuid' => $row->warehouse_uuid, 'name' => $row->warehouse?->name], 'location' => $row->binLocation?->bin_number,
            'quantity' => $look?->status === 'posted' ? (int) $look->quantity : (int) $row->quantity, 'reserved' => (int) $row->reserved_quantity, 'from' => $refs ? ['reference' => $refs['reference'], 'link' => $refs['link'], 'type' => $refs['type'], 'reason' => $refs['reason']] : null, 'held_by_lot' => data_get($row->meta, 'held_by_lot') !== null, 'returning' => data_get($row->meta, 'return_to_supplier'),
            'since'    => StockControl::at($since), 'days' => (int) $since?->diffInDays(now()),
            'look'     => $look ? ['id' => $look->public_id, 'status' => $look->status, 'checks' => $look->checks, 'sample' => $look->sample, 'failed' => $look->failed, 'decision' => $look->decision, 'released' => $look->status === 'posted' ? $look->released : data_get($look->meta, 'released'), 'rejected' => $look->rejected, 'release_to' => $look->release_to_uuid, 'reject_to' => $look->reject_to, 'note' => $look->note, 'by' => StockControl::person($look->posted_by_uuid ?? $look->created_by_uuid)['name'] ?? null, 'posted_at' => StockControl::at($look->posted_at)] : null,
        ];
    }

    public function qualityCounts(Request $request)
    {
        return response()->json(['views' => ['queue' => $this->queue($request)->count(), 'released' => $this->posted($request, 'released')->count(), 'rejected' => $this->posted($request, 'rejected')->count()]]);
    }

    public function exportQuality(Request $request)
    {
        $rows = $this->queue($request)->limit(5000)->get()->map(fn ($row) => $this->held($row, null))->map(fn ($row) => [$row['lot'], $row['product']['name'], $row['product']['sku'], $row['warehouse']['name'], $row['location'], $row['quantity'], $row['from']['reference'] ?? '', $row['days']]);

        return ProductTimeline::csv(['Lot', 'Product', 'SKU', 'Warehouse', 'Location', 'Quantity', 'From', 'Days waiting'], $rows, 'quality-control.csv');
    }

    private function unit(string $id): Inventory
    {
        return Inventory::with(['product', 'batch', 'binLocation', 'warehouse'])->where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** POST lots/quality/{row}/hold {quantity, reason, to}: units of a stock row into quality control. */
    public function quarantine(Request $request, string $id)
    {
        $row = $this->unit($id);

        return StockControl::attempt(fn () => $this->held(Lots::quarantine($row, (int) $request->input('quantity'), $request->input('reason'), $request->input('to'))->refresh(), null));
    }

    /** GET lots/quality/{row} */
    public function inspection(string $id)
    {
        $row  = $this->unit($id);
        $look = LotInspection::where('inventory_uuid', $row->uuid)->orderByRaw("case when status = 'inspecting' then 0 else 1 end")->orderByDesc('id')->first();
        $free = $row->status === StockControl::HELD ? PutAway::suggest($row->warehouse, $row->product, (int) $row->quantity, $row->expiry_date_at ? Carbon::parse($row->expiry_date_at) : null) : null;

        return response()->json($this->held($row, $look) + ['template' => Lots::template($row->product), 'suggested' => $free['location'] ?? null, 'is_open' => $row->status === StockControl::HELD && (int) $row->quantity > 0, 'apart' => $row->warehouse ? StockControl::bin(Warehouses::defaultLocation($row->warehouse, 'quarantine')) : null]);
    }

    /** POST lots/quality/{row} {checks, sample, failed, decision, released, release_to, reject_to, note, post, dry_run} */
    public function inspect(Request $request, string $id)
    {
        $row  = $this->unit($id);
        $with = $request->only(['checks', 'sample', 'failed', 'decision', 'released', 'release_to', 'reject_to', 'note']);
        if ($request->boolean('dry_run')) {
            return response()->json(array_diff_key(Lots::inspectionWrites($row, $with), ['bin' => 1]));
        }

        return StockControl::attempt(function () use ($row, $with, $request) {
            $look = Lots::inspect($row, $with, $request->boolean('post'));

            return $this->held($row->refresh(), $look);
        });
    }

    /* ── Recall ───────────────────────────────────────────────────────── */

    public function trace(string $id)
    {
        $batch = Lots::find($id);

        $trace = Lots::trace($batch);

        return response()->json($this->row($batch->load('product')) + ['trace' => $trace, 'recall' => Recalls::state($batch, $trace)]);
    }

    /** GET lots/{id}/recall-notices: the customers to tell, the message it starts as, and who was told. */
    public function notices(string $id)
    {
        $batch = Lots::find($id);

        return response()->json($this->row($batch->load('product')) + ['recall' => Recalls::state($batch)]);
    }

    /** POST lots/{id}/recall-notices { emails: [], subject, message, again, dry_run }: one email to each, kept on the lot. */
    public function notify(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $batch = Lots::find($id);
            $told  = Recalls::send($batch, (array) $request->input('emails', []), (string) $request->input('subject'), (string) $request->input('message'), $request->boolean('again'), $request->boolean('dry_run'));

            return $told + ['recall' => Recalls::state($batch->refresh())];
        });
    }

    public function exportTrace(string $id)
    {
        $batch = Lots::find($id);
        $rows  = collect(Lots::trace($batch)['orders'])->map(fn ($order) => [$order['reference'], $order['customer'], $order['at'], $order['units'], $order['email'], $order['phone']]);

        return ProductTimeline::csv(['Order', 'Customer', 'Shipped', 'Quantity', 'Email', 'Phone'], $rows, "recall-{$batch->batch_number}.csv");
    }
}
