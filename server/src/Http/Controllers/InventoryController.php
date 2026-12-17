<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Pallet\Http\Resources\Internal\v1\IndexInventory;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryController extends PalletResourceController
{
    public $resource = 'inventory';

    public function queryRecord(Request $request)
    {
        $single = $request->boolean('single');
        // sort set null as we handle via custom query
        $request->request->add(['sort' => null]);

        // This listing summarises by product by default — one row per product, its
        // quantities added up across every warehouse — which is what the inventory list
        // and the low/expired stock screens want.
        //
        // It is the wrong shape for anything asking where a product's stock actually is:
        // the rows are already collapsed, so a per-warehouse breakdown cannot be read
        // back out of them. `by_warehouse=1` returns the underlying rows instead, one
        // per product and warehouse, which is what the product panel's Stock by
        // Warehouse table needs.
        //
        // A truthy opt-in rather than `summarize=0`: the client adapter prunes falsy
        // query params, so the zero never reached the server and the default silently
        // won. A flag whose meaning lives in its presence cannot be dropped that way.
        $summarize = !$request->boolean('by_warehouse');

        $data = $this->model->queryFromRequest($request, function ($query) use ($summarize) {
            if ($summarize) {
                // The shift drops a column that summarizeByProduct then replaces with
                // its own aggregates. It belongs inside this branch: on the plain
                // listing there is nothing to put the column back, so the query went
                // out as `select from pallet_inventories` and MySQL rejected it.
                $queryBuilder = $query->getQuery();
                array_shift($queryBuilder->columns);

                $query->summarizeByProduct();
            }
        });

        if ($single) {
            $data = Arr::first($data);

            if (!$data) {
                return response()->error(Str::title($this->resourceSingularlName) . ' not found', 404);
            }

            if (Http::isInternalRequest($request)) {
                IndexInventory::wrap($this->resourceSingularlName);

                return new IndexInventory($data);
            }

            return new IndexInventory($data);
        }

        if (Http::isInternalRequest($request)) {
            IndexInventory::wrap($this->resourcePluralName);

            return IndexInventory::collection($data);
        }

        return IndexInventory::collection($data);
    }

    /**
     * GET pallet/int/v1/inventories/counts.
     *
     * Counts for the stock list's saved views, over rows (one per product, warehouse and
     * lot), honouring the warehouse scope. Each view is counted with the same rule the
     * list filters with.
     */
    public function counts(Request $request)
    {
        $warehouse = $request->input('warehouse');
        $base      = function () use ($warehouse) {
            return Inventory::where('pallet_inventories.company_uuid', session('company'))
                ->when($warehouse, fn ($query) => $query->where('pallet_inventories.warehouse_uuid', $warehouse));
        };

        $views = [];
        foreach (['low', 'out', 'expiring', 'expired', 'quarantined', 'unbinned'] as $view) {
            $query = $base();
            \Fleetbase\Pallet\Http\Filter\InventoryFilter::applyRowView($query, $view);
            $views[$view] = $query->count();
        }

        $totals = $base()->selectRaw('COUNT(*) as rows_count, COALESCE(SUM(quantity), 0) as on_hand, COALESCE(SUM(available_quantity), 0) as available, COALESCE(SUM(reserved_quantity), 0) as reserved, COUNT(DISTINCT batch_uuid) as lots')->first();

        return response()->json([
            'all'       => (int) $totals->rows_count,
            'views'     => $views,
            'on_hand'   => (int) $totals->on_hand,
            'available' => (int) $totals->available,
            'reserved'  => (int) $totals->reserved,
            'lots'      => (int) $totals->lots,
        ]);
    }

    /**
     * Stock by location: each warehouse in scope as zone → location → stock rows, with
     * empty and incomplete locations as rows of their own (so put-away has a target)
     * and the stock in no location as an Unbinned group. With `at`, every quantity is
     * replayed back to that moment from the ledger: the row's on hand less every
     * movement after it.
     *
     * GET inventories/by-location?warehouse=&at=
     */
    public function byLocation(Request $request)
    {
        $at         = $request->filled('at') ? \Illuminate\Support\Carbon::parse($request->input('at'))->endOfDay() : null;
        $warehouses = Warehouse::where('company_uuid', session('company'))
            ->when($request->input('warehouse'), fn ($query, $uuid) => $query->where('uuid', $uuid))
            ->orderBy('name')->get(['uuid', 'public_id', 'name', 'code']);

        $rows = Inventory::with(['product:uuid,public_id,name,sku,photo_uuid', 'batch:uuid,batch_number'])
            ->whereIn('warehouse_uuid', $warehouses->pluck('uuid'))
            ->get();

        $after = collect();
        if ($at) {
            $after = \Fleetbase\Pallet\Models\StockTransaction::whereIn('inventory_uuid', $rows->pluck('uuid'))
                ->whereNotIn('transaction_type', ['reserved', 'released'])
                ->where('created_at', '>', $at)
                ->selectRaw('inventory_uuid, sum(quantity) as moved')->groupBy('inventory_uuid')->pluck('moved', 'inventory_uuid');
        }

        $present = fn ($row) => [
            'uuid'       => $row->uuid,
            'public_id'  => $row->public_id,
            'product'    => $row->product?->name,
            'product_id' => $row->product?->public_id,
            'sku'        => $row->product?->sku,
            'lot'        => $row->batch?->batch_number ?? $row->lot_number,
            'quantity'   => $at ? (int) $row->quantity - (int) ($after[$row->uuid] ?? 0) : (int) $row->quantity,
            'reserved'   => (int) $row->reserved_quantity,
            'available'  => (int) $row->available_quantity,
            'status'     => $row->status,
        ];

        $locations = BinLocation::whereIn('warehouse_uuid', $warehouses->pluck('uuid'))->orderBy('bin_number')->get();
        $zones     = WarehouseZone::whereIn('warehouse_uuid', $warehouses->pluck('uuid'))->orderBy('name')->get();

        $result = $warehouses->map(function ($warehouse) use ($rows, $locations, $zones, $present) {
            $inWarehouse = $rows->where('warehouse_uuid', $warehouse->uuid);
            $located     = fn ($location) => [
                'uuid'       => $location->uuid,
                'public_id'  => $location->public_id,
                'bin_number' => $location->bin_number,
                'capacity'   => (float) $location->capacity,
                'status'     => $location->status === 'inactive' ? 'inactive' : ($location->zone_uuid ? 'active' : 'incomplete'),
                'rows'       => $inWarehouse->where('bin_location_uuid', $location->uuid)->map($present)->filter(fn ($row) => $row['quantity'] !== 0)->values(),
            ];
            $groups = $zones->where('warehouse_uuid', $warehouse->uuid)->map(fn ($zone) => [
                'kind'      => 'zone',
                'name'      => $zone->name,
                'code'      => $zone->code,
                'locations' => $locations->where('zone_uuid', $zone->uuid)->map($located)->values(),
            ])->values()->all();
            $noZone = $locations->where('warehouse_uuid', $warehouse->uuid)->whereNull('zone_uuid');
            if ($noZone->isNotEmpty()) {
                $groups[] = ['kind' => 'no-zone', 'name' => 'No zone', 'code' => null, 'locations' => $noZone->map($located)->values()];
            }

            return [
                'uuid'      => $warehouse->uuid,
                'public_id' => $warehouse->public_id,
                'name'      => $warehouse->name,
                'code'      => $warehouse->code,
                'groups'    => $groups,
                'unbinned'  => $inWarehouse->whereNull('bin_location_uuid')->map($present)->filter(fn ($row) => $row['quantity'] !== 0)->values(),
            ];
        });

        return response()->json(['at' => $at?->toIso8601String(), 'warehouses' => $result->values()]);
    }

    /**
     * Put stock away: move a quantity from this row into a location in the same
     * warehouse. The product, variant and lot travel together, so the stock lands on
     * the row for that product, lot and location (created when there is none) and the
     * ledger gets the pair of movements, out of here and into there.
     *
     * POST inventories/{id}/put-away { bin_location, quantity }
     */
    public function putAway(Request $request, string $id)
    {
        $source   = Inventory::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        $quantity = (int) $request->input('quantity', $source->available_quantity);
        $location = BinLocation::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $request->input('bin_location'))->orWhere('public_id', $request->input('bin_location')))->first();

        if (!$location) {
            return response()->error('Choose a location to put the stock in.', 422);
        }
        if ($location->warehouse_uuid !== $source->warehouse_uuid) {
            return response()->error("{$location->bin_number} is in another warehouse; move stock between warehouses with a transfer.", 422);
        }
        if ($location->uuid === $source->bin_location_uuid) {
            return response()->error("The stock is already in {$location->bin_number}.", 422);
        }
        if ($quantity <= 0 || $quantity > (int) $source->available_quantity) {
            return response()->error("Only {$source->available_quantity} of this row is free to move.", 422);
        }

        $target = DB::transaction(function () use ($source, $location, $quantity) {
            $target = Inventory::firstOrNew([
                'company_uuid'      => $source->company_uuid,
                'warehouse_uuid'    => $source->warehouse_uuid,
                'product_uuid'      => $source->product_uuid,
                'variant_uuid'      => $source->variant_uuid,
                'batch_uuid'        => $source->batch_uuid,
                'bin_location_uuid' => $location->uuid,
            ]);
            if (!$target->exists) {
                $target->fill(Arr::only($source->getAttributes(), ['supplier_uuid', 'lot_number', 'uom', 'unit_cost', 'manufactured_date_at', 'expiry_date_at', 'received_at', 'status']));
                $target->zone_uuid         = $location->zone_uuid;
                $target->created_by_uuid   = session('user');
                $target->quantity          = 0;
                $target->reserved_quantity = 0;
                $target->save();
            }

            $meta = ['from_location' => $source->binLocation?->bin_number, 'to_location' => $location->bin_number, 'reason' => 'put_away'];
            if (!$source->deduct($quantity, 'put_away')) {
                throw new \RuntimeException('The stock row changed while moving; nothing was moved.');
            }
            $target->add($quantity, 'put_away', $meta);

            // An unbinned row emptied by putting it all away is not stock anywhere; left
            // in place it lists as Out of stock beside the row the units went to. The
            // ledger keeps its movements (the row is soft-deleted, not removed).
            if (!$source->bin_location_uuid && (int) $source->quantity === 0 && (int) $source->reserved_quantity === 0) {
                $source->delete();
            }

            return $target;
        });

        return response()->json([
            'moved'  => $quantity,
            'from'   => ['uuid' => $source->uuid, 'quantity' => (int) ($source->fresh()?->quantity ?? 0)],
            'to'     => ['uuid' => $target->uuid, 'location' => $location->bin_number, 'quantity' => (int) $target->quantity],
        ]);
    }

    /**
     * Saving a stock row never writes its on hand, reservations or location: those
     * change only through a movement (an adjustment, a count, a put-away, a receipt),
     * so the ledger always explains the number. The edit form wrote quantity straight
     * to the row with no movement; those fields are now dropped from an update.
     */
    public function updateRecord(Request $request, string $id)
    {
        $payload = $request->input('inventory');
        if (is_array($payload)) {
            $request->merge(['inventory' => Arr::except($payload, ['quantity', 'reserved_quantity', 'available_quantity', 'bin_location_uuid', 'warehouse_uuid', 'product_uuid'])]);
        }

        return parent::updateRecord($request, $id);
    }

    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
            $data      = $request->input('inventory');
            $productId = data_get($data, 'product_uuid');
            $product   = Product::where('company_uuid', session('company'))
                ->where(fn ($query) => $query->where('uuid', $productId)->orWhere('public_id', $productId))
                ->first();

            if (!$product) {
                return response()->error('Product is required to create inventory.', 422);
            }

            $variantUuid = data_get($data, 'variant_uuid');
            if ($product->has_variants && !$variantUuid) {
                return response()->error('Variant is required for inventory on products with variants.', 422);
            }

            if ($variantUuid) {
                $variant = ProductVariant::where('company_uuid', session('company'))
                    ->where('product_uuid', $product->uuid)
                    ->where(fn ($query) => $query->where('uuid', $variantUuid)->orWhere('public_id', $variantUuid))
                    ->first();

                if (!$variant) {
                    return response()->error('Selected variant does not belong to this product.', 422);
                }

                $variantUuid = $variant->uuid;
            }

            $warehouseUuid = data_get($data, 'warehouse_uuid');
            if ($warehouseUuid) {
                $warehouse = Warehouse::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', $warehouseUuid)->orWhere('public_id', $warehouseUuid))
                    ->first();

                if (!$warehouse) {
                    return response()->error('Selected warehouse could not be found.', 422);
                }

                $warehouseUuid = $warehouse->uuid;
            }

            $supplierUuid = data_get($data, 'supplier_uuid');
            if ($supplierUuid) {
                $supplier = Supplier::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', $supplierUuid)->orWhere('public_id', $supplierUuid))
                    ->first();

                if (!$supplier) {
                    return response()->error('Selected supplier could not be found.', 422);
                }

                $supplierUuid = $supplier->uuid;
            }

            $zoneUuid = data_get($data, 'zone_uuid');
            if ($zoneUuid) {
                $zone = WarehouseZone::where('company_uuid', session('company'))
                    ->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))
                    ->where(fn ($query) => $query->where('uuid', $zoneUuid)->orWhere('public_id', $zoneUuid))
                    ->first();

                if (!$zone) {
                    return response()->error('Selected zone could not be found for this warehouse.', 422);
                }

                $zoneUuid = $zone->uuid;
            }

            $binLocationUuid = data_get($data, 'bin_location_uuid');
            if ($binLocationUuid) {
                $binLocation = BinLocation::where('company_uuid', session('company'))
                    ->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))
                    ->where(fn ($query) => $query->where('uuid', $binLocationUuid)->orWhere('public_id', $binLocationUuid))
                    ->first();

                if (!$binLocation) {
                    return response()->error('Selected bin location could not be found for this warehouse.', 422);
                }

                $binLocationUuid = $binLocation->uuid;
                $zoneUuid        = $binLocation->zone_uuid ?? $zoneUuid;
                $warehouseUuid   = $binLocation->warehouse_uuid ?? $warehouseUuid;
            }

            $quantity = (int) data_get($data, 'quantity', 0);

            // batch + inventory must land together — a failed inventory save
            // must not leave an orphaned batch behind
            $inventory = DB::transaction(function () use ($data, $product, $variantUuid, $supplierUuid, $warehouseUuid, $binLocationUuid, $zoneUuid, $quantity) {
                // A lot only where there is one: the product is lot-tracked, or one was typed.
                // Every row used to get a made-up lot, so untracked products carried lots.
                $batchNumber = data_get($data, 'batch.batch_number') ?: data_get($data, 'batch_number') ?: data_get($data, 'lot_number');
                $tracked     = $product->is_lot_tracked || $batchNumber;
                $batch       = $tracked ? new Batch([
                    'company_uuid'        => session('company'),
                    'created_by_uuid'     => session('user'),
                    'product_uuid'        => $product->uuid,
                    'variant_uuid'        => $variantUuid,
                    'batch_number'        => $batchNumber ?: now()->format('Y-m-d-') . strtoupper(Str::random(6)),
                    'quantity'            => $quantity,
                    'expiry_date_at'      => data_get($data, 'expiry_date_at'),
                    'manufacture_date_at' => data_get($data, 'manufacture_date_at'),
                ]) : null;
                $batch?->save();

                $inventory = new Inventory([
                    'company_uuid'      => session('company'),
                    'created_by_uuid'   => session('user'),
                    'product_uuid'      => $product->uuid,
                    'variant_uuid'      => $variantUuid,
                    'supplier_uuid'     => $supplierUuid,
                    'warehouse_uuid'    => $warehouseUuid,
                    'batch_uuid'        => $batch?->uuid,
                    'bin_location_uuid' => $binLocationUuid,
                    'zone_uuid'         => $zoneUuid,
                    'status'            => data_get($data, 'status', 'active'),
                    'quantity'          => $quantity,
                    'min_quantity'      => data_get($data, 'min_quantity', 0),
                    'max_quantity'      => data_get($data, 'max_quantity'),
                    'reorder_point'     => data_get($data, 'reorder_point'),
                    'unit_cost'         => data_get($data, 'unit_cost'),
                    'lot_number'        => data_get($data, 'lot_number'),
                    'serial_number'     => data_get($data, 'serial_number'),
                    'uom'               => data_get($data, 'uom'),
                    'comments'          => data_get($data, 'comments'),
                    'expiry_date_at'    => data_get($data, 'expiry_date_at'),
                    'received_at'       => now(),
                ]);
                $inventory->save();

                return $inventory;
            });

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);
            }

            return new $this->resource($inventory);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }
}
