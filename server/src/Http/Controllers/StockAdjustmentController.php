<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\StockAdjustments;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class StockAdjustmentController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'stock-adjustment';

    /**
     * An adjustment whose stock row or product no longer exists is Orphaned; the list
     * shows it apart from live corrections.
     */
    public function onQueryRecord($query)
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('pallet_stock_adjustment.*');
        }
        $query->selectRaw('(not exists (select 1 from pallet_inventories i where i.uuid = pallet_stock_adjustment.inventory_uuid and i.deleted_at is null) '
            . 'or not exists (select 1 from pallet_products p where p.uuid = pallet_stock_adjustment.product_uuid and p.deleted_at is null)) as orphaned');
    }

    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);

            $data              = $request->input('stock_adjustment', []);
            $type              = data_get($data, 'type', 'correction');
            $requestedQuantity = (int) data_get($data, 'quantity', 0);

            // a count can be zero; anything else moves at least one unit
            if ($requestedQuantity < (in_array($type, ['correction', 'count']) && is_numeric(data_get($data, 'quantity')) ? 0 : 1)) {
                return response()->error('Quantity must be greater than zero.', 422);
            }

            $productId = data_get($data, 'product_uuid');
            $product   = Product::where('company_uuid', session('company'))
                ->where(fn ($query) => $query->where('uuid', $productId)->orWhere('public_id', $productId))
                ->first();

            if (!$product) {
                return response()->error('Product is required for stock adjustments.', 422);
            }

            // An adjustment against an exact stock row takes the row's variant and
            // warehouse; the caller chose the row, not those separately.
            if (data_get($data, 'inventory_uuid')) {
                $row = Inventory::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', data_get($data, 'inventory_uuid'))->orWhere('public_id', data_get($data, 'inventory_uuid')))
                    ->first();
                if (!$row) {
                    return response()->error('That stock row could not be found.', 422);
                }
                $data['variant_uuid']   = $row->variant_uuid;
                $data['warehouse_uuid'] = $row->warehouse_uuid;
            }

            if ($product->has_variants && !data_get($data, 'variant_uuid')) {
                return response()->error('Variant is required for stock adjustments on products with variants.', 422);
            }

            if (data_get($data, 'variant_uuid')) {
                $variantId = data_get($data, 'variant_uuid');
                $variant   = ProductVariant::where('company_uuid', session('company'))
                    ->where('product_uuid', $product->uuid)
                    ->where(fn ($query) => $query->where('uuid', $variantId)->orWhere('public_id', $variantId))
                    ->first();

                if (!$variant) {
                    return response()->error('Selected variant does not belong to this product.', 422);
                }

                $data['variant_uuid'] = $variant->uuid;
            }

            if (!data_get($data, 'warehouse_uuid')) {
                $data['warehouse_uuid'] = \Fleetbase\Pallet\Support\Warehouses::defaultUuid();
            }
            if (!data_get($data, 'warehouse_uuid')) {
                return response()->error('Warehouse is required for stock adjustments.', 422);
            }

            $warehouseId = data_get($data, 'warehouse_uuid');
            $warehouse   = Warehouse::where('company_uuid', session('company'))
                ->where(fn ($query) => $query->where('uuid', $warehouseId)->orWhere('public_id', $warehouseId))
                ->first();

            if (!$warehouse) {
                return response()->error('Selected warehouse could not be found.', 422);
            }

            $data['product_uuid']   = $product->uuid;
            $data['warehouse_uuid'] = $warehouse->uuid;
            if (data_get($data, 'inventory_uuid')) {
                unset($data['new_row']);
            } elseif (is_array(data_get($data, 'new_row'))) {
                if ($product->is_lot_tracked && trim((string) data_get($data, 'new_row.lot_number')) === '') {
                    return response()->error('It is lot-tracked, so a new row needs a lot.', 422);
                }
                if ($product->is_perishable && !data_get($data, 'new_row.expires_at')) {
                    return response()->error('It is perishable, so a new row needs an expiry date.', 422);
                }
                if (!$product->mayBeStockedIn($warehouse->uuid)) {
                    return response()->error("{$product->name} may not be stocked in {$warehouse->name}. Its edit sheet says where it may.", 422);
                }
            }

            if ($request->boolean('dry_run') || data_get($data, 'dry_run')) {
                return response()->json(StockAdjustments::preview($data, $type, $requestedQuantity, $product));
            }

            $adjustment = StockAdjustments::make($data, $type, $requestedQuantity, $product);

            $adjustment->load(['product', 'variant', 'inventory', 'warehouse']);

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);
            }

            return new $this->resource($adjustment);
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /** POST stock-adjustments/{id}/approve: whoever asked cannot also approve, unless they run the organisation. */
    public function approve(string $id)
    {
        return $this->decide($id, fn (StockAdjustment $adjustment) => StockAdjustments::approve($adjustment));
    }

    /** POST stock-adjustments/{id}/reject { reason } */
    public function reject(Request $request, string $id)
    {
        return $this->decide($id, fn (StockAdjustment $adjustment) => StockAdjustments::reject($adjustment, $request->input('reason')));
    }

    /** POST stock-adjustments/{id}/reverse { reason_code, note, dry_run } */
    public function reverse(string $id, ?Request $request = null)
    {
        $with = ($request ?? request())->only(['reason_code', 'note']);
        if (($request ?? request())->boolean('dry_run')) {
            try {
                return response()->json(StockAdjustments::reverse($this->adjustment($id), $with + ['dry_run' => true]));
            } catch (\RuntimeException $e) {
                return response()->error($e->getMessage(), 422);
            }
        }

        return $this->respond(fn () => StockAdjustments::reverse($this->adjustment($id), $with));
    }

    /** GET stock-adjustments/counts */
    public function counts()
    {
        $counts = StockAdjustment::where('company_uuid', session('company'))->selectRaw("COALESCE(status, 'posted') as status, COUNT(*) as count")->groupByRaw("COALESCE(status, 'posted')")->toBase()->pluck('count', 'status')->map(fn ($count) => (int) $count);

        return response()->json(['total' => $counts->sum(), 'statuses' => $counts]);
    }

    protected function decide(string $id, \Closure $decision)
    {
        $adjustment = $this->adjustment($id);
        if ($why = StockAdjustments::cannotDecide($adjustment)) {
            return response()->error($why, 403);
        }

        return $this->respond(fn () => $decision($adjustment));
    }

    protected function respond(\Closure $action)
    {
        try {
            $adjustment = $action();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
        $this->resource::wrap($this->resourceSingularlName);

        return new $this->resource($adjustment->load(['product', 'variant', 'inventory', 'warehouse']));
    }

    protected function adjustment(string $id): StockAdjustment
    {
        return StockAdjustment::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
