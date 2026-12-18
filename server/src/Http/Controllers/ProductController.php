<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Models\Category;
use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Http\Requests\Internal\v1\CreateProductRequest;
use Fleetbase\Pallet\Http\Resources\Internal\v1\Product as ProductResource;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Support\Barcode;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\ProductChanges;
use Fleetbase\Pallet\Support\ProductFields;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\Warehouses;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends PalletResourceController
{
    /**
     * Validation for console writes. validateRequest() only applies a request class
     * when this property is set, so without it internal creates were unvalidated and
     * an empty submission produced a record with no name.
     */
    public $createRequest = CreateProductRequest::class;

    public $updateRequest = CreateProductRequest::class;

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'product';

    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
            $data = $request->input('product', []);

            if ($this->skuExists(data_get($data, 'sku'))) {
                return response()->error('The SKU is already in use by another Pallet product or variant.', 422);
            }
            if ($reason = $this->unfit($data)) {
                return response()->error($reason, 422);
            }

            $normalized = $this->normalizeProductReferences($data);
            if (!is_array($normalized)) {
                return $normalized;
            }

            $product = new Product(array_merge($normalized, [
                'company_uuid'    => session('company'),
                'created_by_uuid' => session('user'),
                'status'          => data_get($normalized, 'status', 'active'),
            ]));
            DB::transaction(function () use ($product, $data) {
                $product->save();
                $this->afterSave($product, $data);
            });

            if (Http::isInternalRequest($request)) {
                ProductResource::wrap($this->resourceSingularlName);
            }

            return new ProductResource($product->load(['supplier', 'category', 'variants', 'files']));
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    public function updateRecord(Request $request, string $id)
    {
        try {
            $this->validateRequest($request);
            $data    = $request->input('product', []);
            $product = Product::where('company_uuid', session('company'))
                ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
                ->firstOrFail();

            if ($this->skuExists(data_get($data, 'sku'), $product->uuid)) {
                return response()->error('The SKU is already in use by another Pallet product or variant.', 422);
            }
            if ($reason = $this->unfit($data, $product)) {
                return response()->error($reason, 422);
            }

            $normalized = $this->normalizeProductReferences($data);
            if (!is_array($normalized)) {
                return $normalized;
            }

            DB::transaction(function () use ($product, $normalized, $data) {
                $product->fill($normalized);
                $product->save();
                $this->afterSave($product, $data);
            });

            if (Http::isInternalRequest($request)) {
                ProductResource::wrap($this->resourceSingularlName);
            }

            return new ProductResource($product->load(['supplier', 'category', 'variants', 'files']));
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * GET products/{id}/insight.
     *
     * What the product document shows beyond the record itself, in one request: cost
     * history from purchase order receipts with a running average, incoming units and the
     * open orders they are on, active holds, the kits that use it and its own components,
     * how many movements it had in 30 days, its supplier with the last cost paid, the
     * latest ledger entries, and who last changed it.
     */
    /**
     * What a delete would take with it: stock on hand, open orders and recorded
     * movements. Stock refuses a delete outright; the console offers Archive instead,
     * which hides the product and keeps all of it.
     */
    public function usage(string $id)
    {
        $product   = Product::where('company_uuid', session('company'))->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        // stock rows are what is on hand; batches keep their own count, which the delete
        // guard also refuses on, so both decide whether a delete is possible
        $onHand    = (int) $product->inventories()->sum('quantity');
        $inBatches = (int) $product->batches()->sum('quantity');
        $openSales = DB::table('pallet_sales_order_items as i')
            ->join('pallet_sales_orders as o', 'o.uuid', '=', 'i.sales_order_uuid')
            ->where('i.product_uuid', $product->uuid)->whereNull('o.deleted_at')
            ->whereNotIn('o.status', ['fulfilled', 'closed', 'cancelled', 'canceled'])
            ->distinct()->count('o.uuid');
        $openPurchases = DB::table('pallet_purchase_order_items as i')
            ->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')
            ->where('i.product_uuid', $product->uuid)->whereNull('o.deleted_at')
            ->whereIn('o.status', ['pending', 'partial'])
            ->distinct()->count('o.uuid');
        $movements = DB::table('pallet_stock_transactions')->where('product_uuid', $product->uuid)->whereNull('deleted_at')->count();

        return response()->json([
            'name'            => $product->name,
            'status'          => $product->status,
            'on_hand'         => $onHand,
            'open_sales'      => $openSales,
            'open_purchases'  => $openPurchases,
            'movements'       => $movements,
            'in_batches'      => $inBatches,
            'can_delete'      => $onHand === 0 && $inBatches === 0,
        ]);
    }

    public function insight(Request $request, string $id)
    {
        $company = session('company');
        $product = Product::where('company_uuid', $company)->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();

        // Cost history: every received purchase order line for this product, oldest first
        // for the moving average, returned newest first.
        $receipts = DB::table('pallet_purchase_order_items as i')
            ->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')
            ->leftJoin('vendors as v', 'v.uuid', '=', 'o.supplier_uuid')
            ->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')
            ->where('i.quantity_received', '>', 0)
            ->orderBy(DB::raw('COALESCE(i.received_at, o.updated_at)'))
            ->get(['o.public_id as order_id', 'o.order_number', 'v.name as supplier', 'i.quantity_received', 'i.unit_cost', 'i.unit_price', DB::raw('COALESCE(i.received_at, o.updated_at) as received_at')]);
        $units       = 0;
        $value       = 0.0;
        $costHistory = [];
        foreach ($receipts as $receipt) {
            $cost     = $receipt->unit_cost ?? $receipt->unit_price;
            $quantity = (int) $receipt->quantity_received;
            if ($cost !== null && (float) $cost > 0) {
                $units += $quantity;
                $value += $quantity * (float) $cost;
            }
            $costHistory[] = [
                'received_at' => $receipt->received_at,
                'order_id'    => $receipt->order_id,
                'order'       => $receipt->order_number ?? $receipt->order_id,
                'supplier'    => $receipt->supplier,
                'quantity'    => $quantity,
                'unit_cost'   => $cost !== null && (float) $cost > 0 ? (float) $cost : null,
                'moving_avg'  => $units ? round($value / $units, 4) : null,
            ];
        }
        $costHistory = array_reverse($costHistory);

        $open     = Warehouses::INCOMING_PURCHASE;
        $incoming = DB::table('pallet_purchase_order_items as i')
            ->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')
            ->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', $open)
            ->selectRaw('COALESCE(SUM(GREATEST(i.quantity - i.quantity_received - i.closed_short, 0)), 0) as units, COUNT(DISTINCT CASE WHEN i.quantity > i.quantity_received + i.closed_short THEN o.uuid END) as orders')
            ->first();

        $holds = DB::table('pallet_inventory_reservations as r')
            ->leftJoin('pallet_sales_orders as s', 's.uuid', '=', 'r.sales_order_uuid')
            ->where('r.product_uuid', $product->uuid)->where('r.company_uuid', $company)->whereNull('r.deleted_at')->where('r.status', 'active')
            ->get(['r.public_id', 'r.quantity', 'r.expires_at', 's.order_number', 's.public_id as order_id']);

        $kitsUsing = DB::table('pallet_product_kit_components as k')
            ->join('pallet_products as p', 'p.uuid', '=', 'k.kit_product_uuid')
            ->where('k.component_product_uuid', $product->uuid)->whereNull('k.deleted_at')->whereNull('p.deleted_at')
            ->get(['p.public_id as id', 'p.name', 'p.sku', 'k.quantity']);
        $components = DB::table('pallet_product_kit_components as k')
            ->join('pallet_products as p', 'p.uuid', '=', 'k.component_product_uuid')
            ->where('k.kit_product_uuid', $product->uuid)->whereNull('k.deleted_at')->orderBy('k.sort_order')
            ->get(['p.public_id', 'p.name', 'p.sku', 'k.quantity', DB::raw(ProductFilter::availableSqlFor('p') . ' as available')]);

        $movements30 = DB::table('pallet_stock_transactions')->where('product_uuid', $product->uuid)->whereNull('deleted_at')
            ->whereNotIn('transaction_type', ['reserved', 'released'])
            ->where(DB::raw('COALESCE(transaction_created_at, created_at)'), '>=', now()->subDays(30))->count();

        $supplier      = $product->supplier_uuid ? DB::table('vendors')->where('uuid', $product->supplier_uuid)->first(['uuid', 'public_id', 'name', 'internal_id', 'type', 'email', 'phone']) : null;
        $lastCost      = collect($costHistory)->first(fn ($row) => $row['unit_cost'] !== null);
        $supplierTerms = null;
        if ($supplier) {
            // The latest order for this product from this supplier, whatever its state.
            $lastOrder = DB::table('pallet_purchase_order_items as i')
                ->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')
                ->where('i.product_uuid', $product->uuid)->where('o.supplier_uuid', $supplier->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')
                ->orderByDesc(DB::raw('COALESCE(o.order_created_at, o.created_at)'))
                ->first(['o.public_id', 'o.order_number', DB::raw('COALESCE(o.order_created_at, o.created_at) as at')]);
            $supplierTerms = [
                'id'                => $supplier->public_id,
                'name'              => $supplier->name,
                'internal_id'       => $supplier->internal_id,
                'type'              => $supplier->type,
                'email'             => $supplier->email,
                'phone'             => $supplier->phone,
                'preferred'         => true,
                'last_cost'         => $lastCost['unit_cost'] ?? null,
                'last_received_at'  => $lastCost['received_at'] ?? null,
                'last_order'        => $lastOrder ? ($lastOrder->order_number ?? $lastOrder->public_id) : null,
                'last_order_id'     => $lastOrder->public_id ?? null,
                'last_order_at'     => $lastOrder->at ?? null,
                'open_orders'       => DB::table('pallet_purchase_orders')->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->whereIn('status', $open)->count(),
                'products_supplied' => DB::table('pallet_products')->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->count(),
            ];
        }

        $recent = DB::table('pallet_stock_transactions as t')
            ->leftJoin('pallet_warehouses as pw', 'pw.uuid', '=', 't.destination_uuid')
            ->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->where('t.product_uuid', $product->uuid)->whereNull('t.deleted_at')->whereNotIn('t.transaction_type', ['reserved', 'released'])
            ->orderByDesc(DB::raw('COALESCE(t.transaction_created_at, t.created_at)'))->limit(3)
            ->get(['t.transaction_type', 't.quantity', 't.meta', 'pw.name as warehouse', 'u.name as by', DB::raw('COALESCE(t.transaction_created_at, t.created_at) as at')])
            ->map(function ($row) {
                $meta = json_decode($row->meta ?? 'null', true) ?: [];

                return ['type' => $row->transaction_type, 'quantity' => (int) $row->quantity, 'reference' => $meta['reference_number'] ?? $meta['reference'] ?? null, 'reason' => $meta['reason'] ?? null, 'warehouse' => $row->warehouse, 'by' => $row->by, 'at' => $row->at];
            });

        return response()->json([
            'cost_history'   => $costHistory,
            'incoming'       => ['units' => (int) $incoming->units, 'orders' => (int) $incoming->orders],
            'holds'          => ['count' => $holds->count(), 'units' => (int) $holds->sum('quantity'), 'orders' => $holds->pluck('order_id')->filter()->unique()->count(), 'rows' => $holds->map(fn ($hold) => ['id' => $hold->public_id, 'order' => $hold->order_number ?? $hold->order_id, 'order_id' => $hold->order_id, 'quantity' => (int) $hold->quantity, 'expires_at' => $hold->expires_at])->values()],
            'kits_using'     => $kitsUsing->count(),
            'kits'           => $kitsUsing->map(fn ($kit) => ['id' => $kit->id, 'name' => $kit->name, 'sku' => $kit->sku, 'quantity' => (int) $kit->quantity])->values(),
            'components'     => $components->map(fn ($c) => ['id' => $c->public_id, 'name' => $c->name, 'sku' => $c->sku, 'quantity' => (int) $c->quantity, 'available' => (int) $c->available, 'builds' => $c->quantity > 0 ? intdiv(max(0, (int) $c->available), (int) $c->quantity) : 0])->values(),
            'movements_30d'  => $movements30,
            'suppliers'      => array_merge($supplierTerms ? [$supplierTerms] : [], DB::table('pallet_product_suppliers as t')->join('vendors as v', 'v.uuid', '=', 't.supplier_uuid')->where('t.product_uuid', $product->uuid)->whereNull('t.deleted_at')->where('t.supplier_uuid', '!=', (string) $product->supplier_uuid)->orderBy('t.created_at')->get(['v.public_id as id', 'v.name', 't.unit_cost as last_cost'])->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'preferred' => false, 'last_cost' => $row->last_cost !== null ? (float) $row->last_cost : null])->all()),
            'recent'         => $recent,
            'activity_count' => ProductTimeline::count($product),
            'updated_by'     => DB::table('users')->where('uuid', $product->updated_by_uuid ?? $product->created_by_uuid)->value('name'),
            'created_by'     => DB::table('users')->where('uuid', $product->created_by_uuid)->value('name'),
        ]);
    }

    /**
     * GET pallet/int/v1/products/counts.
     *
     * Everything the catalog shows around its list in one round trip: the status tabs,
     * the smart groups and the category rail. Counted in SQL, not by loading products.
     */
    public function counts(Request $request)
    {
        $company   = session('company');
        $base      = fn () => DB::table('pallet_products')->where('pallet_products.company_uuid', $company)->whereNull('pallet_products.deleted_at');

        $statuses = $base()
            ->selectRaw("COALESCE(status, 'active') as status, COUNT(*) as count")
            ->groupBy('status')
            ->pluck('count', 'status')
            ->map(fn ($count) => (int) $count);

        // Every view and group counts with the filter the list applies for it, so a
        // tab's number is always what the tab shows.
        $live  = fn () => Product::query()->where('pallet_products.company_uuid', $company)->where(fn ($query) => $query->whereNull('pallet_products.status')->orWhere('pallet_products.status', '!=', 'archived'));
        $count = function (string $group) use ($live, $request) {
            $query  = $live();
            $filter = new ProductFilter($request);
            $filter->on($query)->group($group);

            return $query->toBase()->count();
        };
        $groups = ['total' => $live()->toBase()->count()];
        foreach (['in_stock', 'out_of_stock', 'low_stock', 'unbinned', 'no_price', 'no_barcode', 'no_image', 'no_reorder_point', 'kits', 'with_variants', 'tracked', 'lot_tracked', 'serialised', ...array_keys(Extensions::all(Extensions::PRODUCT_GROUPS))] as $group) {
            $groups[$group] = $count($group);
        }
        $categories = $live()->toBase()->whereNotNull('category_uuid')->selectRaw('category_uuid, COUNT(*) as count')->groupBy('category_uuid')->pluck('count', 'category_uuid')->map(fn ($count) => (int) $count);
        $totals     = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')
            ->where('p.company_uuid', $company)->whereNull('p.deleted_at')->whereNull('i.deleted_at')->where(fn ($query) => $query->whereNull('p.status')->orWhere('p.status', '!=', 'archived'))
            ->selectRaw('COALESCE(SUM(i.quantity), 0) as on_hand, COALESCE(SUM(i.reserved_quantity), 0) as reserved')->first();

        return response()->json([
            'total'         => $groups['total'],
            'archived'      => (int) ($statuses['archived'] ?? 0),
            'statuses'      => $statuses,
            'groups'        => $groups,
            'categories'    => $categories,
            'uncategorised' => $live()->toBase()->whereNull('category_uuid')->count(),
            'on_hand'       => (int) $totals->on_hand,
            'reserved'      => (int) $totals->reserved,
        ]);
    }

    /** Why a product cannot be saved with these values, or null. */
    protected function unfit(array $data, ?Product $product = null): ?string
    {
        $barcode = trim((string) data_get($data, 'barcode'));
        if ($barcode !== '' && $barcode !== (string) $product?->barcode && ($owner = Barcode::owner('barcode', $barcode, $product?->uuid))) {
            return "The barcode {$barcode} is used by {$owner->name}.";
        }
        // the form sends its custom field values; what makes a product without the form is not asked for them
        if (is_array(data_get($data, 'custom_field_values')) && ($missing = ProductFields::missing($product, $data['custom_field_values'])->first())) {
            return "{$missing->label} is needed.";
        }
        $least = data_get($data, 'min_quantity', $product?->min_quantity);
        $most  = data_get($data, 'max_quantity', $product?->max_quantity);
        if (is_numeric($least) && is_numeric($most) && (int) $most < (int) $least) {
            return 'The maximum cannot be below the minimum.';
        }
        // these decide what every stock row must carry, so with stock they go through products/{id}/tracking
        foreach ($product ? array_diff(ProductChanges::TRACKING, ['requires_quality_check']) : [] as $flag) {
            if (array_key_exists($flag, $data) && (bool) $data[$flag] !== (bool) $product->{$flag} && (int) $product->inventories()->sum('quantity') > 0) {
                return 'It holds stock, so tracking is changed by confirming its stock rows first.';
            }
        }

        return null;
    }

    /** The company's own fields, and the supplier row that a chosen preferred supplier stands for. */
    protected function afterSave(Product $product, array $data): void
    {
        if (is_array(data_get($data, 'custom_field_values'))) {
            ProductFields::sync($product, $data['custom_field_values']);
        }
        if (!array_key_exists('supplier_uuid', $data) || !ProductSupplier::where('product_uuid', $product->uuid)->exists()) {
            return;
        }
        if ($product->supplier_uuid) {
            ProductSupplier::firstOrCreate(['product_uuid' => $product->uuid, 'supplier_uuid' => $product->supplier_uuid], ['company_uuid' => $product->company_uuid, 'created_by_uuid' => session('user'), 'currency' => $product->currency])->prefer();
        } else {
            ProductSupplier::where('product_uuid', $product->uuid)->update(['is_preferred' => false]);
        }
    }

    protected function skuExists(?string $sku, ?string $exceptProductUuid = null): bool
    {
        if (!$sku) {
            return false;
        }

        $productQuery = Product::where('company_uuid', session('company'))->where('sku', $sku);
        if ($exceptProductUuid) {
            $productQuery->where('uuid', '!=', $exceptProductUuid);
        }

        return $productQuery->exists() || ProductVariant::where('company_uuid', session('company'))->where('sku', $sku)->exists();
    }

    protected function normalizeProductReferences(array $data)
    {
        $supplierId = data_get($data, 'supplier_uuid');
        $categoryId = data_get($data, 'category_uuid');

        if ($supplierId) {
            $supplier = Supplier::where('company_uuid', session('company'))
                ->where(fn ($query) => $query->where('uuid', $supplierId)->orWhere('public_id', $supplierId))
                ->first();

            if (!$supplier) {
                return response()->error('Selected supplier could not be found.', 422);
            }

            $data['supplier_uuid'] = $supplier->uuid;
        }

        if ($categoryId) {
            $category = Category::where(fn ($query) => $query->where('uuid', $categoryId)->orWhere('public_id', $categoryId))
                ->where(function ($query) {
                    $query->where('company_uuid', session('company'))
                        ->orWhere('owner_uuid', session('company'))
                        ->orWhere('core_category', true);
                })
                ->first();

            if (!$category) {
                return response()->error('Selected product category could not be found.', 422);
            }

            $data['category_uuid'] = $category->uuid;
        }

        return $data;
    }
}
