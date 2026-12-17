<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Pallet\Http\Resources\Internal\v1\PurchaseOrder as PurchaseOrderResource;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Support\PurchaseClosing;
use Fleetbase\Pallet\Support\Purchasing;
use Fleetbase\Pallet\Support\Receiving;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Fleetbase\Support\Http;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
            $data          = (array) $request->input('purchase_order');
            // an order starts as a draft: what an approval rule asks for is checked when it is submitted
            $purchaseOrder = DB::transaction(function () use ($data) {
                $order = Purchasing::save(null, [
                    'supplier_uuid'  => data_get($data, 'supplier_uuid'),
                    'warehouse_uuid' => data_get($data, 'warehouse_uuid') ?: Warehouses::defaultUuid(),
                    'currency'       => data_get($data, 'currency'),
                    'expected_at'    => data_get($data, 'expected_delivery_at'),
                    'order_date'     => data_get($data, 'order_date_at'),
                    'buyer_uuid'     => data_get($data, 'assigned_to_uuid'),
                    'internal_note'  => data_get($data, 'comments'),
                    'source'         => data_get($data, 'source'),
                    'lines'          => collect((array) data_get($data, 'items', []))->filter(fn ($line) => (int) data_get($line, 'quantity') > 0 && data_get($line, 'product_uuid'))->values()->all(),
                ]);
                $order->fill(Arr::only($data, ['transaction_uuid', 'point_of_contact_uuid', 'reference_code', 'reference_url', 'description', 'meta']))->save();

                return $order;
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

    /** The header alone. Where an order stands moves by its own steps, never by writing the status. */
    public function updateRecord(Request $request, string $id)
    {
        $data = (array) $request->input('purchase_order', []);
        $request->merge(['purchase_order' => Arr::except($data, ['status', 'total', 'revision', 'revision_state', 'is_incoming', 'submitted_at', 'submitted_by_uuid', 'approved_at', 'rejected_at', 'sent_at', 'sent_to', 'send_error', 'confirmed_at', 'company_uuid'])]);

        return parent::updateRecord($request, $id);
    }

    /**
     * Cancel an order nothing has been received against. Once units arrived they are stock,
     * and leave by a return to the supplier.
     *
     * POST purchase-orders/{id}/cancel { reason?: string, tell?: bool, message?: string }
     */
    public function cancel(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['status' => ($order = PurchaseClosing::cancel($this->findOrder($id), $request->all()))->status, 'order_number' => $order->order_number]);
    }

    /**
     * Stop waiting for what has not arrived. What was received stays.
     *
     * POST purchase-orders/{id}/close-short { reason?: string, tell?: bool }
     */
    public function closeShort(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['status' => ($order = PurchaseClosing::closeShort($this->findOrder($id), array_filter($request->all())))->status, 'order_number' => $order->order_number]);
    }

    private function findOrder(string $id): PurchaseOrder
    {
        return PurchaseOrder::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /**
     * Receive a purchase order in one request. The receiving sheet has its own endpoints, with a
     * draft and a review; both post through Support/Receiving. A line may come more than once, for
     * several lots. A unit beyond the order needs `accept_over`, on the line or on the whole.
     *
     * POST purchase-orders/{id}/receive
     * { items: [{ uuid, quantity_received, lot_number, serial_number, serials, expiry_date, bin_location_uuid, zone_uuid, notes, accept_over }], accept_over, close_short, close_reason }
     */
    public function receive(Request $request, string $id)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $missing) {
            return response()->error('Purchase order not found.', 404);
        }
        if (in_array($order->status, Receiving::ENDED, true)) {
            return response()->error("Purchase order [{$order->public_id}] cannot be received because its status is '{$order->status}'.", 400);
        }
        $items = collect((array) $request->input('items', []))->filter(fn ($line) => (int) data_get($line, 'quantity_received') > 0);
        if ($items->isEmpty()) {
            return response()->error('No items provided for receipt.', 422);
        }
        $lines = $items->groupBy(fn ($line) => data_get($line, 'uuid'))->map(fn ($same, $uuid) => [
            'item'     => $uuid, 'quantity' => (int) $same->sum('quantity_received'), 'over' => $same->contains(fn ($line) => (bool) data_get($line, 'accept_over')) ? 'accept' : null,
            'lots'     => $same->map(fn ($line) => ['lot' => data_get($line, 'lot_number'), 'quantity' => (int) data_get($line, 'quantity_received'), 'expires' => data_get($line, 'expiry_date')])->values()->all(),
            'serials'  => $same->flatMap(fn ($line) => (array) (data_get($line, 'serials') ?: data_get($line, 'serial_number')))->filter()->values()->all(), 'serial' => data_get($same->first(), 'serial_number'),
            'splits'   => $same->count() > 1 && $same->every(fn ($line) => data_get($line, 'bin_location_uuid')) ? $same->map(fn ($line) => ['location' => data_get($line, 'bin_location_uuid'), 'quantity' => (int) data_get($line, 'quantity_received')])->values()->all() : [],
            'location' => data_get($same->first(), 'bin_location_uuid'), 'zone' => data_get($same->first(), 'zone_uuid'), 'note' => data_get($same->first(), 'notes'),
        ])->values()->all();

        $posted = StockControl::attempt(function () use ($request, $order, $lines) {
            Receiving::post($order, ['lines' => $lines, 'accept_over' => $request->boolean('accept_over'), 'is_checked' => false, 'delivery_note' => $request->input('delivery_note')]);
            $order->refresh();
            // the short-receipt choice: stop waiting for the rest
            if ($request->boolean('close_short') && $order->status !== 'received') {
                $order = PurchaseClosing::closeShort($order, ['reason' => $request->input('close_reason', 'Closed short at receipt')]);
            }

            return ['id' => $order->uuid];
        });

        return $posted->getStatusCode() < 300 ? new PurchaseOrderResource($order->fresh('items')) : $posted;
    }
}
