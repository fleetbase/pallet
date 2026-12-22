<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Comment;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Notifications\PurchaseMention;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\PurchaseApprovals;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\PurchaseMail;
use Fleetbase\Pallet\Support\PurchaseReorder;
use Fleetbase\Pallet\Support\PurchaseTimeline;
use Fleetbase\Pallet\Support\Purchasing;
use Fleetbase\Pallet\Support\StaleOrder;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Buying: the list and its views, drafts, approval, sending, confirming and revisions.
 * Receiving and closing an order are in PurchaseOrderController.
 */
class PurchasingController extends Controller
{
    /* ── The list ───────────────────────────────────────────────────────── */

    private const SORTS = ['number' => 'pallet_purchase_orders.order_number', 'supplier' => 's.name', 'warehouse' => 'w.name', 'total' => 'amount', 'expected' => 'pallet_purchase_orders.expected_delivery_at', 'received' => 'received', 'created' => 'pallet_purchase_orders.created_at', 'ordered' => 'pallet_purchase_orders.order_created_at', 'status' => 'pallet_purchase_orders.status'];

    /** GET purchase-orders/table?view=&supplier=&warehouse=&owner=&expected_from=&expected_to=&query=&sort=&page=&limit= */
    public function index(Request $request)
    {
        PurchaseApprovals::expire();
        $query = $this->asked($request);
        // what is open and what is still to come, over everything the view shows rather than the page
        $sum   = DB::query()->fromSub((clone $query)->whereNotIn('pallet_purchase_orders.status', Purchasing::DONE)->toBase(), 'a')->groupBy('currency')->selectRaw('currency, sum(amount) as value, sum(outstanding) as units')->get();
        StockControl::sort($query, $request->input('sort'), self::SORTS, '-created');
        $page   = $query->orderByDesc('pallet_purchase_orders.id')->paginate(min(200, max(1, (int) $request->input('limit', 50))));
        $uuids  = collect($page->items())->pluck('uuid');
        $asked  = PurchaseDocument::asked($uuids);
        $issues = PurchaseDocument::issues($uuids);

        return response()->json([
            'data' => collect($page->items())->map(fn ($order) => PurchaseDocument::row($order, $asked, $issues))->values(),
            'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'values' => $sum->filter(fn ($row) => $row->value > 0)->map(fn ($row) => ['currency' => $row->currency, 'value' => (float) $row->value])->values(), 'outstanding' => (int) $sum->sum('units')],
        ]);
    }

    private function asked(Request $request, ?string $view = null)
    {
        return PurchaseDocument::filter(PurchaseDocument::view(PurchaseDocument::rows(), $view ?? $request->input('view')), $request->only(['supplier', 'warehouse', 'owner', 'source', 'expected_from', 'expected_to', 'query']) + ['ids' => $this->list($request->input('ids'))]);
    }

