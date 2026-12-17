<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\Wave as WaveResource;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\Wave;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;

class WaveController extends PalletResourceController
{
    public $resource = 'wave';

    public function createRecord(Request $request)
    {
        $this->validateRequest($request);

        $data      = $request->input('wave');
        $warehouse = $this->findWarehouse(data_get($data, 'warehouse_uuid'));

        if (!$warehouse) {
            return response()->error('Select a warehouse for this wave.', 422);
        }

        $wave = new Wave([
            'company_uuid'   => session('company'),
            'warehouse_uuid' => $warehouse->uuid,
            'type'           => data_get($data, 'type', 'standard'),
            'status'         => data_get($data, 'status', 'pending'),
            'priority'       => data_get($data, 'priority', 5),
            'scheduled_at'   => data_get($data, 'scheduled_at'),
            'notes'          => data_get($data, 'notes'),
            'meta'           => data_get($data, 'meta', []),
        ]);

        $wave->save();

        if (Http::isInternalRequest($request)) {
            WaveResource::wrap($this->resourceSingularlName);
        }

        return new WaveResource($wave);
    }

    /**
     * Add sales orders to a wave: each order becomes a pick list at the wave's
     * warehouse, its lines the FEFO lots and locations the allocation gives it (oldest
     * order first). An order with nothing free to ship is skipped and named.
     *
     * POST waves/{id}/orders { sales_orders: [id], assigned_to_uuid?, group?: 'order'|'batch' }
     */
    public function addOrders(Request $request, string $id)
    {
        $wave    = Wave::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        $created = [];
        $skipped = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $wave, &$created, &$skipped) {
            foreach ((array) $request->input('sales_orders', []) as $orderId) {
                $order = \Fleetbase\Pallet\Models\SalesOrder::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $orderId)->orWhere('public_id', $orderId))->first();
                if (!$order) {
                    continue;
                }
                $pickList = \Fleetbase\Pallet\Support\PickListBuilder::forOrder($order, [
                    'warehouse_uuid'   => $wave->warehouse_uuid ?? $order->warehouse_uuid,
                    'wave_uuid'        => $wave->uuid,
                    'assigned_to_uuid' => $request->input('assigned_to_uuid'),
                    'priority'         => $wave->priority ?? 5,
                ]);
                if (!$pickList) {
                    $skipped[] = $order->order_number;
                    continue;
                }
                $created[] = $pickList->pick_list_number;
            }
        });

        return response()->json(['pick_lists' => $created, 'skipped' => $skipped]);
    }

    /**
     * Cancel a wave and its pick lists that have nothing picked.
     *
     * POST waves/{id}/cancel
     */
    public function cancel(string $id)
    {
        $wave   = Wave::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        $picked = \Fleetbase\Pallet\Models\PickListItem::whereIn('pick_list_uuid', $wave->pickLists()->select('uuid'))->where('quantity_picked', '>', 0)->exists();
        if ($picked) {
            return response()->error("Units on {$wave->wave_number} have been picked; finish or cancel its pick lists one by one.", 422);
        }
        $wave->pickLists()->update(['status' => 'cancelled']);
        $wave->status = 'cancelled';
        $wave->save();

        return response()->json(['status' => 'cancelled', 'wave_number' => $wave->wave_number]);
    }

    public function start(string $id)
    {
        $wave = $this->findWave($id);

        try {
            $wave->start();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new WaveResource($wave->fresh(['warehouse', 'pickLists']));
    }

    public function release(string $id)
    {
        $wave = $this->findWave($id);

        try {
            $wave->release();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new WaveResource($wave->fresh(['warehouse', 'pickLists']));
    }

    public function complete(string $id)
    {
        $wave = $this->findWave($id);

        try {
            $wave->complete();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new WaveResource($wave->fresh(['warehouse', 'pickLists']));
    }

    protected function findWave(string $id): Wave
    {
        return Wave::where('company_uuid', session('company'))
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
