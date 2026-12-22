<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Comment;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\CustomerTerm;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\SalesTemplate;
use Fleetbase\Pallet\Notifications\SalesMention;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\Backorders;
use Fleetbase\Pallet\Support\Customers;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Fulfilment;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\OrderAllocation;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\SalesApprovals;
use Fleetbase\Pallet\Support\SalesCancelling;
use Fleetbase\Pallet\Support\SalesDocument;
use Fleetbase\Pallet\Support\SalesMail;
use Fleetbase\Pallet\Support\SalesTimeline;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\StaleOrder;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Selling: the list and its views, writing and placing orders, holding stock for them, short
 * lines, reserving, cancelling. Shipping an order is in SalesOrderController.
 */
class SellingController extends Controller
{
    /* ── The list ───────────────────────────────────────────────────────── */

    private const SORTS = ['number' => 'pallet_sales_orders.order_number', 'customer' => 'c.name', 'warehouse' => 'w.name', 'channel' => 'pallet_sales_orders.channel', 'lines' => 'line_count', 'units' => 'units', 'total' => 'amount', 'ship_by' => 'pallet_sales_orders.expected_delivery_at', 'created' => 'pallet_sales_orders.created_at', 'shipped' => 'l.shipped_at'];

    private const FILTERS = ['channel', 'warehouse', 'customer', 'delivery', 'ship_from', 'ship_to', 'shipped_from', 'shipped_to', 'packed_from', 'packed_to', 'carrier', 'delivery_state', 'query'];

    /** GET sales-orders/table?view=&channel=&warehouse=&ship_from=&ship_to=&query=&sort=&page=&limit= */
    public function index(Request $request)
    {
        Backorders::expire();
        $state = SalesDocument::state();
        $query = $this->asked($request, $state);
        StockControl::sort($query, $request->input('sort'), self::SORTS, '-created');
        $page = $query->orderByDesc('pallet_sales_orders.id')->paginate(min(200, max(1, (int) $request->input('limit', 50))));

        return response()->json([
            'data' => SalesDocument::listed(collect($page->items()), $state),
            'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'channels' => SalesDocument::channels(), 'carriers' => \Fleetbase\Pallet\Models\Shipment::where('company_uuid', session('company'))->whereNotNull('carrier')->distinct()->orderBy('carrier')->pluck('carrier')->all()],
        ]);
    }

    private function asked(Request $request, array $state, ?string $view = null)
    {
        $by = $request->only([...self::FILTERS, ...array_keys(Extensions::all(Extensions::SALES_FILTERS))]) + ['ids' => $this->list($request->input('ids'))];

        return SalesDocument::filter(SalesDocument::view(SalesDocument::rows(), $view ?? $request->input('view'), $state), $by);
    }