    /** A list as a body sends it, or joined by commas as a query does. */
    private function list(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : explode(',', (string) $value)));
    }

    /** GET purchase-orders/table/counts */
    public function counts(Request $request)
    {
        return response()->json(collect(PurchaseDocument::VIEWS)->mapWithKeys(fn ($view) => [$view => $this->asked($request, $view)->count()]));
    }

    /** GET purchase-orders/table/export */
    public function export(Request $request)
    {
        $query = $this->asked($request);
        StockControl::sort($query, $request->input('sort'), self::SORTS, '-created');
        $orders = $query->limit(5000)->get();
        $asked  = PurchaseDocument::asked($orders->pluck('uuid'));
        $rows   = $orders->map(function ($order) use ($asked) {
            $row = PurchaseDocument::row($order, $asked);

            return [$row['number'], $row['supplier']['name'] ?? '', $row['warehouse']['name'] ?? '', $row['status'], implode(' ', $row['badges']), $row['owner']['name'] ?? '', $row['source'], $row['lines'], $row['ordered'], $row['received'], $row['outstanding'], $row['currency'], $row['total'] / 100, $row['expected_at'], $order->order_created_at?->format('Y-m-d')];
        });

        return ProductTimeline::csv(['Order', 'Supplier', 'Ship to', 'Status', 'Flags', 'Owner', 'Source', 'Lines', 'Ordered', 'Received', 'Outstanding', 'Currency', 'Total', 'Expected', 'Order date'], $rows, 'purchase-orders.csv');
    }

    /* ── Writing one ────────────────────────────────────────────────────── */

    /** GET purchase-orders/form?order=&supplier=&warehouse=: what the order form needs to start. */
    /** GET purchase-orders/buyers { query? }: who an order can belong to. */
    public function buyers(Request $request)
    {
        $text = mb_strtolower(trim((string) $request->input('query')));

        return response()->json(StockControl::staff()->filter(fn ($person) => $text === '' || str_contains(mb_strtolower((string) $person->name), $text))->map(fn ($person) => ['uuid' => $person->uuid, 'name' => $person->name])->values());
    }

    public function form(Request $request)
    {
        $order = $request->input('order') ? Purchasing::find($request->input('order')) : null;

        return response()->json([
            'order'             => $order ? PurchaseDocument::show($order) : null,
            'warehouses'        => Warehouses::query()->without(['place', 'sections', 'zones', 'docks'])->whereNotIn('status', ['closed', 'inactive'])->orderBy('name')->get()->map(fn ($house) => ['uuid' => $house->uuid, 'id' => $house->public_id, 'name' => $house->name, 'is_default' => (bool) $house->is_default])->values(),
            'buyers'            => StockControl::staff()->map(fn ($person) => ['uuid' => $person->uuid, 'name' => $person->name])->values(), 'me' => session('user'),
            'taxes'             => (array) PalletSettings::get('purchasing.taxes', []), 'currency' => PalletSettings::currency(),
            'can_edit_settings' => Access::can('update setting'), 'next_number' => null,
        ]);
    }

    /** GET purchase-orders/suppliers?query=: suppliers as the picker lists them. */
    public function suppliers(Request $request)
    {
        $text   = trim((string) $request->input('query'));
        $on     = 'from pallet_purchase_orders po where po.supplier_uuid = vendors.uuid and po.deleted_at is null';
        $query  = Supplier::where('vendors.company_uuid', session('company'))->select('vendors.*')
            ->selectRaw("(select count(*) {$on} and po.status in ('approved','sent','ordered','confirmed','partial','partially_received','pending')) as open_orders")->orderByDesc('open_orders')->orderBy('name');
        if ($text !== '') {
            $like = StockControl::like($text);
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('internal_id', 'like', $like)->orWhere('email', 'like', $like));
        }
        if ($request->input('uuid')) {
            $query->where(fn ($where) => $where->where('uuid', $request->input('uuid'))->orWhere('public_id', $request->input('uuid')));
        }
        $rows   = $query->limit(30)->get();
        $onTime = $this->onTime($rows->pluck('uuid'));
        $sells  = ProductSupplier::whereIn('supplier_uuid', $rows->pluck('uuid'))->groupBy('supplier_uuid')->selectRaw('supplier_uuid, max(lead_time_days) as lead_days, max(currency) as currency')->get()->keyBy('supplier_uuid');

        return response()->json($rows->map(function ($row) use ($onTime, $sells) {
            $terms = (array) data_get($row->meta, 'terms', []);

            return ['uuid' => $row->uuid, 'id' => $row->public_id, 'name' => $row->name, 'email' => $row->email, 'currency' => data_get($terms, 'currency') ?: ($sells[$row->uuid]->currency ?? null), 'terms' => $terms + PurchaseReorder::tax($terms), 'payment_terms' => data_get($terms, 'payment_terms'), 'lead_days' => data_get($terms, 'lead_time_days') ?? ($sells[$row->uuid]->lead_days ?? null), 'on_time' => $onTime[$row->uuid] ?? null, 'open_orders' => (int) $row->open_orders, 'is_on_hold' => Purchasing::isOnHold($row), 'contacts' => PurchaseDocument::contacts($row)];
        })->values());
    }

    /** The share of each supplier's finished orders whose last receipt was in time. */
    private function onTime($suppliers)
    {
        return DB::table('pallet_purchase_orders as o')->join('pallet_purchase_order_items as i', 'i.purchase_order_uuid', '=', 'o.uuid')->whereIn('o.supplier_uuid', $suppliers)->whereIn('o.status', ['received', 'closed', 'closed_short'])->whereNull('o.deleted_at')->whereNull('i.deleted_at')->whereNotNull('o.expected_delivery_at')->whereNotNull('i.received_at')
            ->groupBy('o.uuid', 'o.supplier_uuid', 'o.expected_delivery_at')->selectRaw('o.supplier_uuid, date(max(i.received_at)) as at, date(o.expected_delivery_at) as due')->get()->groupBy('supplier_uuid')->map(fn ($rows) => (int) round($rows->filter(fn ($row) => $row->at <= $row->due)->count() / $rows->count() * 100));
    }

    /** GET purchase-orders/receive-into?warehouse=: where the goods may land, its default first. */
    public function receiveInto(Request $request)
    {
        $warehouse = Warehouses::find($request->input('warehouse'));
        $default   = Warehouses::defaultLocation($warehouse, 'receiving');
        $bins      = BinLocation::with('zone')->where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->whereHas('zone', fn ($zone) => $zone->whereIn('type', ['receiving', 'dock', 'staging']))->orderBy('bin_number')->limit(200)->get();
        $bins      = $default ? $bins->reject(fn ($bin) => $bin->uuid === $default->uuid)->prepend($default) : $bins;

        return response()->json(['warehouse' => $warehouse->name, 'default' => $default?->uuid, 'locations' => $bins->map(fn ($bin) => ['uuid' => $bin->uuid, 'name' => $bin->bin_number, 'zone' => $bin->zone?->type])->values()]);
    }

    /** GET purchase-orders/products?supplier=&warehouse=&query=&uuids[]=: products as a line takes them, the supplier's own first. */
    public function products(Request $request)
    {
        $supplier  = $request->input('supplier') ?: null;
        $warehouse = $request->input('warehouse') ?: null;
        $text      = trim((string) $request->input('query'));
        $uuids     = $this->list($request->input('uuids'));
        $query     = Product::without(['category', 'supplier', 'variants', 'files'])->where('pallet_products.company_uuid', session('company'))->where('is_kit', false)->where(fn ($where) => $where->whereNull('status')->orWhere('status', '!=', 'archived'))
            ->select('pallet_products.*')->selectRaw('exists(select 1 from pallet_product_suppliers ps where ps.product_uuid = pallet_products.uuid and ps.supplier_uuid = ? and ps.deleted_at is null) as is_listed', [$supplier]);
        if ($uuids) {
            $query->whereIn('uuid', $uuids);
        } elseif ($text !== '') {
            $like = StockControl::like($text);
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)->orWhereExists(fn ($exists) => $exists->from('pallet_product_suppliers as ps')->whereColumn('ps.product_uuid', 'pallet_products.uuid')->whereNull('ps.deleted_at')->where('ps.supplier_sku', 'like', $like)));
        }
        $rows  = $query->orderByDesc('is_listed')->orderBy('name')->limit($uuids ? 500 : 12)->get();
        $known = PurchaseDocument::supply($rows->pluck('uuid'), $supplier, $warehouse);

        return response()->json($rows->map(fn ($product) => PurchaseDocument::product($product) + $known[$product->uuid])->values());
    }

    /** POST purchase-orders/check: what a draft comes to, who has to agree, and what stands out. Saves nothing. */
    public function check(Request $request)
    {
        $lines  = (array) $request->input('lines', []);
        $totals = Purchasing::totals($lines, (array) $request->input('charges', []));
        $house  = $request->input('warehouse_uuid') ?: null;
        $from   = $request->input('supplier_uuid') ?: null;
        $match  = PurchaseApprovals::match(['total' => $totals['total'], 'currency' => $request->input('currency'), 'warehouse_uuid' => $house, 'supplier_uuid' => $from, 'categories' => Product::whereIn('uuid', array_filter(array_column($lines, 'product_uuid')))->whereNotNull('category_uuid')->pluck('category_uuid')->unique()->values()->all(), 'is_first' => PurchaseApprovals::isFirst($from, $request->input('uuid'))]);

        return response()->json(['totals' => $totals, 'steps' => PurchaseApprovals::withPeople($match['steps']), 'has_rate' => $match['total'] !== null, 'home' => PalletSettings::currency()]);
    }

    /** POST purchase-orders/draft */
    public function store(Request $request)
    {
        return $this->change(fn () => Purchasing::save(null, $request->input('order', [])));
    }

    /** PUT purchase-orders/{id}/draft */
    public function update(Request $request, string $id)
    {
        return $this->change(fn () => Purchasing::save(Purchasing::find($id), $request->input('order', [])));
    }

    /** DELETE purchase-orders/{id}/draft */
    public function destroy(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            Purchasing::discard(Purchasing::find($id));

            return ['deleted' => true];
        });
    }

    /** POST purchase-orders/{id}/duplicate */
    public function duplicate(string $id)
    {
        return $this->change(fn () => Purchasing::duplicate(Purchasing::find($id)));
    }

    /** Runs a change and answers with the order; 409 when somebody else changed it meanwhile. */
    private function change(callable $change)
    {
        try {
            $order = $change();

            return response()->json(['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'status' => Purchasing::stage($order), 'revision' => (int) $order->revision, 'send_error' => $order->send_error]);
        } catch (StaleOrder $stale) {
            return response()->json(['errors' => [$stale->getMessage()], 'is_stale' => true], 409);
        } catch (\Illuminate\Database\QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    /* ── Low stock ──────────────────────────────────────────────────────── */

    /** GET purchase-orders/reorder?warehouse=&supplier= */
    public function reorder(Request $request)
    {
        $lines = collect(PurchaseReorder::lines($request->input('warehouse') ?: null))->when($request->input('supplier'), fn ($rows, $supplier) => $rows->filter(fn ($row) => collect($row['others'])->contains('uuid', $supplier) || ($row['supplier']['uuid'] ?? null) === $supplier));
        $count = DB::table('pallet_products')->where('company_uuid', session('company'))->whereNull('deleted_at')->where(fn ($where) => $where->whereNull('status')->orWhere('status', '!=', 'archived'));

        return response()->json([
            'lines'      => $lines->values(), 'products' => (clone $count)->count(),
            'with_point' => (clone $count)->where(fn ($where) => $where->where('reorder_point', '>', 0)->orWhereExists(fn ($exists) => $exists->from('pallet_product_warehouse_settings as p')->whereColumn('p.product_uuid', 'pallet_products.uuid')->whereNull('p.deleted_at')->where('p.reorder_point', '>', 0)))->count(),
            'warehouses' => Warehouses::query()->without(['place', 'sections', 'zones', 'docks'])->orderBy('name')->get()->map(fn ($house) => ['uuid' => $house->uuid, 'name' => $house->name])->values(),
        ]);
    }

    /** POST purchase-orders/reorder/plan { lines: [{ product_uuid, warehouse_uuid, supplier_uuid, quantity }] } */
    public function plan(Request $request)
    {
        return response()->json(PurchaseReorder::plan((array) $request->input('lines', [])));
    }

    /** POST purchase-orders/bulk { lines, submit }: all the drafts or none */
    public function bulk(Request $request)
    {
        return StockControl::attempt(fn () => ['orders' => PurchaseReorder::create((array) $request->input('lines', []), $request->boolean('submit'))->map(fn ($order) => ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'status' => $order->status])->values()]);
    }

    /* ── One order ──────────────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/document */
    public function show(string $id)
    {
        PurchaseApprovals::expire();

        return response()->json(PurchaseDocument::show(Purchasing::find($id)));
    }

    /** GET purchase-orders/{id}/activity?kind= */
    public function activity(Request $request, string $id)
    {
        $events = collect(PurchaseTimeline::events(Purchasing::find($id)));

        return response()->json(['all' => $events->count(), 'counts' => (object) $events->countBy('kind')->all(), 'events' => $events->when($request->input('kind'), fn ($rows, $kind) => $rows->where('kind', $kind))->take(300)->values()]);
    }

    /** GET purchase-orders/{id}/activity/export */
    public function exportActivity(string $id)
    {
        $order = Purchasing::find($id);
        $rows  = collect(PurchaseTimeline::events($order))->map(fn ($event) => [$event['at'], $event['by'] ?? ($event['is_supplier'] ? 'Supplier' : 'System'), $event['action'], data_get($event, 'meta.comment') ?? $event['why'] ?? collect((array) data_get($event, 'meta.changes'))->map(fn ($row) => PurchaseDocument::sentence($row, $order->currency))->join('; ')]);

        return ProductTimeline::csv(['When', 'Who', 'Event', 'Detail'], $rows, "{$order->order_number}-activity.csv");
    }

    /** POST purchase-orders/{id}/comments { content, mentions: [user uuid] } */
    public function comment(Request $request, string $id)
    {
        $order   = Purchasing::find($id);
        $content = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a comment first.', 422);
        }
        $comment = new Comment(['content' => $content]);
        $comment->forceFill(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $order->uuid, 'subject_type' => PurchaseOrder::class])->save();

        // only people named in the text who belong to this company hear about it
        $named  = (array) $request->input('mentions', []);
        $people = !$named ? collect() : User::whereIn('uuid', $named)->where('uuid', '!=', session('user'))->whereExists(fn ($query) => $query->from('company_users')->whereColumn('company_users.user_uuid', 'users.uuid')->where('company_users.company_uuid', session('company'))->whereNull('company_users.deleted_at'))->get()->filter(fn ($person) => str_contains($content, "@{$person->name}"));
        $people->isNotEmpty() && Notification::send($people, new PurchaseMention($order, $content, (string) DB::table('users')->where('uuid', session('user'))->value('name')));

        return response()->json(['id' => $comment->public_id, 'content' => $comment->content, 'notified' => $people->count()]);
    }

    /** GET purchase-orders/{id}/revisions */
    public function revisions(string $id)
    {
        return response()->json(PurchaseTimeline::revisions(Purchasing::find($id)));
    }

    /** GET purchase-orders/{id}/attachments */
    public function attachments(string $id)
    {
        $order = Purchasing::find($id);

        return response()->json(['document' => $order->sent_at || $order->approved_at ? ['name' => PurchaseMail::fileName($order), 'at' => ($order->sent_at ?? $order->approved_at)?->toIso8601String()] : null, 'files' => PurchaseMail::files($order)]);
    }

    /** PUT purchase-orders/{id}/attachments/{file} { kind?, goes_out? } */
    public function attachment(Request $request, string $id, string $file)
    {
        $order = Purchasing::find($id);
        $file  = File::where('company_uuid', $order->company_uuid)->where('subject_uuid', $order->uuid)->where('uuid', $file)->firstOrFail();
        $meta  = (array) $file->meta;
        if ($request->has('goes_out')) {
            $meta['with_order'] = $request->boolean('goes_out');
        }
        if (in_array($request->input('kind'), ['quote', 'confirmation', 'delivery_note', 'invoice', 'photo', 'file'], true)) {
            $meta['kind']          = $request->input('kind');
            $meta['from_supplier'] = in_array($meta['kind'], ['quote', 'confirmation', 'invoice'], true);
        }
        $file->fill(['meta' => $meta])->save();

        return response()->json(['uuid' => $file->uuid]);
    }

    /** DELETE purchase-orders/{id}/attachments/{file} */
    public function detach(string $id, string $file)
    {
        $order = Purchasing::find($id);
        $file  = File::where('company_uuid', $order->company_uuid)->where('subject_uuid', $order->uuid)->where('uuid', $file)->firstOrFail();
        if (data_get($file->meta, 'receipt')) {
            return response()->error('This belongs to a receipt, so it stays.', 422);
        }
        $file->delete();

        return response()->json(['deleted' => true]);
    }

    /* ── Approval ───────────────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/submission: the rule it falls under, who can approve it, and what to look at first. */
    public function submission(string $id)
    {
        $order = Purchasing::find($id);

        $known = PurchaseDocument::supply($order->items->pluck('product_uuid')->filter()->unique()->values(), $order->supplier_uuid, $order->warehouse_uuid, $order->uuid);
        $low   = $order->items->map(fn ($item) => ['name' => $item->product?->name ?? $item->sku, 'quantity' => (int) $item->quantity, 'minimum' => (int) ($known[$item->product_uuid]['minimum'] ?? 0)])->filter(fn ($line) => $line['quantity'] < $line['minimum'])->values();
        $days  = data_get($order->supplier?->meta, 'terms.lead_time_days') ?? $known->max('lead_days');
        $soon  = $days && $order->expected_delivery_at && $order->expected_delivery_at->startOfDay()->lt(now()->startOfDay()->addDays((int) $days));

        return response()->json(['problems' => PurchaseApprovals::problems($order), 'steps' => PurchaseApprovals::plan($order), 'low' => $low, 'soon' => $soon ? ['days' => (int) $days, 'expected_at' => $order->expected_delivery_at->format('Y-m-d')] : null]);
    }

    /** POST purchase-orders/{id}/submit { approver_uuid, message } */
    public function submit(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseApprovals::submit(Purchasing::find($id), $request->only(['approver_uuid', 'message'])));
    }

    /** POST purchase-orders/submit { ids, message } */
    public function submitMany(Request $request)
    {
        return StockControl::attempt(fn () => ['orders' => DB::transaction(fn () => Purchasing::query()->whereIn('uuid', (array) $request->input('ids', []))->get()->map(fn ($order) => PurchaseApprovals::submit($order, $request->only('message')))->map(fn ($order) => ['number' => $order->order_number, 'status' => $order->status])->values())]);
    }

    /** POST purchase-orders/{id}/approve { comment } */
    public function approve(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseApprovals::approve(Purchasing::find($id), $request->input('comment')));
    }

    /** POST purchase-orders/{id}/reject { reason, comment, keep_earlier, lines } */
    public function reject(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseApprovals::reject(Purchasing::find($id), $request->only(['reason', 'comment', 'keep_earlier', 'lines'])));
    }

    /** POST purchase-orders/{id}/withdraw */
    public function withdraw(string $id)
    {
        return $this->change(fn () => PurchaseApprovals::withdraw(Purchasing::find($id)));
    }

    /** POST purchase-orders/{id}/remind-approver */
    public function remindApprover(string $id)
    {
        return StockControl::attempt(fn () => ['name' => PurchaseApprovals::remind(Purchasing::find($id))]);
    }

    /* ── The supplier ───────────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/email: the email as it starts, with the PDF's contents. */
    public function email(string $id)
    {
        $order = Purchasing::find($id);
        try {
            $size = strlen(PurchaseMail::pdf([$order]));
        } catch (\RuntimeException $none) {
            $size = null;
        }

        return response()->json(['pdf_size' => $size, 'email' => PurchaseMail::draft($order), 'reminder' => Purchasing::isWithSupplier($order) ? PurchaseMail::reminder($order) : null, 'paper' => PurchaseDocument::paper($order), 'refusal' => PurchaseMail::refusal($order)]);
    }

    /** POST purchase-orders/{id}/send */
    public function send(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseMail::send(Purchasing::find($id), $request->only(['to', 'cc', 'reply_to', 'subject', 'message', 'files', 'ask_confirm', 'is_incoming'])));
    }

    /** POST purchase-orders/{id}/mark-sent { is_incoming } */
    public function markSent(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseMail::markSent(Purchasing::find($id), $request->boolean('is_incoming', true)));
    }

    /** POST purchase-orders/{id}/confirm { reference, expected_at, lines, file_uuid } */
    public function confirm(Request $request, string $id)
    {
        return $this->change(fn () => PurchaseMail::confirm(Purchasing::find($id), $request->only(['reference', 'expected_at', 'lines', 'file_uuid'])));
    }

    /** POST purchase-orders/remind { ids, to?, subject?, message? }: says which went and which did not. */
    public function remind(Request $request)
    {
        $orders = Purchasing::query()->whereIn('uuid', (array) $request->input('ids', []))->get();
        $sent   = $failed = [];
        foreach ($orders as $order) {
            try {
                PurchaseMail::remind($order, $orders->count() === 1 ? $request->only(['to', 'subject', 'message']) : []);
                $sent[] = $order->order_number;
            } catch (\RuntimeException $refused) {
                $failed[] = $refused->getMessage();
            }
        }

        return !$sent && $failed ? response()->error(implode(' ', $failed), 422) : response()->json(['sent' => $sent, 'failed' => $failed]);
    }

    /** POST purchase-orders/expected { ids, expected_at, reason } */
    public function expected(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            if (!strtotime((string) $request->input('expected_at'))) {
                throw new \RuntimeException('Pick a date.');
            }
            $orders = Purchasing::query()->whereIn('uuid', (array) $request->input('ids', []))->get()->reject(fn ($order) => in_array($order->status, Purchasing::DONE, true));
            DB::transaction(fn () => $orders->each(fn ($order) => Purchasing::moveExpected($order, $request->input('expected_at'), $request->input('reason'))));

            return ['moved' => $orders->count()];
        });
    }

    /** POST purchase-orders/pdf { ids } */
    public function pdf(Request $request)
    {
        $orders = Purchasing::query()->whereIn('uuid', array_slice((array) $request->input('ids', []), 0, 100))->get();

        try {
            if ($orders->isEmpty()) {
                throw new \RuntimeException('Pick an order first.');
            }
            $name = $orders->count() === 1 ? PurchaseMail::fileName($orders->first()) : 'purchase-orders.pdf';

            return response(PurchaseMail::pdf($orders), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    /* ── Revisions ──────────────────────────────────────────────────────── */

    /** POST purchase-orders/{id}/revision/review: what a revision would change. Saves nothing. */
    public function review(Request $request, string $id)
    {
        return StockControl::attempt(fn () => Purchasing::review(Purchasing::find($id), (array) $request->input('order', [])));
    }

    /** POST purchase-orders/{id}/revision */
    public function revise(Request $request, string $id)
    {
        return $this->change(fn () => Purchasing::revise(Purchasing::find($id), (array) $request->input('order', []))['order']);
    }

    /* ── Settings ───────────────────────────────────────────────────────── */

    /** GET purchase-orders/settings: the purchasing settings, and who the rules point at. */
    public function settings()
    {
        $houses = Warehouse::without(['place', 'sections', 'zones', 'docks'])->where('company_uuid', session('company'))->orderBy('name')->get();

        return response()->json([
            'settings'   => PalletSettings::get('purchasing'), 'rules' => PurchaseApprovals::rules(), 'number' => PalletSettings::get('numbers.purchase_order'), 'next_number' => DB::transaction(fn () => Purchasing::nextNumber()), 'currency' => PalletSettings::currency(), 'notify' => PalletSettings::get('notifications.purchase_approval'),
            'can_edit'   => Access::can('update setting'), 'approvers' => PurchaseApprovals::people()->map(fn ($person) => ['uuid' => $person->uuid, 'name' => $person->name])->values(),
            'warehouses' => $houses->map(fn ($house) => ['uuid' => $house->uuid, 'name' => $house->name])->values(), 'suppliers' => Supplier::where('company_uuid', session('company'))->orderBy('name')->get(['uuid', 'name'])->map(fn ($row) => ['uuid' => $row->uuid, 'name' => $row->name])->values(),
            'categories' => DB::table('categories')->whereIn('uuid', DB::table('pallet_products')->where('company_uuid', session('company'))->whereNotNull('category_uuid')->distinct()->select('category_uuid'))->orderBy('name')->get(['uuid', 'name']),
        ]);
    }

    /** POST purchase-orders/settings/test { total, currency, warehouse_uuid, supplier_uuid, is_first, rules? }: the rules as they stand in the form. */
    public function test(Request $request)
    {
        $match = PurchaseApprovals::match($request->only(['total', 'currency', 'warehouse_uuid', 'supplier_uuid']) + ['is_first' => $request->boolean('is_first'), 'total' => 0], is_array($request->input('rules')) ? PurchaseApprovals::clean($request->input('rules')) : null);

        return response()->json(['steps' => PurchaseApprovals::withPeople($match['steps']), 'has_rate' => $match['total'] !== null]);
    }
}
