<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Models\Category;
use Fleetbase\Models\Comment;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\ProductWarehouseSetting;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Barcode;
use Fleetbase\Pallet\Support\Kits;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * What the product document does beyond saving fields: checks, its history, and the step
 * by step flows (duplicate, archive, restore, tracking, kits).
 */
class ProductFlowController extends PalletResourceController
{
    public $resource = 'product';

    /** GET products/check?sku=&barcode=&except=: is it free, and what to use when it is not. */
    public function check(Request $request)
    {
        $except = $request->input('except');
        $answer = [];
        if ($request->filled('sku')) {
            $sku           = trim((string) $request->input('sku'));
            $owner         = Barcode::owner('sku', $sku, $except);
            $answer['sku'] = ['value' => $sku, 'available' => !$owner, 'used_by' => $this->owner($owner), 'suggestion' => $owner ? Barcode::nextSku($sku) : null];
        }
        if ($request->filled('barcode')) {
            $code              = trim((string) $request->input('barcode'));
            $owner             = Barcode::owner('barcode', $code, $except);
            $wrong             = Barcode::problem($code);
            $answer['barcode'] = ['value' => $code, 'available' => !$owner, 'used_by' => $this->owner($owner), 'problem' => $wrong['message'] ?? null, 'suggestion' => $wrong['suggestion'] ?? null];
        }

        return response()->json($answer);
    }

