<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Pallet\Http\Resources\Internal\v1\SalesOrder as SalesOrderResource;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\OrderAllocation;
use Fleetbase\Pallet\Support\OrderFulfilment;
use Fleetbase\Pallet\Support\SalesCancelling;
use Fleetbase\Support\Http;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesOrderController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'sales-order';

    /**
     * Create a new Sales Order.
     *
     * @return \Illuminate\Http\Response
     */
    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
            $data          = $request->input('sales_order');
            $supplierUuid  = data_get($data, 'supplier_uuid');
            $warehouseUuid = data_get($data, 'warehouse_uuid') ?: \Fleetbase\Pallet\Support\Warehouses::defaultUuid();
            $customerUuid  = data_get($data, 'customer_uuid');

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

            if ($customerUuid) {
                $customer = Contact::where('company_uuid', session('company'))
                    ->where(fn ($query) => $query->where('uuid', $customerUuid)->orWhere('public_id', $customerUuid))
                    ->first();

                if (!$customer) {
                    return response()->error('Selected customer could not be found.', 422);
                }

                $customerUuid = $customer->uuid;
            }

            $salesOrder = new SalesOrder([
                'company_uuid'              => session('company'),
                'created_by_uuid'           => session('user'),
                'supplier_uuid'             => $supplierUuid,
                'warehouse_uuid'            => $warehouseUuid,
                'transaction_uuid'          => data_get($data, 'transaction_uuid'),
                'assigned_to_uuid'          => data_get($data, 'assigned_to_uuid'),
                'point_of_contact_uuid'     => data_get($data, 'point_of_contact_uuid'),
                'customer_uuid'             => $customerUuid,
                'customer_type'             => data_get($data, 'customer_type'),
                'status'                    => data_get($data, 'status', 'pending'),
                'reference_code'            => data_get($data, 'reference_code'),
                'reference_url'             => data_get($data, 'reference_url'),
                'customer_reference_code'   => data_get($data, 'customer_reference_code'),
                'description'               => data_get($data, 'description'),
                'comments'                  => data_get($data, 'comments'),
                'currency'                  => data_get($data, 'currency'),
                'meta'                      => data_get($data, 'meta', []),
                'expected_delivery_at'      => data_get($data, 'expected_delivery_at'),
                'order_date_at'             => data_get($data, 'order_date_at', now()),
            ]);

            DB::transaction(function () use ($salesOrder, $data, $warehouseUuid) {
                $salesOrder->save();
                // Lines on the form: an order is created with what it asks for, rather
                // than saved empty and filled in afterwards.
                foreach ((array) data_get($data, 'items', []) as $line) {
                    $quantity = (int) data_get($line, 'quantity', 0);
                    if ($quantity <= 0 || !data_get($line, 'product_uuid')) {
                        continue;
                    }
                    $item = new SalesOrderItem([
                        'company_uuid'       => session('company'),
                        'created_by_uuid'    => session('user'),
                        'sales_order_uuid'   => $salesOrder->uuid,
                        'product_uuid'       => data_get($line, 'product_uuid'),
                        'variant_uuid'       => data_get($line, 'variant_uuid'),
                        'warehouse_uuid'     => $warehouseUuid,
                        'quantity'           => $quantity,
                        'quantity_fulfilled' => 0,
                        'currency'           => data_get($data, 'currency'),
                        'unit_price'         => data_get($line, 'unit_price', 0),
                        'sku'                => data_get($line, 'sku'),
                        'status'             => 'pending',
                    ]);
                    $item->total_price = round((float) $item->unit_price * $quantity, 4);
                    $item->save();
                }
            });

            if (Http::isInternalRequest($request)) {
                $this->resource::wrap($this->resourceSingularlName);
            }

            return new $this->resource($salesOrder);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Every open order's allocation, oldest first: what each line can ship now and
     * what is short, plus holds still active on orders that are already fulfilled.
     *
     * GET sales-orders/allocation
     */
    public function allocationSummary()
    {
        $orders = OrderAllocation::forCompany(session('company'));
        $stale  = \Fleetbase\Pallet\Models\InventoryReservation::where('company_uuid', session('company'))->where('status', 'active')
            ->whereIn('sales_order_uuid', SalesOrder::where('company_uuid', session('company'))->whereIn('status', ['fulfilled', 'cancelled', 'closed'])->select('uuid'))
            ->get(['uuid', 'public_id', 'sales_order_uuid', 'quantity']);

        return response()->json([
            'orders'      => $orders->map(fn ($order) => collect($order)->except('lines')->all() + ['lines' => count($order['lines'])])->values(),
            'stale_holds' => $stale->map(fn ($hold) => ['id' => $hold->public_id, 'uuid' => $hold->uuid, 'sales_order_uuid' => $hold->sales_order_uuid, 'quantity' => (int) $hold->quantity])->values(),
        ]);
    }

    /**
     * One order's allocation: per line, what can ship now (its own holds, then free
     * stock after earlier orders), the FEFO lots and locations it comes from, and what
     * is short with any open purchase order that covers it.
     *
     * GET sales-orders/{id}/allocation
     */
    public function allocation(string $id)
    {
        $order = $this->findOrder($id);
        $entry = OrderAllocation::forOrder($order);

        return response()->json(['allocation' => $entry, 'open' => $entry !== null]);
    }

    /**
     * Backorders: open lines the free stock cannot cover, oldest order first, with
     * the open purchase orders that cover them by expected date.
     *
     * GET sales-orders/backorders
     */
    public function backorders()
    {
        $lines = OrderAllocation::forCompany(session('company'))->flatMap(fn ($order) => collect($order['lines'])->map(fn ($line) => $line + [
            'order_uuid'   => $order['uuid'],
            'order_id'     => $order['id'],
            'order_number' => $order['order_number'],
            'ordered_at'   => $order['created_at'],
        ]))->filter(fn ($line) => $line['outstanding'] > 0)->values();

        $products = \Fleetbase\Pallet\Models\Product::whereIn('uuid', $lines->pluck('product_uuid')->unique())->get(['uuid', 'public_id', 'name', 'sku', 'supplier_uuid'])->keyBy('uuid');

        return response()->json(['lines' => $lines->map(fn ($line) => $line + [
            'product'       => $products[$line['product_uuid']]?->name,
            'product_id'    => $products[$line['product_uuid']]?->public_id,
            'sku'           => $products[$line['product_uuid']]?->sku,
            'supplier_uuid' => $products[$line['product_uuid']]?->supplier_uuid,
        ])->values()]);
    }

    /**
     * Cancel an order that has shipped nothing, or (with `rest`) close what is left of
     * one that has: the shipped units stay shipped, the remainder is closed short, and
     * the order's holds are released.
     *
     * POST sales-orders/{id}/cancel { rest?: bool, reason?: string }
     */
    public function cancel(Request $request, string $id)
    {
        $order   = $this->findOrder($id);
        $shipped = (int) $order->items()->sum('quantity_fulfilled');
        if ($order->status === 'fulfilled') {
            return response()->error("{$order->order_number} is fulfilled; there is nothing left to cancel.", 422);
        }
        if (in_array($order->status, ['cancelled', 'closed'], true)) {
            return response()->json(['status' => $order->status, 'order_number' => $order->order_number]);
        }
        if ($shipped > 0 && !$request->boolean('rest')) {
            return response()->error("{$shipped} units of {$order->order_number} have shipped. Cancel the rest instead; the shipped units stay shipped.", 422);
        }

        try {
            SalesCancelling::cancel($order, ['reason' => $request->input('reason')]);
        } catch (QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
        $order->refresh();

        return response()->json(['status' => $order->status, 'order_number' => $order->order_number]);
    }

    /**
     * Close short: ship nothing more on this order. The same as cancelling the rest.
     *
     * POST sales-orders/{id}/close-short
     */
    public function closeShort(Request $request, string $id)
    {
        $request->merge(['rest' => true]);

        return $this->cancel($request, $id);
    }

    private function findOrder(string $id): SalesOrder
    {
        return SalesOrder::with('items')->where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /**
     * Fulfill a Sales Order.
     *
     * Processes the fulfillment of a SO by deducting inventory for each line item.
     * Supports full and partial fulfillment. Validates that sufficient available
     * stock exists before deducting. Releases any existing reservations.
     *
     * Request body:
     * {
     *   "items": [
     *     {
     *       "uuid": "<sales_order_item_uuid>",
     *       "quantity_fulfilled": 5,
     *       "inventory_uuid": "<uuid>",   // optional: specific inventory record to deduct from
     *       "notes": "Shipped via DHL"    // optional
     *     }
     *   ]
     * }
     *
     * @param string $id The SO public_id or UUID
     *
     * @return \Illuminate\Http\Response
     */
    public function fulfill(Request $request, string $id)
    {
        try {
            // Resolve the SO
            $salesOrder = SalesOrder::where(function ($q) use ($id) {
                $q->where('uuid', $id)->orWhere('public_id', $id);
            })->where('company_uuid', session('company'))->firstOrFail();

            // Guard: cannot fulfill an already-fulfilled or cancelled SO
            if (in_array($salesOrder->status, SalesOrder::ENDED)) {
                return response()->error(
                    "Sales order [{$salesOrder->public_id}] cannot be fulfilled because its status is '{$salesOrder->status}'.",
                    400
                );
            }

            if ($salesOrder->status === 'draft' || $salesOrder->on_hold_at) {
                return response()->error($salesOrder->on_hold_at ? "{$salesOrder->order_number} is on hold. Take it off hold first." : "{$salesOrder->order_number} is a draft. Place it first.", 422);
            }
            if ($request->boolean('close_short') && ($why = Access::refusal('cancel sales-order'))) {
                return response()->error($why, 403);
            }

            $itemsInput = $request->input('items', []);

            if (empty($itemsInput)) {
                return response()->error('No items provided for fulfillment.', 422);
            }

            $fulfilledSummary  = [];
            $insufficientStock = [];

            DB::transaction(function () use ($salesOrder, $itemsInput, &$fulfilledSummary, &$insufficientStock) {
                // fulfilment movements name their order, so the ledger and a lot's
                // trace can say which order took the stock
                $reference = ['reference_type' => 'sales_order', 'reference' => $salesOrder->public_id, 'reference_number' => $salesOrder->order_number ?? $salesOrder->public_id, 'sales_order_uuid' => $salesOrder->uuid];

                foreach ($itemsInput as $itemData) {
                    $itemUuid   = data_get($itemData, 'uuid');
                    $qtyFulfill = (int) data_get($itemData, 'quantity_fulfilled', 0);

                    if ($qtyFulfill <= 0) {
                        continue;
                    }

                    $item = SalesOrderItem::where(fn ($query) => $query->where('uuid', $itemUuid)->orWhere('public_id', $itemUuid))
                        ->where('sales_order_uuid', $salesOrder->uuid)
                        ->first();

                    if (!$item) {
                        continue;
                    }

                    // Cap at outstanding quantity
                    $outstanding  = OrderAllocation::outstanding($item);
                    $qtyToFulfill = min($qtyFulfill, $outstanding);

                    if ($qtyToFulfill <= 0) {
                        continue;
                    }

                    $plan = OrderFulfilment::plan($salesOrder, $item, $qtyToFulfill, data_get($itemData, 'inventory_uuid'));

                    // Every line is checked before the answer, so it names all that is short.
                    if (!$plan->isCovered()) {
                        $insufficientStock[] = [
                            'item_uuid'    => $itemUuid,
                            'product_uuid' => $item->product_uuid,
                            'variant_uuid' => $item->variant_uuid,
                            'requested'    => $qtyToFulfill,
                            'available'    => $plan->covered,
                        ];
                        continue;
                    }

                    $taken = $plan->take(array_merge($reference, array_filter(['sales_order_item_uuid' => $item->uuid, 'note' => data_get($itemData, 'notes')])));

                    // Update the SO line item
                    $newQtyFulfilled          = ($item->quantity_fulfilled ?? 0) + $qtyToFulfill;
                    $item->quantity_fulfilled = $newQtyFulfilled;
                    $item->fulfilled_at       = now();
                    $item->inventory_uuid     = $taken[0]['inventory_uuid'];
                    $item->status             = OrderAllocation::outstanding($item) === 0 ? 'fulfilled' : 'partial';

                    if ($notes = data_get($itemData, 'notes')) {
                        $item->notes = $notes;
                    }

                    $item->save();

                    $fulfilledSummary[] = [
                        'item_uuid'          => $item->uuid,
                        'product_uuid'       => $item->product_uuid,
                        'variant_uuid'       => $item->variant_uuid,
                        'quantity_fulfilled' => $qtyToFulfill,
                        'inventory_uuid'     => $item->inventory_uuid,
                        'taken_from'         => $taken,
                        'status'             => $item->status,
                    ];
                }

                if ($insufficientStock) {
                    // undoes the lines already taken
                    throw new \RuntimeException('Insufficient stock for one or more items.');
                }

                // ----------------------------------------------------------
                // Update the SO status based on all items
                // ----------------------------------------------------------
                $salesOrder->load('items');
                $allItems        = $salesOrder->items;
                $totalItems      = $allItems->count();
                $fulfilledItems  = $allItems->where('status', 'fulfilled')->count();
                $partialItems    = $allItems->where('status', 'partial')->count();

                if ($totalItems > 0 && $fulfilledItems === $totalItems) {
                    // All items fully fulfilled
                    $salesOrder->markAsFulfilled($fulfilledSummary);
                } elseif ($fulfilledItems > 0 || $partialItems > 0) {
                    // Partial fulfillment
                    $salesOrder->markAsPartiallyFulfilled($fulfilledSummary);
                }
            });

            // The fulfil panel's backorder decision: close what did not ship.
            if ($request->boolean('close_short')) {
                $salesOrder->refresh();
                if ($salesOrder->status !== 'fulfilled') {
                    $this->cancel(new Request(['rest' => true, 'reason' => $request->input('close_reason', 'Closed short at fulfilment')]), $salesOrder->uuid);
                }
            }

            // Return the refreshed SO with items
            $salesOrder->refresh();
            $salesOrder->load('items');

            return new SalesOrderResource($salesOrder);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->error('Sales order not found.', 404);
        } catch (\RuntimeException $e) {
            if (!empty($insufficientStock)) {
                return response()->json(['error' => $e->getMessage(), 'insufficient_stock' => $insufficientStock], 422);
            }

            return response()->error($e->getMessage(), 422);
        } catch (QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }
}
