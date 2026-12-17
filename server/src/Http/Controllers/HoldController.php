<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CountPlans;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reservations by state, making a hold, letting it go, and putting it on a pick list. */
class HoldController extends Controller
{
    private const TABLE = 'pallet_inventory_reservations';
    private const WITH  = ['product', 'warehouse', 'inventory.binLocation', 'inventory.batch', 'salesOrder', 'pickList'];

    private function listed(Request $request, ?string $view)
    {
        $query = Holds::only(InventoryReservation::query()->with(self::WITH)->where(self::TABLE . '.company_uuid', session('company')), $view);
        $query->when($request->input('warehouse'), fn ($where, $warehouse) => $where->where('warehouse_uuid', $warehouse))->when($request->input('product'), fn ($where, $product) => $where->where('product_uuid', $product))->when($request->input('type'), fn ($where, $type) => $where->whereIn('type', (array) $type));
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('number', 'like', $like)->orWhere(self::TABLE . '.public_id', 'like', $like)->orWhere('note', 'like', $like)
                ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)->orWhere('sku', 'like', $like))->orWhereHas('salesOrder', fn ($order) => $order->where('order_number', 'like', $like)->orWhere('public_id', 'like', $like)));
        }

        return $query;
    }

    /** GET holds?view&query&warehouse&product&type&sort */
    public function index(Request $request)
    {
        $query = $this->listed($request, $request->input('view'));
        StockControl::sort($query, $request->input('sort'), ['number' => 'number', 'quantity' => 'quantity', 'expires_at' => 'expires_at', 'created_at' => 'created_at'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($hold) => $this->row($hold));
    }

    private function row(InventoryReservation $hold): array
    {
        $lot = Holds::lotOf($hold);

        return [
            'uuid'      => $hold->uuid, 'public_id' => $hold->public_id, 'number' => $hold->number ?: $hold->public_id, 'state' => Holds::state($hold), 'type' => $hold->type === 'soft' ? 'soft' : 'hard', 'quantity' => (int) $hold->quantity,
            'product'   => $hold->product ? StockControl::product($hold->product) : null, 'variant' => $hold->variant?->name, 'warehouse' => $hold->warehouse ? ['uuid' => $hold->warehouse->uuid, 'name' => $hold->warehouse->name] : null,
            'lot'       => $lot, 'any_lot' => !$hold->batch_uuid && !$lot, 'location' => $hold->inventory?->binLocation?->bin_number, 'against' => $this->against($hold), 'expires_at' => StockControl::at($hold->expires_at), 'created_at' => StockControl::at($hold->created_at), 'released_at' => StockControl::at($hold->released_at), 'release_reason' => $hold->release_reason,
            'pick_list' => $hold->pickList ? ['id' => $hold->pickList->public_id, 'number' => $hold->pickList->pick_list_number] : null, 'note' => $hold->note,
        ];
    }

    /** What it is held for, in plain words when another extension made it. */
    private function against(InventoryReservation $hold): array
    {
        $order = $hold->salesOrder;
        if ($hold->sales_order_uuid) {
            return ['kind' => $order?->status === 'draft' ? 'quote' : 'sales-order', 'id' => $order?->public_id, 'name' => $order?->order_number ?: $order?->public_id, 'status' => $order?->status];
        }
        if ($hold->stock_transfer_uuid) {
            $transfer = StockTransfer::withOnly([])->where('uuid', $hold->stock_transfer_uuid)->first();

            return ['kind' => 'transfer', 'id' => $transfer?->public_id, 'name' => $transfer?->transfer_number, 'status' => $transfer?->status];
        }
        if ($hold->customer_uuid) {
            return ['kind' => 'customer', 'id' => null, 'name' => Contact::withTrashed()->where('uuid', $hold->customer_uuid)->value('name'), 'status' => null];
        }
        $source = data_get($hold->meta, 'source');
        if ($source && $source !== 'pallet') {
            return ['kind' => 'source', 'id' => null, 'name' => data_get($hold->meta, 'source_label') ?: Str::headline((string) $source), 'status' => null];
        }

        return ['kind' => $hold->held_for && $hold->held_for !== 'transfer' ? 'named' : 'manual', 'id' => null, 'name' => $hold->held_for, 'status' => null];
    }

    /** GET holds/counts: the tabs, and what is reserved per warehouse. */
    public function counts(Request $request)
    {
        $views = ['all' => $this->listed($request, null)->count()];
        foreach (Holds::STATES as $state) {
            $views[$state] = $this->listed($request, $state)->count();
        }
        $open = $this->listed($request, null)->where(self::TABLE . '.status', 'active')->get()->groupBy('warehouse_uuid')->map(function ($set) {
            $in = fn (array $states, ?string $type = null) => (int) $set->filter(fn ($hold) => in_array(Holds::state($hold), $states) && (!$type || ($hold->type === 'soft' ? 'soft' : 'hard') === $type))->sum('quantity');

            return ['warehouse' => $set->first()->warehouse?->name, 'hard' => $in(['active', 'expiring'], 'hard'), 'soft' => $in(['active', 'expiring'], 'soft'), 'allocated' => $in(['allocated']), 'stale' => $in(['stale'])];
        })->values();

        return response()->json(['views' => $views, 'reserved' => $open, 'job' => Holds::lastRun()]);
    }

    public function export(Request $request)
    {
        $rows = $this->listed($request, $request->input('view'))->orderByDesc('id')->limit(5000)->get()->map(fn ($hold) => $this->row($hold))->map(fn ($row) => [$row['number'], $row['product']['name'] ?? '', $row['warehouse']['name'] ?? '', $row['lot']['number'] ?? '', $row['quantity'], $row['against']['name'] ?? '', $row['type'], $row['expires_at'], $row['state'], $row['release_reason'], $row['created_at']]);

        return ProductTimeline::csv(['Reservation', 'Product', 'Warehouse', 'Lot', 'Quantity', 'Against', 'Type', 'Expires', 'Status', 'Reason', 'Created'], $rows, 'reservations.csv');
    }

    /* ── Making one ───────────────────────────────────────────────────── */

    private function record(string $model, ?string $id)
    {
        return $id ? $model::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
    }

    /** POST holds/preview {product, variant, warehouse, lot, quantity, type} */
    public function preview(Request $request)
    {
        $product   = $this->record(Product::class, $request->input('product'));
        $warehouse = $this->record(Warehouse::class, $request->input('warehouse'));
        if (!$product || !$warehouse) {
            return response()->error('Choose a product and a warehouse.', 422);
        }
        $variant  = $request->input('variant') ?: null;
        $lot      = $this->record(Batch::class, $request->input('lot'));
        $quantity = max(0, (int) $request->input('quantity'));
        $rows     = Inventory::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->where('variant_uuid', $variant)->where('warehouse_uuid', $warehouse->uuid)->when($lot, fn ($query) => $query->where('batch_uuid', $lot->uuid))->get();
        $usable   = $rows->whereIn('status', StockControl::USABLE);
        $holds    = InventoryReservation::where('status', 'active')->whereIn('inventory_uuid', $rows->pluck('uuid'))->get();
        $soft     = (int) $holds->where('type', 'soft')->sum('quantity');
        $reserved = (int) $usable->sum('reserved_quantity');
        $free     = (int) Holds::rows($product->uuid, $variant, $warehouse->uuid, $lot?->uuid)->sum('available_quantity');
        $room     = $free + ($request->input('type') === 'hard' && !$lot ? Holds::couldGive($product->uuid, $variant, $warehouse->uuid) : 0);

        return response()->json([
            'on_hand'  => (int) $rows->sum('quantity'), 'hard' => max(0, $reserved - min($soft, $reserved)), 'soft' => min($soft, $reserved), 'quarantined' => (int) $rows->whereNotIn('status', StockControl::USABLE)->sum('quantity'), 'available' => $free,
            'fits'     => $quantity > 0 && $quantity <= $room, 'gives_way' => max(0, min($quantity, $room) - $free), 'room' => $room, 'never_ok' => Warehouses::refusal($warehouse, 'adjust') === null,
            'lots'     => Batch::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->whereIn('uuid', Inventory::where('warehouse_uuid', $warehouse->uuid)->where('available_quantity', '>', 0)->whereNotNull('batch_uuid')->select('batch_uuid'))->get()->map(fn ($batch) => ['uuid' => $batch->uuid, 'number' => $batch->batch_number, 'expires' => StockControl::at($batch->expiry_date_at)]),
            'variants' => ProductVariant::where('product_uuid', $product->uuid)->get(['uuid', 'name', 'sku']),
        ]);
    }

    /** GET holds/subjects?kind=order|quote|customer&query */
    public function subjects(Request $request)
    {
        $like = StockControl::like((string) $request->input('query'));
        if ($request->input('kind') === 'customer') {
            return response()->json(Contact::where('company_uuid', session('company'))->where('name', 'like', $like)->orderBy('name')->limit(20)->get()->map(fn ($contact) => ['uuid' => $contact->uuid, 'name' => $contact->name, 'sub' => $contact->email]));
        }
        $draft = $request->input('kind') === 'quote';

        return response()->json(SalesOrder::withOnly(['customer'])->where('company_uuid', session('company'))->when($draft, fn ($query) => $query->where('status', 'draft'), fn ($query) => $query->whereNotIn('status', [...SalesOrder::ENDED, 'draft']))
            ->where(fn ($query) => $query->where('order_number', 'like', $like)->orWhere('public_id', 'like', $like)->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $like)))->orderByDesc('id')->limit(20)->get()
            ->map(fn ($order) => ['uuid' => $order->uuid, 'name' => $order->order_number ?: $order->public_id, 'sub' => $order->customer?->name, 'valid_until' => StockControl::at(data_get($order->meta, 'valid_until') ?? $order->expected_delivery_at)]));
    }

    /** POST holds */
    public function store(Request $request)
    {
        $product   = $this->record(Product::class, $request->input('product'));
        $warehouse = $this->record(Warehouse::class, $request->input('warehouse'));
        $quantity  = (int) $request->input('quantity');
        if (!$product || !$warehouse || $quantity < 1) {
            return response()->error('A hold needs a product, a warehouse and a quantity of 1 or more.', 422);
        }
        $variant = $request->input('variant') ?: null;
        if ($variant && !ProductVariant::where('product_uuid', $product->uuid)->where('uuid', $variant)->exists()) {
            return response()->error('That variant belongs to another product.', 422);
        }
        if (!$variant && $product->has_variants) {
            return response()->error('Choose which variant to hold.', 422);
        }
        if ($why = Warehouses::refusal($warehouse, 'move')) {
            return response()->error($why, 422);
        }
        $expires = $request->input('expires_at') ? Carbon::parse($request->input('expires_at')) : null;
        if ($expires?->isPast()) {
            return response()->error('The hold would already be over. Choose a later time.', 422);
        }
        if (!$expires && ($why = Warehouses::refusal($warehouse, 'adjust'))) {
            return response()->error('Only people who can adjust stock there may hold it without an end. Choose when it expires.', 422);
        }
        $lot = $this->record(Batch::class, $request->input('lot'));
        if ($request->input('lot') && !$lot) {
            return response()->error('That lot was not found.', 422);
        }
        $order    = in_array($request->input('against'), ['order', 'quote']) ? $this->record(SalesOrder::class, $request->input('subject')) : null;
        $customer = $request->input('against') === 'customer' ? $this->record(Contact::class, $request->input('subject')) : null;
        if (in_array($request->input('against'), ['order', 'quote', 'customer']) && !$order && !$customer) {
            return response()->error('Choose who or what it is for, or hold it against nothing.', 422);
        }
        if ($order && in_array($order->status, SalesOrder::ENDED)) {
            return response()->error("{$order->order_number} is {$order->status}, so nothing needs holding for it.", 422);
        }

        return StockControl::attempt(fn () => ['holds' => collect(Holds::hold([
            'product_uuid'     => $product->uuid, 'variant_uuid' => $variant, 'warehouse_uuid' => $warehouse->uuid, 'batch_uuid' => $lot?->uuid, 'quantity' => $quantity, 'type' => $request->input('type') === 'soft' ? 'soft' : 'hard', 'expires_at' => $expires, 'note' => $request->input('note'),
            'sales_order_uuid' => $order?->uuid, 'customer_uuid' => $customer?->uuid, 'customer_type' => $customer ? Contact::class : null, 'label' => $order ? ($order->order_number ?: $order->public_id) : 'a hard hold',
        ]))->map(fn ($hold) => $this->row($hold->load(self::WITH)))]);
    }

    /* ── One hold ─────────────────────────────────────────────────────── */

    private function find(string $id): InventoryReservation
    {
        return InventoryReservation::with(self::WITH)->where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }

    public function show(string $id)
    {
        return response()->json($this->document($this->find($id)));
    }

    private function document(InventoryReservation $hold): array
    {
        $row   = $hold->inventory;
        $order = $hold->salesOrder;
        $done  = $order ? DB::table('pallet_stock_transactions')->where('meta->sales_order_uuid', $order->uuid)->whereIn('transaction_type', ProductTimeline::GROUPS['fulfilment'])->where('product_uuid', $hold->product_uuid)->orderByDesc('id')->first(['quantity', 'created_at']) : null;
        $next  = InventoryReservation::with('product')->where('company_uuid', session('company'))->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '>', now())->orderBy('expires_at')->first();

        return $this->row($hold) + [
            'backing' => $hold->status === 'active' ? Holds::backing($hold) : 0, 'stock' => $row ? ['uuid' => $row->uuid, 'on_hand' => (int) $row->quantity, 'reserved' => (int) $row->reserved_quantity, 'available' => (int) $row->available_quantity] : null, 'created_by' => StockControl::person($hold->created_by_uuid), 'released_by' => StockControl::person($hold->released_by_uuid), 'allocated_at' => StockControl::at($hold->allocated_at),
            'order'   => $order ? ['id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'status' => $order->status, 'customer' => $order->customer?->name, 'fulfilled' => $done ? abs((int) $done->quantity) : null, 'fulfilled_at' => StockControl::at($done?->created_at)] : null,
            'owned'   => $hold->status === 'active' ? Holds::owned($hold) : null, 'job' => ['last' => Holds::lastRun(), 'next' => $next ? ['number' => $next->number ?: $next->public_id, 'at' => StockControl::at($next->expires_at), 'quantity' => (int) $next->quantity, 'product' => $next->product?->name] : null, 'stale' => Holds::only(InventoryReservation::where(self::TABLE . '.company_uuid', session('company')), 'stale')->get()->map(fn ($one) => $one->number ?: $one->public_id)->values()],
            'trail'   => StockControl::trail($hold->uuid, InventoryReservation::class),
        ];
    }

    /** POST holds/{id}/release {quantity, reason} */
    public function release(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $reason = trim((string) $request->input('reason'));
            if ($reason === '') {
                throw new \RuntimeException('Say why it is let go.');
            }
            $hold = $this->find($id);
            if ($why = Holds::owned($hold)) {
                throw new \RuntimeException($why);
            }
            $done = Holds::release($hold, $request->input('quantity') ? (int) $request->input('quantity') : null, $reason);

            return $this->document($this->find($id)) + ['done' => $done];
        });
    }

    /** POST holds/release {ids, reason}: each on its own, so one refusal does not stop the rest. */
    public function releaseMany(Request $request)
    {
        $reason = trim((string) $request->input('reason'));
        $ids    = array_slice((array) $request->input('ids', []), 0, 200);
        if ($reason === '' || !$ids) {
            return response()->error('Choose holds and say why they are let go.', 422);
        }
        $freed  = 0;
        $failed = [];
        foreach ($ids as $id) {
            try {
                $hold = $this->find($id);
                if ($why = Holds::owned($hold)) {
                    throw new \RuntimeException($why);
                }
                $freed += Holds::release($hold, null, $reason)['freed'];
            } catch (\RuntimeException $refused) {
                $failed[] = $refused->getMessage();
            }
        }

        return response()->json(['released' => count($ids) - count($failed), 'freed' => $freed, 'failed' => $failed]);
    }

    /** GET holds/{id}/choices: the rows it can be picked from, nearest first, and the lists it can join. */
    public function choices(string $id)
    {
        $hold = $this->find($id);
        $home = $hold->inventory_uuid;
        $back = Holds::backing($hold);
        $rows = Inventory::with(['binLocation', 'batch', 'warehouse'])->where('company_uuid', session('company'))->where('product_uuid', $hold->product_uuid)->where('variant_uuid', $hold->variant_uuid)->where('quantity', '>', 0)->whereIn('status', StockControl::USABLE)->get();
        $here = Holds::rows($hold->product_uuid, $hold->variant_uuid, $hold->warehouse_uuid, $hold->batch_uuid)->pluck('uuid')->flip();

        return response()->json([
            'rows' => $rows->map(function ($row) use ($hold, $home, $back, $here) {
                $mine  = $row->uuid === $home;
                $other = $row->warehouse_uuid !== $hold->warehouse_uuid;
                $stop  = $other ? 'other_warehouse' : ($hold->batch_uuid && $row->batch_uuid !== $hold->batch_uuid ? 'other_lot' : (!$mine && !$here->has($row->uuid) ? 'not_pickable' : null));

                return ['uuid' => $row->uuid, 'location' => $row->binLocation?->bin_number, 'type' => $row->binLocation?->type, 'lot' => StockControl::lot($row), 'expires' => StockControl::at($row->expiry_date_at), 'free' => (int) $row->available_quantity + ($mine ? $back : 0), 'available' => (int) $row->available_quantity, 'is_home' => $mine, 'stop' => $stop, 'warehouse' => $row->warehouse?->name, 'fefo' => $mine ? ($row->expiry_date_at ? (string) $row->expiry_date_at : '~') : ($here[$row->uuid] ?? 999), 'walk' => CountPlans::walk($row->binLocation)];
            })->sortBy(fn ($row) => [$row['stop'] !== null, $row['walk']])->values(),
            'lists' => Holds::openLists($hold)->map(fn ($list) => ['uuid' => $list->uuid, 'number' => $list->pick_list_number, 'lines' => $list->items()->count()])->values(), 'backing' => $back,
        ]);
    }

    /** POST holds/{id}/allocate {from: [{inventory, quantity}], pick_list, pick_by} */
    public function allocate(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $hold = $this->find($id);
            if ($hold->warehouse && ($why = Warehouses::refusal($hold->warehouse, 'pick'))) {
                throw new \RuntimeException($why);
            }
            $list = Holds::allocate($hold, (array) $request->input('from', []), ['pick_list' => $request->input('pick_list'), 'pick_by' => $request->input('pick_by')]);

            return $this->document($this->find($id)) + ['list' => ['id' => $list->public_id, 'number' => $list->pick_list_number]];
        });
    }
}