    private function list(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : explode(',', (string) $value)));
    }

    /** GET sales-orders/table/counts */
    public function counts(Request $request)
    {
        $state = SalesDocument::state();

        return response()->json(collect([...SalesDocument::VIEWS, ...array_keys(Extensions::all(Extensions::SALES_VIEWS))])->mapWithKeys(fn ($view) => [$view => $this->asked($request, $state, $view)->count()])->all() + ['short_lines' => Backorders::lines($state['entries'])->count()]);
    }

    /** GET sales-orders/table/export */
    public function export(Request $request)
    {
        $state = SalesDocument::state();
        $query = $this->asked($request, $state);
        StockControl::sort($query, $request->input('sort'), self::SORTS, '-created');
        $orders = $query->limit(5000)->get()->keyBy('uuid');
        $more   = Extensions::all(Extensions::SALES_EXPORT);
        $rows   = collect(SalesDocument::listed($orders->values(), $state))->map(fn ($row) => [$row['number'], $row['channel']['label'], $row['customer']['name'] ?? '', $row['warehouse']['name'] ?? '', $row['status'], $row['lines'], $row['units'], $row['short'], $row['currency'], $row['total'] / 100, $row['ship_by'], $row['shipped_at'], $orders[$row['uuid']]->customer_reference_code, substr((string) $row['created_at'], 0, 10), ...array_map(fn ($column) => $column['value']($orders[$row['uuid']]), array_values($more))]);

        return ProductTimeline::csv(['Order', 'Channel', 'Customer', 'Ships from', 'Status', 'Lines', 'Units', 'Short', 'Currency', 'Total', 'Ship by', 'Shipped', 'Customer PO', 'Created', ...array_column($more, 'label')], $rows, 'sales-orders.csv');
    }

    /** GET sales-orders/table/manifest: the packed orders asked for, for whoever collects them */
    public function manifest(Request $request)
    {
        $state = SalesDocument::state();
        $rows  = SalesDocument::listed($this->asked($request, $state, 'packed')->orderBy('pallet_sales_orders.order_number')->limit(500)->get(), $state);
        if (!$rows) {
            return response()->error('Nothing is packed.', 422);
        }

        return response(SalesMail::print('sales-manifest-pdf', ['manifest' => SalesDocument::manifest($rows)]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="manifest-' . now()->format('Y-m-d') . '.pdf"']);
    }

    /** GET sales-orders/short-lines?decision=&covered=&warehouse=&channel=&query=&format=csv */
    public function shortLines(Request $request)
    {
        $by   = $request->only(['decision', 'covered', 'warehouse', 'channel', 'query']) + ['ids' => $this->list($request->input('ids'))];
        $rows = Backorders::rows($by);
        if ($request->input('format') === 'csv') {
            return ProductTimeline::csv(['Order', 'Customer', 'Product', 'SKU', 'Ordered', 'Allocated', 'Short', 'Covered by', 'ETA', 'Decision'], $rows->map(fn ($row) => [$row['order']['number'], $row['customer']['name'] ?? '', $row['product']['name'], $row['sku'], $row['ordered'], $row['allocated'], $row['short'], $row['cover']['order'] ?? '', $row['eta'], $row['decision']['kind'] ?? 'undecided']), 'backorders.csv');
        }

        return response()->json(['data' => $rows, 'summary' => Backorders::summary(Backorders::rows()), 'meta' => ['total' => $rows->count(), 'units' => (int) $rows->sum('short')]]);
    }

    /* ── Writing one ────────────────────────────────────────────────────── */

    /** GET sales-orders/form?order= */
    public function form(Request $request)
    {
        $order = $request->input('order') ? Selling::find($request->input('order')) : null;

        return response()->json([
            'order'       => $order ? SalesDocument::show($order) : null, 'me' => session('user'), 'taxes' => (array) PalletSettings::get('purchasing.taxes', []), 'currency' => PalletSettings::currency(), 'price_lists' => Selling::priceLists(), 'default_warehouse' => Warehouses::defaultUuid(),
            'warehouses'  => Warehouses::query()->without(['place', 'sections', 'zones', 'docks'])->whereNotIn('status', ['closed', 'inactive'])->orderBy('name')->get()->map(fn ($house) => ['uuid' => $house->uuid, 'id' => $house->public_id, 'name' => $house->name])->values(),
            'templates'   => SalesTemplate::where('company_uuid', session('company'))->orderBy('name')->get()->map(fn ($template) => ['uuid' => $template->uuid, 'name' => $template->name, 'data' => $template->data]),
            'rules'       => ['short_rule' => PalletSettings::get('sales.short_rule', 'ask'), 'min_shelf_days' => (int) PalletSettings::get('sales.min_shelf_days', 30)], 'can_approve' => Access::can(SalesApprovals::RIGHT), 'can_allocate' => Access::can('allocate sales-order'),
        ]);
    }

    /** GET sales-orders/customers?query=&uuid= */
    public function customers(Request $request)
    {
        $query = Contact::withOnly([])->where('company_uuid', session('company'))->where('type', 'customer');
        if ($request->input('uuid')) {
            $query = Contact::withOnly([])->where('company_uuid', session('company'))->where('uuid', $request->input('uuid'));
        } elseif (trim((string) $request->input('query')) !== '') {
            $like = StockControl::like($request->input('query'));
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('internal_id', 'like', $like));
        }
        $rows  = $query->orderBy('name')->limit(20)->get();
        $terms = CustomerTerm::where('company_uuid', session('company'))->whereIn('customer_uuid', $rows->pluck('uuid'))->get()->keyBy('customer_uuid');

        return response()->json($rows->map(fn ($row) => SalesDocument::customer($row, $terms[$row->uuid] ?? null))->values());
    }

    /** POST sales-orders/customers { name, email, phone, note, address: { line, line2, city, postcode, country } }: a new customer, kept where Fleetbase keeps them. */
    public function addCustomer(Request $request)
    {
        return StockControl::attempt(fn () => Customers::create($request->only(['name', 'email', 'phone', 'note', 'address'])));
    }

    /** PUT sales-orders/customers/{customer} { name, email, phone, note, address }: its contact details, corrected. */
    public function saveCustomer(Request $request, string $customer)
    {
        return StockControl::attempt(fn () => Customers::update($customer, $request->only(['name', 'email', 'phone', 'note', 'address'])));
    }

    /** PUT sales-orders/customers/{customer}/terms { price_list, credit_limit, min_shelf_days, allow_partial, delivery_method } */
    public function terms(Request $request, string $customer)
    {
        return StockControl::attempt(function () use ($request, $customer) {
            $this->need(SalesApprovals::RIGHT);
            $contact = Contact::withOnly([])->where('company_uuid', session('company'))->where('uuid', $customer)->firstOrFail();
            $number  = fn ($key) => is_numeric($request->input($key)) ? max(0, (float) $request->input($key)) : null;
            $terms   = CustomerTerm::firstOrNew(['company_uuid' => session('company'), 'customer_uuid' => $contact->uuid]);
            $terms->fill([
                'price_list'    => $request->input('price_list') ?: null, 'credit_limit' => $number('credit_limit'), 'currency' => PalletSettings::currency(), 'min_shelf_days' => $number('min_shelf_days'),
                'allow_partial' => $request->boolean('allow_partial', true), 'delivery_method' => in_array($request->input('delivery_method'), Selling::METHODS, true) ? $request->input('delivery_method') : null,
            ])->save();

            return SalesDocument::customer($contact, $terms);
        });
    }

    /** PUT sales-orders/price-lists { lists: [{ name, discount }] } */
    public function priceLists(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            $this->need('update setting');
            PalletSettings::save(['sales' => ['price_lists' => (array) $request->input('lists', [])]]);

            return ['price_lists' => Selling::priceLists()];
        });
    }

    private function need(string $permission): void
    {
        if ($why = Access::refusal($permission)) {
            throw new \RuntimeException($why);
        }
    }

    /** GET sales-orders/products?warehouse=&price_list=&query=&uuids[]= */
    public function products(Request $request)
    {
        $text  = trim((string) $request->input('query'));
        $uuids = $this->list($request->input('uuids'));
        $query = Product::withOnly(['variants'])->where('company_uuid', session('company'))->where(fn ($where) => $where->whereNull('status')->orWhereNotIn('status', ['archived', 'draft']));
        if ($uuids) {
            $query->whereIn('uuid', $uuids);
        } elseif ($text !== '') {
            $like = StockControl::like($text);
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)->orWhereHas('variants', fn ($variant) => $variant->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)));
        }

        return response()->json(SalesDocument::products($query->orderBy('name')->limit($uuids ? 500 : 12)->get(), $request->input('warehouse') ?: null, $request->input('price_list') ?: null));
    }

    /** GET sales-orders/short?product=&variant=&warehouse=&units=: where a short product is, who holds it, and what could go instead. */
    public function short(Request $request)
    {
        $product = Product::withOnly(['variants'])->where('company_uuid', session('company'))->where('uuid', $request->input('product'))->firstOrFail();
        $variant = $request->input('variant') ?: null;
        $units   = (int) $request->input('units');
        $house   = $request->input('warehouse') ?: null;
        $have    = SalesDocument::availability([['product_uuid' => $product->uuid, 'variant_uuid' => $variant]], $house)["{$product->uuid}|{$variant}"];
        $held    = InventoryReservation::withOnly(['salesOrder' => fn ($query) => $query->withOnly([])])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->where('variant_uuid', $variant)->where('status', 'active')->orderByDesc('quantity')->get()->groupBy('warehouse_uuid');
        $line    = new SalesOrderItem(['product_uuid' => $product->uuid, 'variant_uuid' => $variant, 'unit_price' => Selling::price($product, $product->variants->firstWhere('uuid', $variant), $request->input('price_list'))]);
        $line->setRelation('product', $product)->setRelation('salesOrder', new SalesOrder(['price_list' => $request->input('price_list')]));
        $places = collect(Backorders::free($product->uuid, $variant))->map(fn ($row) => ['holders' => ($held[$row['uuid']] ?? collect())->map(fn ($hold) => $hold->salesOrder?->order_number ?? $hold->number)->filter()->unique()->take(2)->values()->all(), 'is_here' => $row['uuid'] === $house] + $row);
        // what older orders wait for is spoken for, held or not
        $places = $places->map(fn ($row) => ['free' => $row['is_here'] ? $have['free'] : (int) (collect($have['elsewhere'])->firstWhere('uuid', $row['uuid'])['free'] ?? 0)] + $row)->sortByDesc('is_here')->values();

        return response()->json(['places' => $places, 'incoming' => $have['incoming'], 'free' => $have['free'], 'substitutes' => $units > 0 ? Backorders::substitutes($line, $house, $units - $have['free'], $request->input('query')) : []]);
    }

    /** POST sales-orders/check { order }: what it comes to, the credit it takes and the availability of its lines. Saves nothing. */
    public function check(Request $request)
    {
        $order  = (array) $request->input('order', []);
        $lines  = (array) data_get($order, 'lines', []);
        $totals = Selling::totals($lines, data_get($order, 'shipping'));
        $have   = SalesDocument::availability($lines, data_get($order, 'warehouse_uuid') ?: null, $request->input('uuid'));

        return response()->json(['totals' => $totals, 'credit' => Selling::credit(data_get($order, 'customer_uuid') ?: null, $totals['total'], data_get($order, 'currency'), $request->input('uuid')), 'availability' => (object) $have]);
    }

    /** POST sales-orders/preview { order, uuid? }: what creating and allocating it would write. Everything is rolled back. */
    public function preview(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            DB::beginTransaction();
            try {
                $order = Selling::save($request->input('uuid') ? Selling::find($request->input('uuid')) : null, $request->input('order', []));
                if ($problems = Selling::problems($order)) {
                    return ['problems' => $problems];
                }
                $order = Selling::place($order);
                $plan  = OrderAllocation::plan($order);

                return ['number' => $order->order_number, 'problems' => [], 'plan' => $plan, 'short_rule' => $order->short_rule, 'total' => (float) $order->total, 'currency' => $order->currency, 'warehouse' => $order->warehouse?->name, 'contact' => Backorders::contact($order)];
            } finally {
                DB::rollBack();
            }
        });
    }

    /** POST sales-orders/draft { order, place?, allocate?, tell? } */
    public function store(Request $request)
    {
        return $this->write($request, null);
    }

    /** PUT sales-orders/{id}/draft { order, place?, allocate?, tell? } */
    public function update(Request $request, string $id)
    {
        return $this->write($request, Selling::find($id));
    }

    private function write(Request $request, ?SalesOrder $order)
    {
        return $this->change(function () use ($request, $order) {
            $done  = null;
            $saved = DB::transaction(function () use ($request, $order, &$done) {
                $saved = Selling::save($order, (array) $request->input('order', []));
                if ($request->boolean('place')) {
                    $saved = Selling::place($saved);
                    if ($request->boolean('allocate')) {
                        $this->need('allocate sales-order');
                        $done = OrderAllocation::allocate($saved);
                    }
                }

                return $saved->fresh();
            });
            $told = $request->boolean('tell') ? SalesMail::confirm($saved, $order && $order->status !== 'draft') : null;

            return [$saved, ['allocated' => $done, 'told' => $told]];
        });
    }

    /** POST sales-orders/{id}/review { order }: what saving an edit would change. */
    public function review(Request $request, string $id)
    {
        return $this->guarded(fn () => Selling::review(Selling::find($id), (array) $request->input('order', [])));
    }

    /** DELETE sales-orders/{id}/draft */
    public function destroy(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            Selling::discard(Selling::find($id));

            return ['deleted' => true];
        });
    }

    /** POST sales-orders/{id}/place { allocate? } */
    public function place(Request $request, string $id)
    {
        return $this->change(fn () => DB::transaction(function () use ($request, $id) {
            $order = Selling::place(Selling::find($id));
            $request->boolean('allocate') && $this->need('allocate sales-order');

            return [$order, ['allocated' => $request->boolean('allocate') ? OrderAllocation::allocate($order) : null]];
        }));
    }

    /** POST sales-orders/{id}/duplicate */
    public function duplicate(string $id)
    {
        return $this->change(fn () => Selling::duplicate(Selling::find($id)));
    }

    /** POST sales-orders/{id}/hold { reason } */
    public function hold(Request $request, string $id)
    {
        return $this->change(fn () => Selling::hold(Selling::find($id), $request->input('reason')));
    }

    /** POST sales-orders/{id}/resume */
    public function resume(string $id)
    {
        return $this->change(fn () => Selling::resume(Selling::find($id)));
    }

    /** POST sales-orders/templates { name, data } */
    public function saveTemplate(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            $name = trim((string) $request->input('name'));
            if ($name === '') {
                throw new \RuntimeException('Give the template a name.');
            }
            $data     = Arr::only((array) $request->input('data', []), ['customer_uuid', 'contact', 'ship_to', 'bill_to', 'warehouse_uuid', 'price_list', 'delivery_method', 'priority', 'allocation_rule', 'allow_partial', 'short_rule', 'shipping', 'customer_note', 'lines']);
            $template = SalesTemplate::updateOrCreate(['company_uuid' => session('company'), 'name' => $name], ['data' => $data, 'created_by_uuid' => session('user')]);

            return ['uuid' => $template->uuid, 'name' => $template->name, 'data' => $template->data];
        });
    }

    /** DELETE sales-orders/templates/{template} */
    public function removeTemplate(string $template)
    {
        SalesTemplate::where('company_uuid', session('company'))->where('uuid', $template)->firstOrFail()->delete();

        return response()->json(['deleted' => true]);
    }

    /* ── Answers ────────────────────────────────────────────────────────── */

    /** Runs a change and answers with the order; 409 when somebody else changed it meanwhile. */
    private function change(callable $change)
    {
        return $this->guarded(function () use ($change) {
            $done           = $change();
            [$order, $more] = is_array($done) ? $done : [$done, []];

            return ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'status' => $order->status] + $more;
        });
    }

    private function guarded(callable $change)
    {
        try {
            return response()->json($change());
        } catch (StaleOrder $stale) {
            return response()->json(['errors' => [$stale->getMessage()], 'is_stale' => true], 409);
        } catch (\Illuminate\Database\QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    /* ── One order ──────────────────────────────────────────────────────── */

    /** GET sales-orders/{id}/document */
    public function show(string $id)
    {
        return response()->json(SalesDocument::show(Selling::find($id)));
    }

    /** GET sales-orders/{id}/activity?kind=&format=csv */
    public function activity(Request $request, string $id)
    {
        $order  = Selling::find($id);
        $events = collect(SalesTimeline::events($order));
        if ($request->input('format') === 'csv') {
            return ProductTimeline::csv(['When', 'Who', 'Event', 'Detail'], $events->map(fn ($event) => [$event['at'], $event['by'] ?? 'System', $event['action'], data_get($event, 'meta.comment') ?? $event['why'] ?? (data_get($event, 'meta.units') ? data_get($event, 'meta.units') . ' units' : '')]), "{$order->order_number}-activity.csv");
        }
        $added = $events->where('is_ext', true)->unique('kind')->map(fn ($event) => ['key' => $event['kind'], 'label' => $event['label'] ?? $event['kind']])->values();

        return response()->json(['all' => $events->count(), 'counts' => (object) $events->countBy('kind')->all(), 'groups' => $added, 'events' => $events->when($request->input('kind'), fn ($rows, $kind) => $rows->where('kind', $kind))->take(300)->values()]);
    }

    /** POST sales-orders/{id}/comments { content, mentions: [user uuid] } */
    public function comment(Request $request, string $id)
    {
        $order   = Selling::find($id);
        $content = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a comment first.', 422);
        }
        $comment = new Comment(['content' => $content]);
        $comment->forceFill(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $order->uuid, 'subject_type' => SalesOrder::class])->save();

        // only people named in the text who belong to this company hear about it
        $named  = (array) $request->input('mentions', []);
        $people = !$named ? collect() : User::whereIn('uuid', $named)->where('uuid', '!=', session('user'))->whereExists(fn ($query) => $query->from('company_users')->whereColumn('company_users.user_uuid', 'users.uuid')->where('company_users.company_uuid', session('company'))->whereNull('company_users.deleted_at'))->get()->filter(fn ($person) => str_contains($content, "@{$person->name}"));
        $people->isNotEmpty() && Notification::send($people, new SalesMention($order, $content, (string) DB::table('users')->where('uuid', session('user'))->value('name')));

        return response()->json(['id' => $comment->public_id, 'content' => $comment->content, 'notified' => $people->count()]);
    }

    /** POST sales-orders/pdf { ids } */
    public function pdf(Request $request)
    {
        $orders = Selling::query()->whereIn('uuid', array_slice((array) $request->input('ids', []), 0, 100))->get();
        if ($orders->isEmpty()) {
            return response()->error('Pick an order to print.', 422);
        }
        try {
            $pdf = SalesMail::pdf($orders);
        } catch (\RuntimeException $none) {
            return response()->error($none->getMessage(), 422);
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . ($orders->count() === 1 ? $orders->first()->order_number : 'sales-orders') . '.pdf"']);
    }

    /* ── Holding stock ──────────────────────────────────────────────────── */

    /** POST sales-orders/{id}/plan { rule, min_shelf_days, respect_earlier, use_others, again, takes, anyway, lines }: writes nothing. */
    public function plan(Request $request, string $id)
    {
        $order = Selling::find($id);
        $items = $order->items->keyBy('uuid');

        return response()->json(OrderAllocation::plan($order, $this->choices($request)) + ['refusal' => Access::refusal('allocate sales-order') ?? OrderAllocation::refusal($order), 'default_days' => OrderAllocation::shelfDays($order), 'short_rule' => $order->short_rule ?: PalletSettings::get('sales.short_rule', 'ask'), 'decisions' => (object) $items->map(fn ($item) => Backorders::shown($item->decision))->filter()->all()]);
    }

    private function choices(Request $request): array
    {
        $with = array_filter($request->only(['rule', 'min_shelf_days', 'takes', 'anyway', 'lines', 'expected', 'short']), fn ($value) => $value !== null);
        foreach (['respect_earlier', 'use_others', 'again'] as $flag) {
            $request->has($flag) && $with[$flag] = $request->boolean($flag);
        }

        return $with;
    }

    /** POST sales-orders/{id}/allocate: what plan takes, and expected, short */
    public function allocate(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $this->need('allocate sales-order');

            return OrderAllocation::allocate(Selling::find($id), $this->choices($request));
        });
    }

    /** POST sales-orders/allocate { ids }: oldest first; says what each got and which were refused. */
    public function allocateMany(Request $request)
    {
        return $this->guarded(function () use ($request) {
            $this->need('allocate sales-order');
            $done = $failed = [];
            foreach (Selling::query()->whereIn('uuid', (array) $request->input('ids', []))->orderBy('created_at')->orderBy('id')->get() as $order) {
                $house = $order->warehouse;
                try {
                    if ($house && ($why = Warehouses::refusal($house, 'pick'))) {
                        throw new \RuntimeException($why);
                    }
                    $done[] = ['uuid' => $order->uuid, 'number' => $order->order_number] + OrderAllocation::allocate($order);
                } catch (\Illuminate\Database\QueryException $broken) {
                    throw $broken;
                } catch (\RuntimeException $refused) {
                    $failed[] = ['number' => $order->order_number, 'why' => $refused->getMessage()];
                }
            }

            return ['done' => $done, 'failed' => $failed, 'held' => array_sum(array_column($done, 'held')), 'short' => array_sum(array_column($done, 'short'))];
        });
    }

    /** POST sales-orders/{id}/release { holds?: [uuid], reason? }: the holds named, or all that nobody picks yet. */
    public function release(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $this->need('allocate sales-order');
            $order = Selling::find($id);

            return DB::transaction(function () use ($request, $order) {
                $named = (array) $request->input('holds', []);
                $holds = OrderAllocation::holdsOf($order)->when($named, fn ($rows) => $rows->whereIn('uuid', $named), fn ($rows) => $rows->whereNull('pick_list_uuid'));
                if ($holds->isEmpty()) {
                    throw new \RuntimeException('Nothing here can be released.');
                }
                $units = 0;
                foreach ($holds as $hold) {
                    $units += (int) $hold->quantity;
                    Holds::release($hold, null, $request->input('reason') ?: "Released on {$order->order_number}");
                }
                Selling::log($order, 'Released', 'stock', ['units' => $units, 'numbers' => $holds->pluck('number')->values()->all()], $request->input('reason'));

                return ['units' => $units, 'holds' => $holds->count()];
            });
        });
    }

    /* ── Short lines ────────────────────────────────────────────────────── */

    private function item(SalesOrder $order, ?string $item): SalesOrderItem
    {
        return $order->items->firstWhere('uuid', $item) ?? abort(404, 'That line could not be found.');
    }

    /** GET sales-orders/{id}/decision?item=&query= */
    public function decision(Request $request, string $id)
    {
        $order = Selling::find($id);
        $item  = $this->item($order, $request->input('item'));
        $shown = Backorders::options($order, $item);
        if ($request->input('query')) {
            $shown['substitutes'] = Backorders::substitutes($item, $order->warehouse_uuid, $shown['line']['short'], $request->input('query'));
        }

        return response()->json($shown + ['refusal' => Access::refusal('allocate sales-order'), 'cancel_refusal' => Access::refusal('cancel sales-order')]);
    }

    /** POST sales-orders/{id}/decide { item, kind, ship_by, warehouse_uuid, product_uuid, variant_uuid, ask, reason } */
    public function decide(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $this->need('allocate sales-order');
            $order = Selling::find($id);

            return Backorders::decide($order, $this->item($order, $request->input('item')), $request->only(['kind', 'ship_by', 'warehouse_uuid', 'product_uuid', 'variant_uuid', 'ask', 'reason']));
        });
    }

    /** POST sales-orders/{id}/substitute { item, answer: approve|withdraw|decline } */
    public function substitute(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $this->need('allocate sales-order');
            $order = Selling::find($id);
            $item  = $this->item($order, $request->input('item'));
            if ($request->input('answer') === 'approve') {
                return Backorders::agree($order, $item);
            }

            return ['item' => Backorders::takeBack($order, $item, $request->input('answer') === 'decline' ? 'declined' : 'withdrawn')->uuid];
        });
    }

    /** POST sales-orders/{id}/transfer */
    public function transfer(string $id)
    {
        return $this->guarded(function () use ($id) {
            $this->need('allocate sales-order');

            return ['transfers' => Backorders::transfer(Selling::find($id))];
        });
    }

    /* ── Reserving and approval ─────────────────────────────────────────── */

    /** GET sales-orders/{id}/reservable */
    public function reservable(string $id)
    {
        return response()->json(SalesApprovals::reservable(Selling::find($id)));
    }

    /** POST sales-orders/{id}/reserve { lines: { item: units }, hours, note, ask } */
    public function reserve(Request $request, string $id)
    {
        return $this->guarded(fn () => SalesApprovals::reserve(Selling::find($id), ['ask' => $request->boolean('ask')] + $request->only(['lines', 'hours', 'note'])));
    }

    /** POST sales-orders/{id}/credit { why }: ask for an order to go over the credit limit. */
    public function credit(Request $request, string $id)
    {
        return $this->guarded(fn () => SalesApprovals::shown(SalesApprovals::askCredit(Selling::find($id), $request->input('why'))));
    }

    /** POST sales-orders/{id}/approval { answer: approve|reject|withdraw, reason } */
    public function approval(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $order = Selling::find($id);
            if ($request->input('answer') === 'withdraw') {
                Fulfilment::allow('update sales-order');
                SalesApprovals::withdraw($order);

                return ['status' => 'withdrawn'];
            }

            return ['status' => SalesApprovals::decide($order, $request->input('answer') === 'approve', $request->input('reason'))->status];
        });
    }

    /* ── Cancelling ─────────────────────────────────────────────────────── */

    /** GET sales-orders/{id}/cancellable */
    public function cancellable(string $id)
    {
        $order = Selling::find($id);

        return response()->json(['lines' => SalesCancelling::lines($order), 'reasons' => SalesCancelling::REASONS, 'refusal' => SalesCancelling::refusal($order) ?? Access::refusal('cancel sales-order'), 'contact' => Backorders::contact($order), 'number' => $order->order_number, 'currency' => $order->currency ?: PalletSettings::currency()]);
    }

    /** POST sales-orders/{id}/cancel-units { units?: { item: units }, reason, note, picked: return|keep, tell, dry_run } */
    public function cancelUnits(Request $request, string $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $order = Selling::find($id);
            $data  = array_filter($request->only(['units', 'reason', 'note', 'picked']), fn ($value) => $value !== null) + ['tell' => $request->boolean('tell')];
            if ($request->boolean('dry_run')) {
                return SalesCancelling::preview($order, $data);
            }
            if (empty($data['reason'])) {
                throw new \RuntimeException('Say why it is cancelled.');
            }

            return SalesCancelling::cancel($order, $data);
        });
    }

    /** POST sales-orders/{id}/put-back { task } */
    public function putBack(Request $request, string $id)
    {
        return $this->change(fn () => SalesCancelling::putBack(Selling::find($id), (string) $request->input('task')));
    }
}