    /** GET products/next-codes?category=&count=: a SKU from the pattern and unused barcodes. */
    public function nextCodes(Request $request)
    {
        $prefix = 'PRD';
        if ($request->filled('category')) {
            $category = Category::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('category'))->orWhere('public_id', $request->input('category')))->first();
            $prefix   = $category ? (data_get($category->meta, 'sku_prefix') ?: strtoupper(substr(Str::slug($category->name, ''), 0, 3))) : $prefix;
        }
        $pattern = (string) PalletSettings::get('catalog.sku_pattern');
        $width   = preg_match('/\{seq:(\d+)\}/', $pattern, $parts) ? (int) $parts[1] : 4;
        $stem    = str_replace('{category}', $prefix, preg_replace('/\{seq(:\d+)?\}.*/', '', $pattern));
        $last    = collect([Product::class, ProductVariant::class])->map(fn ($class) => $class::withTrashed()->where('company_uuid', session('company'))->where('sku', 'like', addcslashes($stem, '%_\\') . '%')->pluck('sku')->map(fn ($sku) => preg_match('/^' . preg_quote($stem, '/') . '(\d+)$/', (string) $sku, $found) ? (int) $found[1] : 0)->max() ?? 0)->max();

        return response()->json(['sku' => $stem . str_pad((string) ($last + 1), $width, '0', STR_PAD_LEFT), 'barcodes' => Barcode::generate(max(1, min(200, (int) $request->input('count', 1))))]);
    }

    /** GET products/{id}/availability?quantity=&warehouse=&variant= */
    public function availability(Request $request, string $id)
    {
        $product   = $this->product($id);
        $quantity  = max(1, (int) $request->input('quantity', 1));
        $warehouse = $request->input('warehouse') ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('warehouse'))->orWhere('public_id', $request->input('warehouse')))->first() : null;
        $rows      = Inventory::with(['warehouse', 'binLocation', 'batch'])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)
            ->when($request->input('variant'), fn ($query, $variant) => $query->where('variant_uuid', $variant))
            ->where('available_quantity', '>', 0)->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'))
            ->where(fn ($query) => $query->whereNull('expiry_date_at')->orWhere('expiry_date_at', '>', now()))
            ->orderByRaw('CASE WHEN expiry_date_at IS NULL THEN 1 ELSE 0 END, expiry_date_at, created_at')->get();

        $here       = $warehouse ? $rows->where('warehouse_uuid', $warehouse->uuid) : $rows;
        $left       = $quantity;
        $allocation = [];
        foreach ($here as $row) {
            if ($left <= 0) {
                break;
            }
            $take         = min($left, (int) $row->available_quantity);
            $left -= $take;
            $allocation[] = ['inventory' => $row->public_id, 'warehouse' => $row->warehouse?->name, 'location' => $row->binLocation?->bin_number, 'lot' => $row->lot_number ?: $row->batch?->batch_number, 'expires_at' => $row->expiry_date_at, 'available' => (int) $row->available_quantity, 'take' => $take];
        }
        $free     = (int) $here->sum('available_quantity');
        $others   = $warehouse ? $rows->where('warehouse_uuid', '!=', $warehouse->uuid)->groupBy('warehouse_uuid')->map(fn ($group) => ['uuid' => $group->first()->warehouse_uuid, 'name' => $group->first()->warehouse?->name, 'available' => (int) $group->sum('available_quantity')])->sortByDesc('available')->values() : collect();
        $incoming = $this->incoming($product, $warehouse?->uuid);
        $stocked  = Inventory::where('product_uuid', $product->uuid)->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse->uuid))->exists();

        return response()->json([
            'quantity'   => $quantity,
            'warehouse'  => $warehouse ? ['uuid' => $warehouse->uuid, 'name' => $warehouse->name] : null,
            'result'     => $free >= $quantity ? 'enough' : ($others->sum('available') >= $quantity - $free && $others->isNotEmpty() ? 'elsewhere' : (!$stocked && $rows->isEmpty() ? 'not_stocked' : 'short')),
            'available'  => $free,
            'shortfall'  => max(0, $quantity - $free),
            'allocation' => $allocation,
            'others'     => $others,
            'incoming'   => $incoming,
        ]);
    }

    /** GET products/{id}/stock: one row per stock record, with its lots, holds and per-warehouse reorder settings. */
    public function stock(string $id)
    {
        $product  = $this->product($id);
        $rows     = Inventory::with(['warehouse', 'binLocation', 'batch', 'variant'])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->orderBy('warehouse_uuid')->orderByDesc('quantity')->get();
        $settings = ProductWarehouseSetting::where('product_uuid', $product->uuid)->get()->keyBy('warehouse_uuid');
        $names    = Warehouse::where('company_uuid', session('company'))->whereIn('uuid', $rows->pluck('warehouse_uuid')->merge($settings->keys())->unique())->get()->keyBy('uuid');
        $stale    = ProductChanges::staleHolds($product->uuid)->pluck('uuid');

        return response()->json([
            'rows' => $rows->map(fn ($row) => [
                'id'          => $row->public_id,
                'uuid'        => $row->uuid,
                'warehouse'   => ['uuid' => $row->warehouse_uuid, 'id' => $row->warehouse?->public_id, 'name' => $row->warehouse?->name],
                'variant'     => $row->variant ? ['uuid' => $row->variant->uuid, 'name' => $row->variant->name, 'sku' => $row->variant->sku] : null,
                'location'    => $row->binLocation ? ['uuid' => $row->binLocation->uuid, 'name' => $row->binLocation->bin_number] : null,
                'lot'         => $row->lot_number ?: $row->batch?->batch_number,
                'batch_id'    => $row->batch?->public_id,
                'serial'      => $row->serial_number,
                'expires_at'  => $row->expiry_date_at,
                'status'      => $row->status ?? 'active',
                'on_hand'     => (int) $row->quantity,
                'reserved'    => (int) $row->reserved_quantity,
                'available'   => (int) $row->available_quantity,
                'quarantined' => (int) $row->quarantined,
                'on_order'    => (int) $row->on_order,
                'in_transit'  => (int) $row->in_transit,
                'unit_cost'   => $row->unit_cost !== null ? (float) $row->unit_cost : null,
                'counted_at'  => $row->last_counted_at,
                'updated_at'  => $row->updated_at,
            ]),
            'lots' => Batch::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->orderByRaw('CASE WHEN expiry_date_at IS NULL THEN 1 ELSE 0 END, expiry_date_at')->get()->map(function ($batch) use ($rows) {
                $held = $rows->filter(fn ($row) => $row->batch_uuid === $batch->uuid);

                return ['id' => $batch->public_id, 'uuid' => $batch->uuid, 'number' => $batch->batch_number, 'recorded' => (int) $batch->quantity, 'on_hand' => (int) $held->sum('quantity'), 'expires_at' => $batch->expiry_date_at, 'made_at' => $batch->manufacture_date_at, 'warehouses' => $held->map(fn ($row) => $row->warehouse?->name)->filter()->unique()->values(), 'quarantined' => $held->isNotEmpty() && $held->every(fn ($row) => $row->status === 'quarantine' || $row->status === 'quarantined')];
            }),
            'holds'    => InventoryReservation::with(['salesOrder', 'warehouse'])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderByDesc('created_at')->limit(50)->get()->map(fn ($hold) => ['id' => $hold->public_id, 'uuid' => $hold->uuid, 'quantity' => (int) $hold->quantity, 'status' => $hold->status, 'type' => $hold->type, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id, 'order_id' => $hold->salesOrder?->public_id, 'order_status' => $hold->salesOrder?->status, 'warehouse' => $hold->warehouse?->name, 'stale' => $stale->contains($hold->uuid), 'expires_at' => $hold->expires_at, 'reserved_at' => $hold->reserved_at ?? $hold->created_at]),
            'settings' => $names->map(fn ($warehouse) => ['warehouse_uuid' => $warehouse->uuid, 'name' => $warehouse->name, 'reorder_point' => $settings->get($warehouse->uuid)?->reorder_point, 'reorder_quantity' => $settings->get($warehouse->uuid)?->reorder_quantity, 'max_quantity' => $settings->get($warehouse->uuid)?->max_quantity, 'available' => (int) $rows->where('warehouse_uuid', $warehouse->uuid)->sum('available_quantity')])->sortBy('name')->values(),
            'incoming' => $this->incoming($product),
        ]);
    }

    /** PUT products/{id}/warehouse-settings { warehouse_uuid, reorder_point, reorder_quantity, max_quantity } */
    public function warehouseSettings(Request $request, string $id)
    {
        $product   = $this->product($id);
        $warehouse = Warehouse::where('company_uuid', session('company'))->where('uuid', $request->input('warehouse_uuid'))->first();
        if (!$warehouse) {
            return response()->error('Choose a warehouse.', 422);
        }
        $request->validate(['reorder_point' => 'nullable|integer|min:0', 'reorder_quantity' => 'nullable|integer|min:0', 'max_quantity' => 'nullable|integer|min:0']);
        $values = $request->only(['reorder_point', 'reorder_quantity', 'max_quantity']);
        if (isset($values['reorder_point'], $values['max_quantity']) && $values['max_quantity'] < $values['reorder_point']) {
            return response()->error('The maximum cannot be below the reorder point.', 422);
        }
        $setting = ProductWarehouseSetting::firstOrNew(['product_uuid' => $product->uuid, 'warehouse_uuid' => $warehouse->uuid]);
        $setting->fill($values + ['company_uuid' => session('company')])->save();

        return response()->json($setting->only(['warehouse_uuid', 'reorder_point', 'reorder_quantity', 'max_quantity']));
    }

    /** GET products/{id}/movements?type=&page=: its ledger, newest first. */
    public function movements(Request $request, string $id)
    {
        $product = $this->product($id);
        $holds   = "t.transaction_type in ('reserved', 'released')";
        $changes = "t.transaction_type in ('adjusted', 'counted', 'reassigned', 'put_away')";
        $groups  = ['in' => "t.quantity > 0 and not {$holds} and not {$changes}", 'out' => "t.quantity < 0 and not {$holds} and not {$changes}", 'adjusted' => $changes, 'holds' => $holds];
        $query   = DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.company_uuid', session('company'))->where('t.product_uuid', $product->uuid)->whereNull('t.deleted_at');
        $counts  = (clone $query)->selectRaw(collect($groups)->map(fn ($sql, $name) => "COALESCE(SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END), 0) as `{$name}_count`")->implode(', '))->first();
        if ($sql = $groups[$request->input('type')] ?? null) {
            $query->whereRaw($sql);
        }
        $limit = max(1, min(100, (int) $request->input('limit', 25)));
        $total = (clone $query)->count();
        $rows  = $query->orderByDesc(DB::raw('COALESCE(t.transaction_created_at, t.created_at)'))->orderByDesc('t.id')->offset((max(1, (int) $request->input('page', 1)) - 1) * $limit)->limit($limit)
            ->get(['t.public_id as id', 't.transaction_type as type', 't.quantity', 't.balance_after', 't.meta', 'w.name as warehouse', 'b.bin_number as location', 'i.lot_number as lot', 'v.name as variant', 'u.name as by', DB::raw('COALESCE(t.transaction_created_at, t.created_at) as at')])
            ->map(fn ($row) => $this->movement($row));

        return response()->json(['movements' => $rows, 'total' => $total, 'counts' => collect($groups)->map(fn ($sql, $name) => (int) $counts->{"{$name}_count"})]);
    }

    /**
     * GET products/{id}/activity?kind=&person=&from=&to=: one timeline of stock movements, recorded
     * field changes, orders and comments, newest first.
     */
    public function activity(Request $request, string $id)
    {
        $product = $this->product($id);
        $limit   = max(10, min(300, (int) $request->input('limit', 100)));
        $events  = collect();

        DB::table('pallet_stock_transactions as t')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')->leftJoin('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 't.variant_uuid')
            ->where('t.company_uuid', session('company'))->where('t.product_uuid', $product->uuid)->whereNull('t.deleted_at')->orderByDesc('t.id')->limit($limit)
            ->get(['t.public_id as id', 't.transaction_type as type', 't.quantity', 't.balance_after', 't.meta', 'w.name as warehouse', 'b.bin_number as location', 'i.lot_number as lot', 'v.name as variant', 'u.name as by', DB::raw('COALESCE(t.transaction_created_at, t.created_at) as at')])
            ->each(fn ($row) => $events->push(['kind' => 'stock'] + $this->movement($row)));

        if (Schema::hasTable('activity')) {
            DB::table('activity as a')->leftJoin('users as u', 'u.uuid', '=', 'a.causer_id')->where('a.subject_id', $product->uuid)->where('a.subject_type', 'like', '%Pallet%Product')->orderByDesc('a.id')->limit($limit)
                ->get(['a.id', 'a.event', 'a.description', 'a.properties', 'a.created_at as at', 'u.name as by'])
                ->each(function ($row) use ($events) {
                    $properties = json_decode($row->properties ?? 'null', true) ?: [];
                    $changes    = collect($properties['attributes'] ?? [])->reject(fn ($value, $field) => in_array($field, ['updated_at', 'created_at', 'slug']))->map(fn ($value, $field) => ['field' => $field, 'from' => $properties['old'][$field] ?? null, 'to' => $value])->filter(fn ($change) => $change['from'] !== $change['to'])->values();
                    if ($row->event === 'updated' && $changes->isEmpty()) {
                        return;
                    }
                    $events->push(['kind' => 'change', 'id' => "activity-{$row->id}", 'event' => $row->event, 'changes' => $row->event === 'created' ? [] : $changes, 'by' => $row->by, 'at' => $row->at]);
                });
        }

        foreach (['sales' => ['pallet_sales_order_items', 'pallet_sales_orders', 'sales_order_uuid'], 'purchase' => ['pallet_purchase_order_items', 'pallet_purchase_orders', 'purchase_order_uuid']] as $type => [$lines, $orders, $key]) {
            DB::table("{$lines} as i")->join("{$orders} as o", 'o.uuid', '=', "i.{$key}")->leftJoin('users as u', 'u.uuid', '=', 'o.created_by_uuid')->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->orderByDesc('o.id')->limit($limit)
                ->get(['o.public_id', 'o.order_number', 'o.status', 'i.quantity', 'o.created_at as at', 'u.name as by'])
                ->each(fn ($row) => $events->push(['kind' => 'order', 'id' => "{$type}-{$row->public_id}", 'order_type' => $type, 'order' => $row->order_number ?: $row->public_id, 'order_id' => $row->public_id, 'status' => $row->status, 'quantity' => (int) $row->quantity, 'by' => $row->by, 'at' => $row->at]));
        }

        DB::table('pallet_audits as a')->leftJoin('users as u', 'u.uuid', '=', 'a.performed_by_uuid')->where('a.auditable_uuid', $product->uuid)->whereNull('a.deleted_at')->orderByDesc('a.id')->limit($limit)
            ->get(['a.public_id as id', 'a.action', 'a.reason', 'a.created_at as at', 'u.name as by'])->each(fn ($row) => $events->push(['kind' => 'record', 'id' => $row->id, 'action' => $row->action, 'reason' => $row->reason, 'by' => $row->by, 'at' => $row->at]));
        DB::table('comments as c')->leftJoin('users as u', 'u.uuid', '=', 'c.author_uuid')->where('c.subject_uuid', $product->uuid)->whereNull('c.deleted_at')->orderByDesc('c.id')->limit($limit)
            ->get(['c.public_id as id', 'c.content', 'c.created_at as at', 'u.name as by'])->each(fn ($row) => $events->push(['kind' => 'comment', 'id' => $row->id, 'content' => $row->content, 'by' => $row->by, 'at' => $row->at]));

        $people = $events->pluck('by')->filter()->unique()->sort()->values();
        $counts = $events->countBy('kind');
        $events = $events
            ->when($request->input('kind'), fn ($list, $kind) => $list->where('kind', $kind))
            ->when($request->input('person'), fn ($list, $person) => $list->where('by', $person))
            ->when($request->input('from'), fn ($list, $from) => $list->filter(fn ($event) => (string) $event['at'] >= $from))
            ->when($request->input('to'), fn ($list, $to) => $list->filter(fn ($event) => substr((string) $event['at'], 0, 10) <= $to))
            ->sortByDesc(fn ($event) => (string) $event['at'])->values()->take($limit)
            ->map(fn ($event) => array_merge($event, ['at' => Carbon::parse($event['at'])->toIso8601String()]));

        return response()->json(['events' => $events, 'people' => $people, 'counts' => $counts]);
    }

    /** POST products/{id}/comments { content } */
    public function comment(Request $request, string $id)
    {
        $product = $this->product($id);
        $content = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a comment first.', 422);
        }
        $comment = Comment::create(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $product->uuid, 'subject_type' => Product::class, 'content' => $content]);

        return response()->json(['id' => $comment->public_id, 'content' => $comment->content]);
    }

    /** POST products/{id}/duplicate { name, sku, status, copy: [...], variant_skus } */
    public function duplicate(Request $request, string $id)
    {
        $source = $this->product($id);
        $name   = trim((string) $request->input('name'));
        $sku    = trim((string) $request->input('sku')) ?: null;
        $copy   = (array) $request->input('copy', []);
        if ($name === '') {
            return response()->error('The copy needs a name.', 422);
        }
        if ($owner = Barcode::owner('sku', $sku)) {
            return response()->error("The SKU {$sku} is used by {$owner->name}.", 422);
        }

        $new = DB::transaction(function () use ($source, $name, $sku, $copy, $request) {
            $groups = [
                'details'      => ['description', 'category_uuid', 'tags', 'uom'],
                'pricing'      => ['unit_price', 'sale_price', 'unit_cost', 'declared_value'],
                'measurements' => ['weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit', 'dimensions'],
                'tracking'     => ['is_serialized', 'is_lot_tracked', 'is_perishable', 'requires_quality_check'],
                'reorder'      => ['reorder_point', 'reorder_quantity'],
                'images'       => ['photo_uuid'],
            ];
            $fields = array_merge(['currency'], ...array_values(array_intersect_key($groups, array_flip($copy))));
            $new    = Product::create($source->only($fields) + ['name' => $name, 'sku' => $sku, 'status' => $request->input('status', 'draft'), 'company_uuid' => $source->company_uuid, 'created_by_uuid' => session('user'), 'is_kit' => false, 'has_variants' => false, 'meta' => ['duplicated_from' => $source->uuid]]);

            if (in_array('suppliers', $copy)) {
                $new->forceFill(['supplier_uuid' => $source->supplier_uuid])->save();
                foreach ($source->suppliers as $row) {
                    ProductSupplier::create($row->only(['company_uuid', 'supplier_uuid', 'supplier_sku', 'lead_time_days', 'min_order_quantity', 'pack_size', 'unit_cost', 'currency', 'is_preferred', 'notes']) + ['product_uuid' => $new->uuid]);
                }
            }
            if (in_array('kit', $copy) && $source->is_kit) {
                foreach (ProductKitComponent::where('kit_product_uuid', $source->uuid)->get() as $row) {
                    ProductKitComponent::create($row->only(['company_uuid', 'component_product_uuid', 'quantity', 'sort_order']) + ['kit_product_uuid' => $new->uuid]);
                }
                $new->forceFill(['is_kit' => true])->save();
            }
            if (in_array('variants', $copy) && $source->variants->isNotEmpty()) {
                $taken = [];
                foreach ($source->variants as $variant) {
                    $next    = $variant->sku ? ($source->sku && $sku && str_starts_with($variant->sku, $source->sku) ? $sku . substr($variant->sku, strlen($source->sku)) : $variant->sku) : null;
                    $next    = $next && (Barcode::owner('sku', $next) || in_array($next, $taken)) ? Barcode::nextSku($next, $taken) : $next;
                    $taken[] = $next;
                    ProductVariant::create($variant->only(['company_uuid', 'name', 'option_values', 'currency', 'unit_cost', 'unit_price', 'sale_price', 'declared_value', 'weight', 'weight_unit', 'status']) + ['uuid' => (string) Str::uuid(), 'product_uuid' => $new->uuid, 'sku' => $next, 'created_by_uuid' => session('user')]);
                }
                $new->forceFill(['has_variants' => true, 'meta' => array_filter(['duplicated_from' => $source->uuid, 'options' => data_get($source->meta, 'options')])])->save();
            }

            return $new;
        });

        return response()->json(['id' => $new->public_id, 'uuid' => $new->uuid, 'name' => $new->name, 'sku' => $new->sku, 'status' => $new->status]);
    }

    /** GET products/{id}/ending: what archiving and deleting would do, and what stops each. */
    public function ending(string $id)
    {
        $product = $this->product($id);

        return response()->json([
            'on_hand'         => (int) $product->inventories()->sum('quantity'),
            'warehouses'      => $product->inventories()->where('quantity', '>', 0)->distinct()->count('warehouse_uuid'),
            'movements'       => DB::table('pallet_stock_transactions')->where('product_uuid', $product->uuid)->whereNull('deleted_at')->count(),
            'orders'          => $product->openOrders(),
            'holds'           => InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->count(),
            'stale_holds'     => ProductChanges::staleHolds($product->uuid)->map(fn ($hold) => ['id' => $hold->public_id, 'quantity' => (int) $hold->quantity, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id])->values(),
            'storefront'      => (bool) $product->storefront_product_uuid,
            'archive_blocker' => ProductChanges::archiveBlocker($product),
            'blockers'        => ProductChanges::blockers($product),
        ]);
    }

    /** POST products/{id}/archive */
    public function archive(string $id)
    {
        $product = $this->product($id);
        if ($reason = ProductChanges::archiveBlocker($product)) {
            return response()->error($reason, 422);
        }

        return response()->json(['released' => ProductChanges::archive($product), 'status' => 'archived']);
    }

    /** POST products/{id}/restore: out of the archive, or back from deleted within 30 days. */
    public function restore(string $id)
    {
        $product = Product::withTrashed()->where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        if ($product->trashed()) {
            if ($product->deleted_at->lt(now()->subDays(30))) {
                return response()->error('It was deleted more than 30 days ago.', 422);
            }
            if ($product->sku && Barcode::owner('sku', $product->sku, $product->uuid)) {
                return response()->error("Its SKU {$product->sku} is used by another product now.", 422);
            }
            DB::transaction(fn () => $product->restoreWithRows());
        }
        if ($product->status === 'archived') {
            $before = data_get($product->meta, 'status_before_archive');
            $product->forceFill(['status' => $before && $before !== 'archived' ? $before : 'active'])->save();
        }

        return response()->json(['id' => $product->public_id, 'status' => $product->status]);
    }

    /** GET products/deleted: what can still be brought back. */
    public function deleted()
    {
        return response()->json(['products' => Product::onlyTrashed()->without(['files', 'photo'])->where('company_uuid', session('company'))->where('deleted_at', '>=', now()->subDays(30))->orderByDesc('deleted_at')->limit(200)->get()->map(fn ($product) => ['id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'deleted_at' => $product->deleted_at, 'days_left' => max(0, 30 - (int) $product->deleted_at->diffInDays(now()))])]);
    }

    /**
     * POST products/{id}/tracking { flag, value, lots: { inventory: { number, expires_at } }, dry_run }.
     * Turning lots on names every row with stock and takes the lot for the ones without, all or nothing.
     */
    public function tracking(Request $request, string $id)
    {
        $product = $this->product($id);
        $flag    = $request->input('flag');
        $value   = $request->boolean('value');
        if (!in_array($flag, ProductChanges::TRACKING)) {
            return response()->error('Choose what to track.', 422);
        }
        $rows = Inventory::with(['warehouse', 'binLocation', 'batch'])->where('product_uuid', $product->uuid)->where('quantity', '>', 0)->get();
        $lots = (array) $request->input('lots', []);
        $list = $rows->map(function ($row) use ($flag, $value, $lots) {
            $lot   = $row->lot_number ?: $row->batch?->batch_number;
            $given = trim((string) data_get($lots, "{$row->uuid}.number"));
            $needs = $value && (($flag === 'is_lot_tracked' && !$lot && $given === '') || ($flag === 'is_perishable' && !$row->expiry_date_at && !data_get($lots, "{$row->uuid}.expires_at")) || ($flag === 'is_serialized' && (!$row->serial_number || (int) $row->quantity > 1)));

            return ['uuid' => $row->uuid, 'warehouse' => $row->warehouse?->name, 'location' => $row->binLocation?->bin_number, 'on_hand' => (int) $row->quantity, 'lot' => $lot, 'expires_at' => $row->expiry_date_at, 'serial' => $row->serial_number, 'needs' => $needs];
        })->values();
        if ($request->boolean('dry_run')) {
            return response()->json(['rows' => $list, 'units' => (int) $rows->sum('quantity'), 'orders' => $product->openOrders()]);
        }
        if ($flag === 'is_serialized' && $value && $list->contains('needs', true)) {
            return response()->error('Serial numbers are one per unit. Count its stock to record them, then turn this on.', 422);
        }
        if ($list->contains('needs', true)) {
            return response()->error($flag === 'is_perishable' ? 'Every stock row needs an expiry date first.' : 'Every stock row needs a lot number first.', 422);
        }

        DB::transaction(function () use ($product, $rows, $lots, $flag, $value) {
            foreach ($rows as $row) {
                $number  = trim((string) data_get($lots, "{$row->uuid}.number"));
                $expires = data_get($lots, "{$row->uuid}.expires_at");
                if ($value && $number !== '' && !$row->batch_uuid) {
                    $batch = Batch::firstOrCreate(['company_uuid' => $product->company_uuid, 'product_uuid' => $product->uuid, 'batch_number' => $number], ['created_by_uuid' => session('user'), 'quantity' => 0, 'expiry_date_at' => $expires]);
                    $batch->increment('quantity', (int) $row->quantity);
                    $row->forceFill(['batch_uuid' => $batch->uuid, 'lot_number' => $number]);
                }
                if ($value && $expires) {
                    $row->forceFill(['expiry_date_at' => $expires]);
                }
                $row->save();
            }
            $product->forceFill([$flag => $value])->save();
        });

        return response()->json(['flag' => $flag, 'value' => $value, 'rows' => $list->count()]);
    }

    /** GET products/{id}/kit?warehouse= */
    public function kit(Request $request, string $id)
    {
        $product    = $this->product($id);
        $warehouses = Warehouse::where('company_uuid', session('company'))->orderBy('name')->get()->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'name' => $warehouse->name] + array_intersect_key(Kits::buildable($product, $warehouse->uuid), array_flip(['buildable', 'prebuilt', 'limited_by'])))->filter(fn ($row) => $row['buildable'] || $row['prebuilt'])->values();

        return response()->json(Kits::buildable($product, $request->input('warehouse')) + ['warehouses' => $warehouses, 'rules' => (object) (data_get($product->meta, 'kit_rules') ?: []), 'blockers' => Kits::blockers($product), 'on_hand' => (int) $product->inventories()->sum('quantity'), 'uses' => ProductKitComponent::with('kitProduct')->where('component_product_uuid', $product->uuid)->get()->filter(fn ($row) => $row->kitProduct)->map(fn ($row) => ['id' => $row->kitProduct->public_id, 'name' => $row->kitProduct->name, 'quantity' => (int) $row->quantity])->values()]);
    }

    /** POST products/{id}/kit { components, stock, rules } */
    public function convertToKit(Request $request, string $id)
    {
        return $this->answer(function () use ($request, $id) {
            $product = $this->product($id);
            $result  = Kits::convert($product, (array) $request->input('components', []), (string) $request->input('stock', 'keep'));
            $this->saveKitRules($product, (array) $request->input('rules', []));

            return $result;
        });
    }

    /** PUT products/{id}/kit-rules { pick_as_one, partial_builds, sell_beyond } */
    public function kitRules(Request $request, string $id)
    {
        $product = $this->product($id);
        $this->saveKitRules($product, $request->all());

        return response()->json(['rules' => data_get($product->meta, 'kit_rules')]);
    }

    /** POST products/{id}/assemble and /disassemble { quantity, warehouse } */
    public function assemble(Request $request, string $id)
    {
        return $this->answer(fn () => ['assembled' => Kits::assemble($this->product($id), (int) $request->input('quantity'), $this->warehouse($request))]);
    }

    public function disassemble(Request $request, string $id)
    {
        return $this->answer(fn () => ['disassembled' => Kits::disassemble($this->product($id), (int) $request->input('quantity'), $this->warehouse($request))]);
    }

    /** POST products/{id}/labels { count, template }: printing is written into the product's activity. */
    public function labelled(Request $request, string $id)
    {
        $product = $this->product($id);
        $count   = max(1, (int) $request->input('count', 1));
        Audit::create(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'performed_by_uuid' => session('user'), 'auditable_uuid' => $product->uuid, 'auditable_type' => Product::class, 'event_type' => 'manual', 'action' => "Printed {$count} " . ($count === 1 ? 'label' : 'labels'), 'type' => 'labels', 'meta' => $request->only(['count', 'template'])]);

        return response()->json(['count' => $count]);
    }

    protected function saveKitRules(Product $product, array $rules): void
    {
        $rules = array_map(fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN), array_intersect_key($rules, array_flip(['pick_as_one', 'partial_builds', 'sell_beyond'])));
        if ($rules) {
            $product->forceFill(['meta' => array_merge((array) $product->meta, ['kit_rules' => array_merge((array) data_get($product->meta, 'kit_rules', []), $rules)])])->save();
        }
    }

    protected function warehouse(Request $request): string
    {
        $uuid = Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('warehouse'))->orWhere('public_id', $request->input('warehouse')))->value('uuid');
        if (!$uuid) {
            throw new \RuntimeException('Choose a warehouse.');
        }

        return $uuid;
    }

    /** Open purchase order lines still to arrive. */
    protected function incoming(Product $product, ?string $warehouse = null): array
    {
        return DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')
            ->whereNotIn('o.status', ['received', 'closed', 'cancelled', 'draft'])->when($warehouse, fn ($query) => $query->where(fn ($where) => $where->where('o.warehouse_uuid', $warehouse)->orWhereNull('o.warehouse_uuid')))->whereColumn('i.quantity', '>', DB::raw('COALESCE(i.quantity_received, 0)'))
            ->orderBy('o.expected_delivery_at')->get(['o.public_id as order_id', 'o.order_number', 'o.status', 'o.expected_delivery_at as expected_at', 'i.quantity', 'i.quantity_received'])
            ->map(fn ($row) => ['order_id' => $row->order_id, 'order' => $row->order_number ?: $row->order_id, 'status' => $row->status, 'expected_at' => $row->expected_at, 'quantity' => (int) $row->quantity - (int) $row->quantity_received])->all();
    }

    protected function movement(object $row): array
    {
        $meta = json_decode($row->meta ?? 'null', true) ?: [];

        return ['id' => $row->id, 'type' => $row->type, 'quantity' => (int) $row->quantity, 'balance' => $row->balance_after !== null ? (int) $row->balance_after : null, 'reference' => $meta['reference_number'] ?? $meta['reference'] ?? $meta['order_number'] ?? null, 'reason' => $meta['reason'] ?? null, 'warehouse' => $row->warehouse, 'location' => $row->location, 'lot' => $row->lot ?? ($meta['batch_number'] ?? null), 'variant' => $row->variant, 'by' => $row->by, 'at' => $row->at];
    }

    protected function owner(Product|ProductVariant|null $owner): ?array
    {
        if (!$owner) {
            return null;
        }
        $product = $owner instanceof ProductVariant ? $owner->product : $owner;

        return ['name' => $owner->name, 'product_id' => $product?->public_id, 'product' => $product?->name, 'variant' => $owner instanceof ProductVariant];
    }

    protected function answer(\Closure $action)
    {
        try {
            return response()->json($action());
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
    }

    protected function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
