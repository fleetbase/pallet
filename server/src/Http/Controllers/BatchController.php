<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\Batch as BatchResource;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BatchController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'batch';

    /**
     * A lot row shows where it sits: units on hand across its stock rows, how many
     * warehouses hold it, and whether any of it is quarantined.
     */
    public function onQueryRecord($query)
    {
        static::withStock($query);
    }

    public function onFindRecord($query)
    {
        static::withStock($query);
    }

    public static function withStock($query): void
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('pallet_batches.*');
        }
        $rows = 'from pallet_inventories i where i.batch_uuid = pallet_batches.uuid and i.deleted_at is null';
        $query->selectRaw("(select coalesce(sum(i.quantity), 0) {$rows}) as on_hand")
            ->selectRaw("(select count(distinct i.warehouse_uuid) {$rows} and i.quantity > 0) as warehouses_count")
            ->selectRaw("(select count(*) {$rows} and i.status = 'quarantined') as quarantined_rows");
    }

    /**
     * A lot made by hand: Batches had no create form, so lots only came from receiving.
     * The number is unique per product; an expiry is required for a perishable product;
     * optional opening stock lands as a receipt in a chosen warehouse and location.
     *
     * POST batches { batch: { product_uuid, variant_uuid, batch_number, supplier_lot,
     *   manufacture_date_at, expiry_date_at, opening: { warehouse_uuid, bin_location_uuid, quantity } } }
     */
    public function createRecord(Request $request)
    {
        $data    = $request->input('batch', []);
        $product = Product::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', data_get($data, 'product_uuid'))->orWhere('public_id', data_get($data, 'product_uuid')))->first();
        if (!$product) {
            return response()->error('Choose the product this lot is of.', 422);
        }

        $number = trim((string) data_get($data, 'batch_number'));
        if ($number === '') {
            return response()->error('A lot needs a number.', 422);
        }
        if (Batch::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->where('batch_number', $number)->exists()) {
            return response()->error("Lot {$number} already exists for {$product->name}.", 422);
        }
        if ($product->is_perishable && !data_get($data, 'expiry_date_at')) {
            return response()->error("{$product->name} is perishable, so its lots need an expiry date.", 422);
        }

        $opening   = data_get($data, 'opening', []);
        $quantity  = (int) data_get($opening, 'quantity', 0);
        $warehouse = null;
        $location  = null;
        if ($quantity > 0) {
            $warehouse = Warehouse::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', data_get($opening, 'warehouse_uuid'))->orWhere('public_id', data_get($opening, 'warehouse_uuid')))->first();
            if (!$warehouse) {
                return response()->error('Choose the warehouse the opening stock is in.', 422);
            }
            if (data_get($opening, 'bin_location_uuid')) {
                $location = BinLocation::where('warehouse_uuid', $warehouse->uuid)->where('uuid', data_get($opening, 'bin_location_uuid'))->first();
                if (!$location) {
                    return response()->error('That location is not in the chosen warehouse.', 422);
                }
            }
        }

        $batch = DB::transaction(function () use ($data, $product, $number, $quantity, $warehouse, $location) {
            $batch = Batch::create([
                'company_uuid'        => session('company'),
                'created_by_uuid'     => session('user'),
                'product_uuid'        => $product->uuid,
                'variant_uuid'        => data_get($data, 'variant_uuid'),
                'batch_number'        => $number,
                'manufacture_date_at' => data_get($data, 'manufacture_date_at'),
                'expiry_date_at'      => data_get($data, 'expiry_date_at'),
                'quantity'            => $quantity,
                'meta'                => array_filter(['supplier_lot' => data_get($data, 'supplier_lot')]),
            ]);

            if ($quantity > 0) {
                $row = Inventory::create([
                    'company_uuid'       => session('company'),
                    'created_by_uuid'    => session('user'),
                    'product_uuid'       => $product->uuid,
                    'variant_uuid'       => data_get($data, 'variant_uuid'),
                    'warehouse_uuid'     => $warehouse->uuid,
                    'bin_location_uuid'  => $location?->uuid,
                    'zone_uuid'          => $location?->zone_uuid,
                    'batch_uuid'         => $batch->uuid,
                    'lot_number'         => $number,
                    'expiry_date_at'     => data_get($data, 'expiry_date_at'),
                    'quantity'           => 0,
                    'reserved_quantity'  => 0,
                    'available_quantity' => 0,
                    'status'             => 'active',
                    'received_at'        => now(),
                ]);
                $row->add($quantity, 'received', ['reason' => 'opening stock', 'batch_number' => $number]);
            }

            return $batch;
        });

        if (Http::isInternalRequest($request)) {
            BatchResource::wrap($this->resourceSingularlName);
        }

        return new BatchResource($batch->fresh(['product']));
    }

    /**
     * Where a lot went: every movement of it in and out, with the order or transfer it
     * belonged to, where it sits now, and stock of the same product that a transfer of
     * this lot delivered without the lot (a recall by lot would miss it).
     *
     * GET batches/{id}/trace
     */
    public function trace(string $id)
    {
        $batch = $this->findBatch($id);

        $warehouses = Warehouse::where('company_uuid', session('company'))->pluck('name', 'uuid');
        $movements  = StockTransaction::where('batch_uuid', $batch->uuid)->whereNotIn('transaction_type', ['reserved', 'released'])->orderBy('created_at')->get();

        $orderNumbers = SalesOrder::whereIn('uuid', $movements->map(fn ($tx) => data_get($tx->meta, 'sales_order_uuid'))->filter()->unique())->pluck('order_number', 'uuid');

        $rows = $movements->map(fn ($tx) => [
            'at'        => $tx->created_at,
            'type'      => $tx->transaction_type,
            'quantity'  => (int) $tx->quantity,
            'warehouse' => $warehouses[$tx->destination_uuid ?? data_get($tx->meta, 'warehouse_uuid')] ?? null,
            'reference' => data_get($tx->meta, 'reference_number')
                ?? data_get($tx->meta, 'order_number')
                ?? $orderNumbers[data_get($tx->meta, 'sales_order_uuid')] ?? null
                ?? data_get($tx->meta, 'transfer_number'),
            'to'        => data_get($tx->meta, 'to_location'),
        ]);

        $sits = Inventory::with('binLocation:uuid,bin_number')->where('batch_uuid', $batch->uuid)->where('quantity', '>', 0)->get()->map(fn ($row) => [
            'warehouse' => $warehouses[$row->warehouse_uuid] ?? null,
            'location'  => $row->binLocation?->bin_number,
            'quantity'  => (int) $row->quantity,
            'status'    => $row->status,
        ]);

        // Stock of the same product that carries no lot, in a warehouse this lot is not
        // in. Transfers did not carry the lot, so units that left this lot by transfer
        // can sit elsewhere without it, and a recall by lot would miss them. The trace
        // can only say they might be from this lot; older movements name no transfer.
        $here    = Inventory::where('batch_uuid', $batch->uuid)->where('quantity', '>', 0)->pluck('warehouse_uuid')->unique();
        $missing = Inventory::where('company_uuid', session('company'))->where('product_uuid', $batch->product_uuid)->whereNull('batch_uuid')
            ->where('quantity', '>', 0)->whereNotIn('warehouse_uuid', $here)
            ->selectRaw('warehouse_uuid, sum(quantity) as quantity')->groupBy('warehouse_uuid')->get()
            ->map(fn ($row) => ['warehouse' => $warehouses[$row->warehouse_uuid] ?? null, 'quantity' => (int) $row->quantity])->values();

        $received = (int) $movements->where('transaction_type', 'received')->sum('quantity');
        $shipped  = (int) -$movements->whereIn('transaction_type', ['fulfilled', 'fulfilled_reserved'])->sum('quantity');
        $left     = (int) -$movements->where('transaction_type', 'transferred')->where('quantity', '<', 0)->sum('quantity');

        return response()->json([
            'counts'    => [
                'received'        => $received,
                'on_hand'         => (int) $sits->sum('quantity'),
                'shipped'         => $shipped,
                'transferred_out' => $left,
                'adjusted'        => (int) $movements->where('transaction_type', 'adjusted')->sum('quantity'),
            ],
            'movements' => $rows->values(),
            'sits'      => $sits->values(),
            'missing'   => $missing,
        ]);
    }

    /**
     * Hold every stock row of the lot back from picking, or release it.
     *
     * POST batches/{id}/quarantine { release?: bool, reason?: string }
     */
    public function quarantine(Request $request, string $id)
    {
        $batch   = $this->findBatch($id);
        $release = $request->boolean('release');
        $count   = Inventory::where('batch_uuid', $batch->uuid)->where('status', $release ? 'quarantined' : 'active')->update(['status' => $release ? 'active' : 'quarantined']);

        $meta                      = (array) $batch->meta;
        $meta['quarantined']       = !$release;
        $meta['quarantine_reason'] = $release ? null : $request->input('reason');
        $batch->meta               = $meta;
        $batch->save();

        return response()->json(['batch' => $batch->batch_number, 'rows' => $count, 'quarantined' => !$release]);
    }

    private function findBatch(string $id): Batch
    {
        return Batch::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('id', $id))->firstOrFail();
    }
}
