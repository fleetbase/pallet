<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Models\Category;
use Fleetbase\Models\Comment;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\ProductWarehouseSetting;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Notifications\ProductMention;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\Barcode;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\KitBuilds;
use Fleetbase\Pallet\Support\Kits;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductChanges;
use Fleetbase\Pallet\Support\ProductFields;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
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
        $stem    = str_replace('{category}', rtrim($prefix, '-_ '), preg_replace('/\{seq(:\d+)?\}.*/', '', $pattern));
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
            'stocked'    => $stocked,
            'places'     => $here->pluck('warehouse_uuid')->unique()->count(),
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
                'damaged'     => (int) $row->damaged,
                'printed_at'  => $row->label_printed_at,
                'needs'       => data_get($row->meta, 'needs'),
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
            'settings' => $names->map(fn ($warehouse) => ['warehouse_uuid' => $warehouse->uuid, 'name' => $warehouse->name, 'reorder_point' => $settings->get($warehouse->uuid)?->reorder_point, 'reorder_quantity' => $settings->get($warehouse->uuid)?->reorder_quantity, 'min_quantity' => $settings->get($warehouse->uuid)?->min_quantity, 'max_quantity' => $settings->get($warehouse->uuid)?->max_quantity, 'available' => (int) $rows->where('warehouse_uuid', $warehouse->uuid)->sum('available_quantity')])->sortBy('name')->values(),
            'incoming' => $this->incoming($product),
            'defaults' => ['reorder_point' => $product->reorder_point ?: null, 'reorder_quantity' => $product->reorder_quantity ?: null],
            'totals'   => [
                'in_transit'  => (int) DB::table('pallet_stock_transfer_items as i')->join('pallet_stock_transfers as t', 't.uuid', '=', 'i.stock_transfer_uuid')->where('i.product_uuid', $product->uuid)->whereIn('t.status', ['in_transit', 'shipped', 'partially_received'])->whereNull('i.deleted_at')->whereNull('t.deleted_at')->sum(DB::raw('GREATEST(i.quantity - COALESCE(i.quantity_received, 0), 0)')),
                'quarantined' => (int) $rows->sum(fn ($row) => in_array($row->status, ['quarantine', 'quarantined']) ? max((int) $row->quantity, (int) $row->quarantined) : (int) $row->quarantined),
                'damaged'     => (int) $rows->sum(fn ($row) => $row->status === 'damaged' ? (int) $row->quantity : (int) ($row->damaged ?? 0)),
                'on_order'    => (int) DB::table('pallet_sales_order_items as i')->join('pallet_sales_orders as o', 'o.uuid', '=', 'i.sales_order_uuid')->where('i.product_uuid', $product->uuid)->whereNotIn('o.status', array_merge(SalesOrder::ENDED, ['draft']))->whereNull('i.deleted_at')->whereNull('o.deleted_at')->sum(DB::raw('GREATEST(i.quantity - COALESCE(i.quantity_fulfilled, 0), 0)')),
            ],
        ]);
    }

    /** PUT products/{id}/warehouse-settings { warehouse_uuid, reorder_point, reorder_quantity, min_quantity, max_quantity } */
    public function warehouseSettings(Request $request, string $id)
    {
        $product   = $this->product($id);
        $warehouse = Warehouse::where('company_uuid', session('company'))->where('uuid', $request->input('warehouse_uuid'))->first();
        if (!$warehouse) {
            return response()->error('Choose a warehouse.', 422);
        }
        $request->validate(['reorder_point' => 'nullable|integer|min:0', 'reorder_quantity' => 'nullable|integer|min:0', 'min_quantity' => 'nullable|integer|min:0', 'max_quantity' => 'nullable|integer|min:0']);
        $values = $request->only(['reorder_point', 'reorder_quantity', 'min_quantity', 'max_quantity']);
        if (isset($values['reorder_point'], $values['max_quantity']) && $values['max_quantity'] < $values['reorder_point']) {
            return response()->error('The maximum cannot be below the reorder point.', 422);
        }
        if (isset($values['min_quantity'], $values['max_quantity']) && $values['max_quantity'] < $values['min_quantity']) {
            return response()->error('The maximum cannot be below the minimum.', 422);
        }
        $setting = ProductWarehouseSetting::firstOrNew(['product_uuid' => $product->uuid, 'warehouse_uuid' => $warehouse->uuid]);
        $setting->fill($values + ['company_uuid' => session('company')])->save();

        return response()->json($setting->only(['warehouse_uuid', 'reorder_point', 'reorder_quantity', 'min_quantity', 'max_quantity']));
    }

    /** GET products/{id}/movements?type=&from=&to=&page=&format=csv: its ledger, newest first. */
    public function movements(Request $request, string $id)
    {
        $product = $this->product($id);
        $when    = DB::raw('COALESCE(t.transaction_created_at, t.created_at)');
        $query   = fn () => ProductTimeline::ledger($product)
            ->when($request->input('from'), fn ($query, $from) => $query->where($when, '>=', Carbon::parse($from)->utc()->toDateTimeString()))
            ->when($request->input('to'), fn ($query, $to) => $query->where($when, '<=', Carbon::parse($to)->utc()->toDateTimeString()));
        $type    = $request->input('type');

        if ($request->input('format') === 'csv') {
            $rows = ProductTimeline::movements(ProductTimeline::only($query(), $type), 5000)->map(fn ($row) => [$row['at'], $row['type'], $row['sub'], $row['reference'], $row['reason'], $row['warehouse'], $row['location'], $row['lot'], $row['variant'], $row['quantity'], $row['balance'], $row['by']]);

            return ProductTimeline::csv(['When', 'Type', 'Kind', 'Reference', 'Reason', 'Warehouse', 'Location', 'Lot', 'Variant', 'Quantity', 'Balance', 'By'], $rows, ($product->sku ?: $product->public_id) . '-movements.csv');
        }

        $limit  = max(1, min(100, (int) $request->input('limit', 25)));
        $counts = collect(['receipts', 'fulfilment', 'transfers', 'adjustments', 'holds'])->mapWithKeys(fn ($group) => [$group => ProductTimeline::only($query(), $group)->count()]);

        return response()->json([
            'movements'        => ProductTimeline::movements(ProductTimeline::only($query(), $type), $limit, (max(1, (int) $request->input('page', 1)) - 1) * $limit),
            'total'            => ProductTimeline::only($query(), $type)->count(),
            'all'              => $counts->sum(),
            'counts'           => $counts,
            'balances_started' => ProductTimeline::ledger($product)->whereNotNull('t.balance_after')->min('t.created_at'),
        ]);
    }

    /**
     * GET products/{id}/activity?kind=&groups=&person=&query=&from=&to=&limit=&format=csv: one
     * timeline of stock movements, field changes, orders, what other extensions did and comments.
     */
    public function activity(Request $request, string $id)
    {
        $product = $this->product($id);
        $all     = ProductTimeline::events($product);
        $found   = ProductTimeline::filter($all, $request->only(['kind', 'groups', 'person', 'query', 'from', 'to']));

        if ($request->input('format') === 'csv') {
            $rows = $found->map(fn ($event) => [$event['at'], $event['group'], $event['type'] ?? $event['event'] ?? $event['action'] ?? $event['order_type'] ?? 'comment', $event['quantity'] ?? null, $event['reference'] ?? null, $event['warehouse'] ?? null, $event['content'] ?? $event['message'] ?? $event['reason'] ?? collect($event['changes'] ?? [])->map(fn ($change) => "{$change['field']}: " . json_encode($change['from']) . ' → ' . json_encode($change['to']))->implode('; '), $event['by']]);

            return ProductTimeline::csv(['When', 'Kind', 'What', 'Quantity', 'Reference', 'Warehouse', 'Detail', 'By'], $rows, ($product->sku ?: $product->public_id) . '-activity.csv');
        }

        $limit = max(10, min(ProductTimeline::LIMIT, (int) $request->input('limit', 100)));
        $kinds = $all->countBy('kind');

        return response()->json([
            'events' => $found->take($limit)->values(),
            'total'  => $found->count(),
            'all'    => $all->count(),
            'people' => $all->pluck('by')->filter()->unique()->sort()->values(),
            'counts' => $kinds->put('change', $kinds->get('change', 0) + $kinds->get('record', 0)),
            'groups' => $all->countBy('group'),
        ]);
    }

    /** GET products/{id}/people?query=: who a comment can mention. */
    public function people(Request $request, string $id)
    {
        $this->product($id);
        $like = '%' . addcslashes(trim((string) $request->input('query')), '%_\\') . '%';
        if ($request->filled('may')) {
            $term = mb_strtolower(trim((string) $request->input('query')));

            return response()->json(['people' => Access::people((string) $request->input('may'))->filter(fn ($person) => $term === '' || str_contains(mb_strtolower($person->name), $term))->map(fn ($person) => ['uuid' => $person->uuid, 'name' => $person->name])->take(8)->values()]);
        }

        return response()->json(['people' => DB::table('users as u')->join('company_users as c', 'c.user_uuid', '=', 'u.uuid')->where('c.company_uuid', session('company'))->whereNull('c.deleted_at')->whereNull('u.deleted_at')->where(fn ($query) => $query->whereNull('u.type')->orWhereNotIn('u.type', ['customer', 'contact', 'driver']))->where('u.name', 'like', $like)->orderBy('u.name')->distinct()->limit(8)->get(['u.uuid', 'u.name'])]);
    }

    /** POST products/{id}/comments { content, mentions: [user uuid] } */
    public function comment(Request $request, string $id)
    {
        $product = $this->product($id);
        $content = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a comment first.', 422);
        }
        // Core guards whose comment it is and what it is on, so a plain create would lose them.
        $comment = (new Comment())->forceFill(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $product->uuid, 'subject_type' => Product::class, 'content' => $content]);
        $comment->save();
        // Only people who are named in the text and belong to this company hear about it.
        $named  = (array) $request->input('mentions', []);
        $people = !$named ? collect() : User::whereIn('uuid', $named)->where('uuid', '!=', session('user'))->whereExists(fn ($query) => $query->from('company_users')->whereColumn('company_users.user_uuid', 'users.uuid')->where('company_users.company_uuid', session('company'))->whereNull('company_users.deleted_at'))->get()
            ->filter(fn ($person) => str_contains($content, "@{$person->name}"));
        $people->isNotEmpty() && Notification::send($people, new ProductMention($product, $content, (string) DB::table('users')->where('uuid', session('user'))->value('name')));

        return response()->json(['id' => $comment->public_id, 'content' => $comment->content, 'notified' => $people->count()]);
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
                'reorder'      => ['reorder_point', 'reorder_quantity', 'min_quantity', 'max_quantity', 'shelf_life_days'],
                'images'       => ['photo_uuid'],
                'labels'       => ['label_template', 'stocked_in'],
            ];
            $copy[] = 'labels';
            $fields = array_merge(['currency'], ...array_values(array_intersect_key($groups, array_flip($copy))));
            $new    = Product::create($source->only($fields) + ['name' => $name, 'sku' => $sku, 'status' => $request->input('status', 'draft'), 'company_uuid' => $source->company_uuid, 'created_by_uuid' => session('user'), 'is_kit' => false, 'has_variants' => false, 'meta' => ['duplicated_from' => $source->uuid]]);

            if (in_array('custom', $copy)) {
                ProductFields::save($new, ProductFields::values($source));
                $own = collect((array) $source->meta)->except([...ProductFields::RESERVED_META, ...Extensions::collect(Extensions::PRODUCT_META)])->filter(fn ($value) => is_scalar($value))->all();
                $new->forceFill(['meta' => ['duplicated_from' => $source->uuid] + $own])->save();
            }
            if (in_array('images', $copy)) {
                foreach ($source->files as $file) {
                    $twin = $file->replicate(['id', 'uuid', 'public_id', 'slug']);
                    $twin->forceFill(['subject_uuid' => $new->uuid, 'subject_type' => Product::class])->save();
                    if ($file->uuid === $source->photo_uuid) {
                        $new->forceFill(['photo_uuid' => $twin->uuid])->save();
                    }
                }
            }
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
                $new->forceFill(['has_variants' => true, 'meta' => array_filter(array_merge((array) $new->meta, ['options' => data_get($source->meta, 'options')]))])->save();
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
            'rows'            => $product->inventories()->with('warehouse')->where('quantity', '>', 0)->get()->map(fn ($row) => ['uuid' => $row->uuid, 'warehouse' => $row->warehouse?->name, 'on_hand' => (int) $row->quantity])->values(),
            'held'            => (int) InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->sum('quantity'),
            'active_holds'    => InventoryReservation::with('salesOrder')->where('product_uuid', $product->uuid)->where('status', 'active')->limit(20)->get()->map(fn ($hold) => ['id' => $hold->public_id, 'quantity' => (int) $hold->quantity, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id])->values(),
            'lot_units'       => (int) $product->batches()->sum('quantity'),
            'movements'       => DB::table('pallet_stock_transactions')->where('product_uuid', $product->uuid)->whereNull('deleted_at')->count(),
            'orders'          => $product->openOrders(),
            'holds'           => InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->count(),
            'stale_holds'     => ProductChanges::staleHolds($product->uuid)->map(fn ($hold) => ['id' => $hold->public_id, 'quantity' => (int) $hold->quantity, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id])->values(),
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
     * Turning lots on names every row with stock and takes the lot for the ones without, all or nothing;
     * with `rest: block` a row given none is kept out of picking until it gets one.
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
        $block = $request->input('rest') === 'block';
        if (!$block && $list->contains('needs', true)) {
            return response()->error($flag === 'is_perishable' ? 'Every stock row needs an expiry date first.' : 'Every stock row needs a lot number first.', 422);
        }

        $needs = $list->where('needs', true)->pluck('uuid');
        DB::transaction(function () use ($product, $rows, $lots, $flag, $value, $needs) {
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
                if ($value && $needs->contains($row->uuid)) {
                    $row->forceFill(['status' => 'quarantined', 'meta' => array_merge((array) $row->meta, ['needs' => $flag === 'is_perishable' ? 'expiry' : 'lot'])]);
                }
                $row->save();
            }
            $product->forceFill([$flag => $value])->save();
        });

        return response()->json(['flag' => $flag, 'value' => $value, 'rows' => $list->count(), 'blocked' => $needs->count()]);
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

    /** POST products/{id}/assemble and /disassemble { quantity, warehouse, variant } */
    public function assemble(Request $request, string $id)
    {
        return $this->answer(fn () => ['assembled' => KitBuilds::quick('build', $this->product($id), (int) $request->input('quantity'), $this->warehouse($request), $request->input('variant'))]);
    }

    public function disassemble(Request $request, string $id)
    {
        return $this->answer(fn () => ['disassembled' => KitBuilds::quick('break', $this->product($id), (int) $request->input('quantity'), $this->warehouse($request), $request->input('variant'))]);
    }

    /** POST products/{id}/labels { count, template, rows: [uuid] }: printing is written into the product's activity and on the rows it was for. */
    public function labelled(Request $request, string $id)
    {
        $product = $this->product($id);
        $count   = max(1, (int) $request->input('count', 1));
        Inventory::where('product_uuid', $product->uuid)->whereIn('uuid', (array) $request->input('rows', []))->toBase()->update(['label_printed_at' => now()]);
        if (data_get($product->meta, 'setup') && !data_get($product->meta, 'setup.printed')) {
            $product->forceFill(['meta' => array_merge((array) $product->meta, ['setup' => ['printed' => true] + (array) data_get($product->meta, 'setup')])])->save();
        }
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
            ->whereIn('o.status', Warehouses::INCOMING_PURCHASE)->where('o.is_incoming', true)->when($warehouse, fn ($query) => $query->where(fn ($where) => $where->where('o.warehouse_uuid', $warehouse)->orWhereNull('o.warehouse_uuid')))->whereColumn('i.quantity', '>', DB::raw('COALESCE(i.quantity_received, 0) + i.closed_short'))
            ->orderBy('o.expected_delivery_at')->get(['o.public_id as order_id', 'o.order_number', 'o.warehouse_uuid', 'o.status', 'o.expected_delivery_at as expected_at', 'i.quantity', 'i.quantity_received', 'i.closed_short'])
            ->map(fn ($row) => ['warehouse_uuid' => $row->warehouse_uuid, 'order_id' => $row->order_id, 'order' => $row->order_number ?: $row->order_id, 'status' => $row->status, 'expected_at' => $row->expected_at, 'quantity' => (int) $row->quantity - (int) $row->quantity_received - (int) $row->closed_short])->all();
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
