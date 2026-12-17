<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Pallet\Http\Resources\Internal\v1\PurchaseOrder as PurchaseOrderResource;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'purchase-order';

    /**
     * Create a new Purchase Order.
     *
     * @return \Illuminate\Http\Response
     */
    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
            $data          = $request->input('purchase_order');
            $supplierUuid  = data_get($data, 'supplier_uuid');
            $warehouseUuid = data_get($data, 'warehouse_uuid');

            if ($supplierUuid) {
                $supplier = Supplier::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', $supplierUuid)->orWhere('public_id', $supplierUuid))
                    ->first();

                if (!$supplier) {
                    return response()->error('Selected supplier could not be found.', 422);
                }

                $supplierUuid = $supplier->uuid;
            }

            if ($warehouseUuid) {
                $warehouse = Warehouse::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', $warehouseUuid)->orWhere('public_id', $warehouseUuid))
                    ->first();

                if (!$warehouse) {
                    return response()->error('Selected warehouse could not be found.', 422);
                }

                $warehouseUuid = $warehouse->uuid;
            }

            $purchaseOrder = new PurchaseOrder([
                'company_uuid'          => session('company'),
                'created_by_uuid'       => session('user'),
                'supplier_uuid'         => $supplierUuid,
                'warehouse_uuid'        => $warehouseUuid,
                'transaction_uuid'      => data_get($data, 'transaction_uuid'),
                'assigned_to_uuid'      => data_get($data, 'assigned_to_uuid'),
                'point_of_contact_uuid' => data_get($data, 'point_of_contact_uuid'),
                'status'                => data_get($data, 'status', 'pending'),
                'reference_code'        => data_get($data, 'reference_code'),
                'reference_url'         => data_get($data, 'reference_url'),
                'description'           => data_get($data, 'description'),
                'comments'              => data_get($data, 'comments'),
                'currency'              => data_get($data, 'currency'),
                'meta'                  => data_get($data, 'meta', []),
                'expected_delivery_at'  => data_get($data, 'expected_delivery_at'),
                'order_created_at'      => data_get($data, 'order_date_at', now()),
            ]);

            DB::transaction(function () use ($purchaseOrder, $data) {
                $purchaseOrder->save();
                // Lines on the form, so an order is created with what it orders.
                foreach ((array) data_get($data, 'items', []) as $line) {
                    $quantity = (int) data_get($line, 'quantity', 0);
                    if ($quantity <= 0 || !data_get($line, 'product_uuid')) {
                        continue;
                    }
                    $item = new PurchaseOrderItem([
                        'company_uuid'        => session('company'),
                        'created_by_uuid'     => session('user'),
                        'purchase_order_uuid' => $purchaseOrder->uuid,
                        'product_uuid'        => data_get($line, 'product_uuid'),
                        'variant_uuid'        => data_get($line, 'variant_uuid'),
                        'warehouse_uuid'      => $purchaseOrder->warehouse_uuid,
                        'quantity'            => $quantity,
                        'quantity_received'   => 0,
                        'currency'            => $purchaseOrder->currency,
                        'unit_cost'           => data_get($line, 'unit_cost', 0),
                        'unit_price'          => data_get($line, 'unit_cost', 0),
                        'sku'                 => data_get($line, 'sku'),
                        'status'              => 'pending',
                        'meta'                => array_filter(['for_sales_order' => data_get($line, 'for_sales_order')]),
                    ]);
                    $item->total_price = round((float) $item->unit_cost * $quantity, 4);
                    $item->save();
                }
            });

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);
            }

            return new $this->resource($purchaseOrder);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Cancel an order nothing has been received against. Once units arrived the order
     * cannot be cancelled: they are stock now, and leave by a return to the supplier.
     *
     * POST purchase-orders/{id}/cancel { reason?: string }
     */
    public function cancel(Request $request, string $id)
    {
        $order    = $this->findOrder($id);
        $received = (int) PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->sum('quantity_received');
        if ($received > 0) {
            return response()->error("{$received} units of {$order->order_number} have been received, so it cannot be cancelled. Close it short to stop waiting for the rest, or return the units to the supplier.", 422);
        }
        if (in_array($order->status, ['cancelled', 'received', 'closed'])) {
            return response()->error("{$order->order_number} is already {$order->status}.", 422);
        }
        $order->status = 'cancelled';
        $order->meta   = array_merge((array) $order->meta, ['closed_reason' => $request->input('reason'), 'closed_at' => now()->toIso8601String()]);
        $order->save();

        return response()->json(['status' => 'cancelled', 'order_number' => $order->order_number]);
    }

    /**
     * Stop waiting for what has not arrived: the outstanding quantity on each line is
     * closed short and the order is closed. What was received stays.
     *
     * POST purchase-orders/{id}/close-short { reason?: string }
     */
    public function closeShort(Request $request, string $id)
    {
        $order = $this->findOrder($id);
        DB::transaction(function () use ($order, $request) {
            foreach (PurchaseOrderItem::where('purchase_order_uuid', $order->uuid)->get() as $item) {
                $left = max(0, (int) $item->quantity - (int) $item->quantity_received);
                if ($left > 0) {
                    $item->meta = array_merge((array) $item->meta, ['closed_short' => $left]);
                    $item->save();
                }
            }
            $order->status = 'closed';
            $order->meta   = array_merge((array) $order->meta, ['closed_reason' => $request->input('reason', 'Closed short'), 'closed_at' => now()->toIso8601String()]);
            $order->save();
        });

        return response()->json(['status' => 'closed', 'order_number' => $order->order_number]);
    }

    private function findOrder(string $id): PurchaseOrder
    {
        return PurchaseOrder::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /**
     * Receive a Purchase Order.
     *
     * Processes the receipt of goods against a PO. For each line item it either
     * creates a new Inventory record or increments an existing one in the target
     * warehouse. Supports full and partial receipts.
     *
     * Request body:
     * {
     *   "items": [
     *     {
     *       "uuid": "<purchase_order_item_uuid>",
     *       "quantity_received": 10,
     *       "lot_number": "LOT-001",
     *       "serial_number": "SN-001",
     *       "expiry_date": "2026-12-31",
     *       "bin_location_uuid": "<uuid>",
     *       "zone_uuid": "<uuid>",
     *       "notes": "Received in good condition"
     *     }
     *   ]
     * }
     *
     * @param string $id The PO public_id or UUID
     *
     * @return \Illuminate\Http\Response
     */
    public function receive(Request $request, string $id)
    {
        try {
            // Resolve the PO
            $purchaseOrder = PurchaseOrder::where(function ($q) use ($id) {
                $q->where('uuid', $id)->orWhere('public_id', $id);
            })->where('company_uuid', session('company'))->firstOrFail();

            // Guard: cannot receive an already-received or cancelled PO
            if (in_array($purchaseOrder->status, ['received', 'cancelled', 'closed'])) {
                return response()->error(
                    "Purchase order [{$purchaseOrder->public_id}] cannot be received because its status is '{$purchaseOrder->status}'.",
                    400
                );
            }

            $itemsInput = $request->input('items', []);

            if (empty($itemsInput)) {
                return response()->error('No items provided for receipt.', 422);
            }

            // Checked before anything is written, every line at once, so one response names
            // every problem: more than is outstanding, a lot-tracked product without a lot,
            // a perishable product without an expiry. Nothing is capped silently.
            $problems = $this->receiptProblems($purchaseOrder, $itemsInput, $request->boolean('accept_over'));
            if ($problems) {
                return response()->error(implode(' ', $problems), 422);
            }

            $receivedSummary = [];

            DB::transaction(function () use ($purchaseOrder, $itemsInput, &$receivedSummary) {
                foreach ($itemsInput as $itemData) {
                    $itemUuid        = data_get($itemData, 'uuid');
                    $qtyReceived     = (int) data_get($itemData, 'quantity_received', 0);
                    $lotNumber       = data_get($itemData, 'lot_number');
                    $serialNumber    = data_get($itemData, 'serial_number');
                    $expiryDate      = data_get($itemData, 'expiry_date');
                    $binLocationUuid = data_get($itemData, 'bin_location_uuid');
                    $zoneUuid        = data_get($itemData, 'zone_uuid');
                    $notes           = data_get($itemData, 'notes');

                    if ($qtyReceived <= 0) {
                        continue;
                    }

                    // Resolve the line item — must belong to this PO
                    $item = PurchaseOrderItem::where(function ($query) use ($itemUuid) {
                        $query->where('uuid', $itemUuid)->orWhere('public_id', $itemUuid);
                    })
                        ->where('purchase_order_uuid', $purchaseOrder->uuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$item) {
                        continue;
                    }

                    // Never capped: receiptProblems() already refused units beyond the
                    // order unless the receiver chose to accept them, and then every unit
                    // that arrived is stock and the line records how many were over.
                    $qtyToReceive = $qtyReceived;
                    $over         = max(0, $qtyReceived - (int) $item->outstanding_quantity);
                    if ($over > 0) {
                        $item->meta = array_merge((array) $item->meta, ['over_received' => (int) data_get($item->meta, 'over_received', 0) + $over]);
                    }

                    // ----------------------------------------------------------
                    // Create or increment the Inventory record
                    // ----------------------------------------------------------
                    $warehouseUuid = $item->warehouse_uuid ?? $purchaseOrder->warehouse_uuid ?? null;

                    if (!$warehouseUuid) {
                        throw new \RuntimeException('A warehouse is required before purchase order items can be received.');
                    }

                    if ($zoneUuid) {
                        $zone = WarehouseZone::where('company_uuid', $purchaseOrder->company_uuid)
                            ->where('warehouse_uuid', $warehouseUuid)
                            ->where(fn ($query) => $query->where('uuid', $zoneUuid)->orWhere('public_id', $zoneUuid))
                            ->first();

                        if (!$zone) {
                            throw new \RuntimeException('Selected receiving zone could not be found for this warehouse.');
                        }

                        $zoneUuid = $zone->uuid;
                    }

                    if ($binLocationUuid) {
                        $binLocation = BinLocation::where('company_uuid', $purchaseOrder->company_uuid)
                            ->where('warehouse_uuid', $warehouseUuid)
                            ->where(fn ($query) => $query->where('uuid', $binLocationUuid)->orWhere('public_id', $binLocationUuid))
                            ->first();

                        if (!$binLocation) {
                            throw new \RuntimeException('Selected receiving bin could not be found for this warehouse.');
                        }

                        $binLocationUuid = $binLocation->uuid;
                        $zoneUuid        = $binLocation->zone_uuid ?? $zoneUuid;
                    }

                    $inventoryQuery = Inventory::where('company_uuid', $purchaseOrder->company_uuid)
                        ->where('product_uuid', $item->product_uuid)
                        ->where('variant_uuid', $item->variant_uuid)
                        ->where('warehouse_uuid', $warehouseUuid);

                    // Added to a row only when it is the same stock in the same place. A
                    // blank lot, serial or bin means "none", not "any": matching any put
                    // untracked units into whichever lot or bin came first.
                    $inventoryQuery
                        ->when(
                            $lotNumber,
                            fn ($query) => $query->where(fn ($where) => $where->where('lot_number', $lotNumber)->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', $lotNumber))),
                            fn ($query) => $query->whereNull('lot_number')->whereNull('batch_uuid')
                        )
                        ->where('serial_number', $serialNumber ?: null)
                        ->where('bin_location_uuid', $binLocationUuid ?: null)
                        ->whereIn('status', ['active', 'available']);

                    $inventory = $inventoryQuery->lockForUpdate()->first();

                    // Every movement this receipt writes names the order and line it came
                    // from, so the ledger can answer "where did these units come from".
                    $reference = array_filter([
                        'source'                   => 'purchase_order_receipt',
                        'reference_type'           => 'purchase_order',
                        'reference'                => $purchaseOrder->public_id,
                        'reference_number'         => $purchaseOrder->order_number ?? null,
                        'purchase_order_uuid'      => $purchaseOrder->uuid,
                        'purchase_order_item_uuid' => $item->uuid,
                        'lot_number'               => $lotNumber,
                        'expiry_date'              => $expiryDate,
                        'note'                     => $notes,
                    ], fn ($value) => $value !== null && $value !== '');

                    if ($inventory) {
                        // Increment existing inventory
                        $inventory->unit_cost ??= $item->line_cost;
                        $inventory->add($qtyToReceive, 'received', $reference);
                        if ($notes) {
                            $inventory->comments = $notes;
                            $inventory->save();
                        }
                    } else {
                        // Created empty and then received into, so the one movement it writes
                        // carries the order reference rather than the generic create entry.
                        $inventory = Inventory::create([
                            'company_uuid'       => $purchaseOrder->company_uuid,
                            'created_by_uuid'    => session('user'),
                            'supplier_uuid'      => $purchaseOrder->supplier_uuid,
                            'product_uuid'       => $item->product_uuid,
                            'variant_uuid'       => $item->variant_uuid,
                            'warehouse_uuid'     => $warehouseUuid,
                            'bin_location_uuid'  => $binLocationUuid,
                            'zone_uuid'          => $zoneUuid,
                            'quantity'           => 0,
                            'available_quantity' => 0,
                            'reserved_quantity'  => 0,
                            'unit_cost'          => $item->line_cost,
                            'lot_number'         => $lotNumber,
                            'serial_number'      => $serialNumber,
                            'expiry_date_at'     => $expiryDate,
                            'received_at'        => now(),
                            'comments'           => $notes,
                            'status'             => 'active',
                        ]);
                        $inventory->add($qtyToReceive, 'received', $reference);
                    }

                    // ----------------------------------------------------------
                    // Update the PO line item
                    // ----------------------------------------------------------
                    $newQtyReceived          = $item->quantity_received + $qtyToReceive;
                    $item->quantity_received = $newQtyReceived;
                    $item->received_at       = now();
                    $item->status            = ($newQtyReceived >= $item->quantity) ? 'received' : 'partial';
                    $item->save();

                    $receivedSummary[] = [
                        'item_uuid'         => $item->uuid,
                        'product_uuid'      => $item->product_uuid,
                        'variant_uuid'      => $item->variant_uuid,
                        'quantity_received' => $qtyToReceive,
                        'inventory_uuid'    => $inventory->uuid,
                        'status'            => $item->status,
                    ];
                }

                // ----------------------------------------------------------
                // Update the PO status based on all items
                // ----------------------------------------------------------
                $purchaseOrder->load('items');
                $allItems      = $purchaseOrder->items;
                $totalItems    = $allItems->count();
                $receivedItems = $allItems->where('status', 'received')->count();
                $partialItems  = $allItems->where('status', 'partial')->count();

                if ($totalItems > 0 && $receivedItems === $totalItems) {
                    // All items fully received
                    $purchaseOrder->markAsReceived($receivedSummary);
                } elseif ($receivedItems > 0 || $partialItems > 0) {
                    // Partial receipt
                    $purchaseOrder->markAsPartiallyReceived($receivedSummary);
                }
            });

            // The receive panel's short-receipt choice: stop waiting for the rest.
            $purchaseOrder->refresh();
            if ($request->boolean('close_short') && $purchaseOrder->status !== 'received') {
                $this->closeShort(new Request(['reason' => $request->input('close_reason', 'Closed short at receipt')]), $purchaseOrder->uuid);
                $purchaseOrder->refresh();
            }

            // Return the refreshed PO with items
            $purchaseOrder->load('items');

            return new PurchaseOrderResource($purchaseOrder);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->error('Purchase order not found.', 404);
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * What stops a receipt, in words a receiver can act on, one sentence per problem.
     *
     * @return string[]
     */
    protected function receiptProblems(PurchaseOrder $purchaseOrder, array $itemsInput, bool $acceptOver = false): array
    {
        $problems = [];

        foreach ($itemsInput as $itemData) {
            $quantity = (int) data_get($itemData, 'quantity_received', 0);
            if ($quantity <= 0) {
                continue;
            }

            $itemUuid = data_get($itemData, 'uuid');
            $item     = PurchaseOrderItem::with('product')
                ->where(fn ($query) => $query->where('uuid', $itemUuid)->orWhere('public_id', $itemUuid))
                ->where('purchase_order_uuid', $purchaseOrder->uuid)
                ->first();

            if (!$item) {
                $problems[] = 'A line on this receipt is not on the order.';
                continue;
            }

            $name        = data_get($item, 'product.name') ?? $item->sku ?? 'A line';
            $outstanding = (int) $item->outstanding_quantity;

            if ($quantity > $outstanding && !$acceptOver && !data_get($itemData, 'accept_over')) {
                $problems[] = "{$name}: {$quantity} is more than the {$outstanding} outstanding. Accept the extra units or enter {$outstanding}.";
            }
            if (data_get($item, 'product.is_lot_tracked') && !data_get($itemData, 'lot_number')) {
                $problems[] = "{$name} is lot-tracked; enter a lot number.";
            }
            if (data_get($item, 'product.is_perishable') && !data_get($itemData, 'expiry_date')) {
                $problems[] = "{$name} is perishable; enter an expiry date.";
            }
        }

        return $problems;
    }
}
