<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who a product can be bought from, and on what terms. A product that only had the old
 * single supplier shows it as its one, preferred, row until terms are saved for it.
 */
class ProductSupplierController extends PalletResourceController
{
    public $resource = 'product-supplier';

    public const TERMS = ['supplier_sku', 'lead_time_days', 'min_order_quantity', 'pack_size', 'unit_cost', 'currency', 'notes'];

    public function index(string $product)
    {
        return response()->json(['suppliers' => $this->rows($this->product($product))]);
    }

    public function store(Request $request, string $product)
    {
        $product  = $this->product($product);
        $supplier = Supplier::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('supplier'))->orWhere('public_id', $request->input('supplier')))->first();
        if (!$supplier) {
            return response()->error('Choose a supplier.', 422);
        }
        $this->adopt($product);
        if (ProductSupplier::where('product_uuid', $product->uuid)->where('supplier_uuid', $supplier->uuid)->exists()) {
            return response()->error("{$supplier->name} already supplies this product.", 422);
        }

        DB::transaction(function () use ($request, $product, $supplier) {
            $first = !ProductSupplier::where('product_uuid', $product->uuid)->exists();
            $row   = ProductSupplier::create(array_merge($this->terms($request), ['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'product_uuid' => $product->uuid, 'supplier_uuid' => $supplier->uuid]));
            if ($first || $request->boolean('is_preferred')) {
                $row->prefer();
            }
        });

        return $this->index($product->uuid);
    }

    public function update(Request $request, string $product, string $row)
    {
        $product = $this->product($product);
        $row     = $this->row($product, $row);
        $row->fill($this->terms($request))->save();
        if ($request->boolean('is_preferred') && !$row->is_preferred) {
            DB::transaction(fn () => $row->prefer());
        }

        return $this->index($product->uuid);
    }

    public function destroy(string $product, string $row)
    {
        $product = $this->product($product);
        $row     = $this->row($product, $row);
        DB::transaction(function () use ($product, $row) {
            $row->delete();
            if ($row->is_preferred) {
                $next = ProductSupplier::where('product_uuid', $product->uuid)->orderBy('created_at')->first();
                $next ? $next->prefer() : Product::where('uuid', $product->uuid)->update(['supplier_uuid' => null]);
            }
        });

        return $this->index($product->uuid);
    }

    protected function terms(Request $request): array
    {
        $request->validate(['lead_time_days' => 'nullable|integer|min:0|max:999', 'min_order_quantity' => 'nullable|integer|min:0', 'pack_size' => 'nullable|integer|min:1', 'unit_cost' => 'nullable|numeric|min:0']);

        return $request->only(self::TERMS);
    }

    /** A product's old supplier_uuid becomes its first row, so adding a second keeps it. */
    protected function adopt(Product $product): void
    {
        if ($product->supplier_uuid && !ProductSupplier::where('product_uuid', $product->uuid)->exists()) {
            ProductSupplier::create(['company_uuid' => $product->company_uuid, 'product_uuid' => $product->uuid, 'supplier_uuid' => $product->supplier_uuid, 'currency' => $product->currency, 'is_preferred' => true]);
        }
    }

    protected function rows(Product $product): array
    {
        $rows = ProductSupplier::with('supplier')->where('product_uuid', $product->uuid)->orderByDesc('is_preferred')->orderBy('created_at')->get();
        if ($rows->isEmpty() && $product->supplier_uuid && $product->supplier) {
            $rows = collect([(new ProductSupplier(['supplier_uuid' => $product->supplier_uuid, 'currency' => $product->currency, 'is_preferred' => true]))->setRelation('supplier', $product->supplier)]);
        }
        $received = DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')
            ->where('i.product_uuid', $product->uuid)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->where('i.quantity_received', '>', 0)
            ->orderByDesc(DB::raw('COALESCE(i.received_at, o.updated_at)'))
            ->get(['o.supplier_uuid', 'o.public_id', 'o.order_number', 'i.quantity_received', 'i.unit_cost', 'i.unit_price', DB::raw('COALESCE(i.received_at, o.updated_at) as received_at')])->groupBy('supplier_uuid');

        return $rows->map(function ($row) use ($received) {
            $receipts = $received->get($row->supplier_uuid, collect());
            $costed   = $receipts->first(fn ($receipt) => (float) ($receipt->unit_cost ?? $receipt->unit_price) > 0);

            return [
                'id'                 => $row->uuid ?: 'legacy',
                'supplier_uuid'      => $row->supplier_uuid,
                'supplier_id'        => $row->supplier?->public_id,
                'name'               => $row->supplier?->name,
                'email'              => $row->supplier?->email,
                'phone'              => $row->supplier?->phone,
                'supplier_sku'       => $row->supplier_sku,
                'lead_time_days'     => $row->lead_time_days,
                'min_order_quantity' => $row->min_order_quantity,
                'pack_size'          => $row->pack_size,
                'unit_cost'          => $row->unit_cost !== null ? (float) $row->unit_cost : null,
                'currency'           => $row->currency,
                'notes'              => $row->notes,
                'is_preferred'       => (bool) $row->is_preferred,
                'last_cost'          => $costed ? (float) ($costed->unit_cost ?? $costed->unit_price) : null,
                'last_received_at'   => $receipts->first()?->received_at,
                'receipts'           => $receipts->take(8)->map(fn ($receipt) => ['order' => $receipt->order_number ?? $receipt->public_id, 'order_id' => $receipt->public_id, 'quantity' => (int) $receipt->quantity_received, 'unit_cost' => (float) ($receipt->unit_cost ?? $receipt->unit_price) ?: null, 'received_at' => $receipt->received_at])->values(),
            ];
        })->values()->all();
    }

    protected function row(Product $product, string $id): ProductSupplier
    {
        $this->adopt($product);

        return ProductSupplier::where('product_uuid', $product->uuid)->when($id !== 'legacy', fn ($query) => $query->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)))->firstOrFail();
    }

    protected function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
