<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\StockTransfer as StockTransferResource;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\StockTransferItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockTransferController extends PalletResourceController
{
    public $resource = 'stock-transfer';

    public function createRecord(Request $request)
    {
        $this->validateRequest($request);

        $data              = $request->input('stock_transfer');
        $fromWarehouseUuid = data_get($data, 'from_warehouse_uuid');
        $toWarehouseUuid   = data_get($data, 'to_warehouse_uuid');
        $fromWarehouse     = $this->findWarehouse($fromWarehouseUuid);
        $toWarehouse       = $this->findWarehouse($toWarehouseUuid);

        if (!$fromWarehouse || !$toWarehouse) {
            return response()->error('Select both source and destination warehouses.', 422);
        }

        if ($fromWarehouse->uuid === $toWarehouse->uuid) {
            return response()->error('Source and destination warehouses must be different.', 422);
        }

        $transfer = new StockTransfer([
            'company_uuid'         => session('company'),
            'from_warehouse_uuid'  => $fromWarehouse->uuid,
            'to_warehouse_uuid'    => $toWarehouse->uuid,
            'type'                 => data_get($data, 'type', 'standard'),
            'status'               => data_get($data, 'status', 'pending'),
            'requested_by_uuid'    => data_get($data, 'requested_by_uuid', session('user')),
            'approved_by_uuid'     => data_get($data, 'approved_by_uuid'),
            'notes'                => data_get($data, 'notes'),
            'meta'                 => data_get($data, 'meta', []),
        ]);

        DB::transaction(function () use ($transfer, $data) {
            $transfer->save();
            // Lines on the form, each optionally naming the lot that travels.
            foreach ((array) data_get($data, 'items', []) as $line) {
                $quantity = (int) data_get($line, 'quantity', 0);
                if ($quantity <= 0 || !data_get($line, 'product_uuid')) {
                    continue;
                }
                StockTransferItem::create([
                    'company_uuid'        => session('company'),
                    'stock_transfer_uuid' => $transfer->uuid,
                    'product_uuid'        => data_get($line, 'product_uuid'),
                    'variant_uuid'        => data_get($line, 'variant_uuid'),
                    'quantity'            => $quantity,
                    'quantity_received'   => 0,
                    'lot_number'          => data_get($line, 'lot_number') ?: null,
                ]);
            }
        });

        if (Http::isInternalRequest($request)) {
            StockTransferResource::wrap($this->resourceSingularlName);
        }

        return new StockTransferResource($transfer);
    }

    public function approve(string $id)
    {
        $transfer = $this->findTransfer($id);

        try {
            $transfer->approve(session('user'));
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new StockTransferResource($transfer->fresh());
    }

    public function ship(string $id)
    {
        $transfer = $this->findTransfer($id);

        try {
            $transfer->ship();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new StockTransferResource($transfer->fresh());
    }

    /**
     * POST stock-transfers/{id}/receive { items?: [{ uuid, quantity }], lost?: bool, note?: string }.
     */
    public function receive(Request $request, string $id)
    {
        $transfer = $this->findTransfer($id);
        $arrived  = $request->has('items') ? collect($request->input('items', []))->mapWithKeys(fn ($line) => [data_get($line, 'uuid') => (int) data_get($line, 'quantity', 0)])->all() : null;

        try {
            $transfer->receive($arrived, $request->boolean('lost'), $request->input('note'));
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        $this->notifyIfShort($transfer->fresh());

        return new StockTransferResource($transfer->fresh());
    }

    /**
     * Resolve a transfer that arrived short: record what happened to the missing units
     * (lost, found later, restored by an adjustment) with a note. The stock itself is
     * moved by its own adjustment or receipt; this closes the question on the transfer.
     *
     * POST stock-transfers/{id}/resolve { resolution, note? }
     */
    public function resolve(Request $request, string $id)
    {
        $transfer   = $this->findTransfer($id);
        $resolution = $request->input('resolution');
        if (!in_array($resolution, ['lost', 'found', 'restored', 'damaged'])) {
            return response()->error('Say what happened to the missing units: lost, found, restored or damaged.', 422);
        }
        $transfer->meta = array_merge((array) $transfer->meta, [
            'resolution'      => $resolution,
            'resolved_at'     => now()->toIso8601String(),
            'resolved_by'     => session('user'),
            'resolution_note' => $request->input('note'),
        ]);
        $transfer->save();

        return new StockTransferResource($transfer->fresh());
    }

    /** Tells whoever requested the transfer that units did not arrive; a failed send never fails the receipt. */
    protected function notifyIfShort(StockTransfer $transfer): void
    {
        if ((int) data_get($transfer->meta, 'missing', 0) <= 0) {
            return;
        }
        $user = \Fleetbase\Models\User::where('uuid', $transfer->requested_by_uuid ?? $transfer->created_by_uuid ?? session('user'))->first();
        if (!$user) {
            return;
        }
        try {
            $user->notify(new \Fleetbase\Pallet\Notifications\TransferReceivedShort($transfer));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function cancel(string $id)
    {
        $transfer = $this->findTransfer($id);

        try {
            $transfer->cancel();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new StockTransferResource($transfer->fresh());
    }

    protected function findTransfer(string $id): StockTransfer
    {
        return StockTransfer::where('company_uuid', session('company'))
            ->where(function ($query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->firstOrFail();
    }

    protected function findWarehouse(?string $id): ?Warehouse
    {
        if (!$id) {
            return null;
        }

        return Warehouse::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->first();
    }
}
