<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\CycleCount as CycleCountResource;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\Counts;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;

class CycleCountController extends PalletResourceController
{
    public $resource = 'cycle-count';

    public function createRecord(Request $request)
    {
        $this->validateRequest($request);

        $data      = $request->input('cycle_count');
        $warehouse = $this->findWarehouse(data_get($data, 'warehouse_uuid'));

        if (!$warehouse) {
            return response()->error('Select a warehouse for this cycle count.', 422);
        }

        $zoneId = data_get($data, 'zone_uuid');
        $zone   = $zoneId ? $this->findZone($zoneId, $warehouse->uuid) : null;

        if ($zoneId && !$zone) {
            return response()->error('Selected zone does not belong to this warehouse.', 422);
        }

        $cycleCount = new CycleCount([
            'company_uuid'      => session('company'),
            'warehouse_uuid'    => $warehouse->uuid,
            'zone_uuid'         => $zone?->uuid,
            'assigned_to_uuid'  => data_get($data, 'assigned_to_uuid'),
            'type'              => data_get($data, 'type', 'standard'),
            'status'            => data_get($data, 'status', 'pending'),
            'scheduled_at'      => data_get($data, 'scheduled_at'),
            'notes'             => data_get($data, 'notes'),
            'meta'              => data_get($data, 'meta', []),
        ]);

        $cycleCount->save();

        if (Http::isInternalRequest($request)) {
            CycleCountResource::wrap($this->resourceSingularlName);
        }

        return new CycleCountResource($cycleCount);
    }

    /**
     * Count from the stock list: the chosen stock rows become one count per warehouse,
     * each seeded with exactly those rows, and optionally the empty locations beside
     * them so the walk confirms they are empty. Blind by default; freeze and tolerance
     * are kept on the count for the count sheet and approval.
     *
     * POST cycle-counts/from-inventory { inventories: [], assignee, due, blind, freeze, tolerance, include_empty }
     */
    public function fromInventory(Request $request)
    {
        $ids  = (array) $request->input('inventories', []);
        $rows = \Fleetbase\Pallet\Models\Inventory::where('company_uuid', session('company'))
            ->where(fn ($where) => $where->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))->get();
        if ($rows->isEmpty()) {
            return response()->error('Choose the stock rows to count.', 422);
        }

        $counts = \Illuminate\Support\Facades\DB::transaction(function () use ($rows, $request) {
            $created = [];
            foreach ($rows->groupBy('warehouse_uuid') as $warehouseUuid => $group) {
                $count = CycleCount::create([
                    'company_uuid'     => session('company'),
                    'warehouse_uuid'   => $warehouseUuid,
                    'assigned_to_uuid' => $request->input('assignee'),
                    'type'             => 'spot',
                    'status'           => 'pending',
                    'scheduled_at'     => $request->input('due'),
                    'notes'            => 'Counted from the stock list',
                    'meta'             => [
                        'blind'     => $request->boolean('blind', true),
                        'freeze'    => $request->boolean('freeze'),
                        'tolerance' => $request->input('tolerance') ?? data_get(Warehouse::where('uuid', $warehouseUuid)->first()?->meta, 'rules.picking.recount_over'),
                        'source'    => 'stock_list',
                    ],
                ]);
                foreach ($group as $row) {
                    \Fleetbase\Pallet\Models\CycleCountItem::create([
                        'company_uuid'      => session('company'),
                        'cycle_count_uuid'  => $count->uuid,
                        'product_uuid'      => $row->product_uuid,
                        'variant_uuid'      => $row->variant_uuid,
                        'inventory_uuid'    => $row->uuid,
                        'bin_location_uuid' => $row->bin_location_uuid,
                        'expected_quantity' => (int) $row->quantity,
                        'counted_quantity'  => 0,
                        'variance'          => 0 - (int) $row->quantity,
                        'status'            => 'pending',
                        'lot_number'        => $row->lot_number,
                    ]);
                }
                if ($request->boolean('include_empty')) {
                    $used  = \Fleetbase\Pallet\Models\Inventory::where('warehouse_uuid', $warehouseUuid)->where('quantity', '>', 0)->whereNotNull('bin_location_uuid')->pluck('bin_location_uuid');
                    $empty = \Fleetbase\Pallet\Models\BinLocation::where('warehouse_uuid', $warehouseUuid)->where('status', '!=', 'inactive')->whereNotIn('uuid', $used)->get();
                    foreach ($empty as $location) {
                        \Fleetbase\Pallet\Models\CycleCountItem::create([
                            'company_uuid'      => session('company'),
                            'cycle_count_uuid'  => $count->uuid,
                            'bin_location_uuid' => $location->uuid,
                            'expected_quantity' => 0,
                            'counted_quantity'  => 0,
                            'variance'          => 0,
                            'status'            => 'pending',
                            'notes'             => 'Empty location; confirm it is empty',
                        ]);
                    }
                }
                $created[] = $count->fresh();
            }

            return $created;
        });

        return response()->json(['cycle_counts' => collect($counts)->map(fn ($count) => [
            'id'             => $count->public_id,
            'count_number'   => $count->count_number,
            'warehouse_uuid' => $count->warehouse_uuid,
            'items'          => $count->items()->count(),
        ])]);
    }

    public function start(string $id)
    {
        $cycleCount = $this->findCycleCount($id);

        try {
            $cycleCount->start();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new CycleCountResource($cycleCount->fresh(['warehouse', 'zone', 'assignedTo', 'items']));
    }

    public function complete(string $id)
    {
        $cycleCount = $this->findCycleCount($id);

        try {
            $cycleCount->complete();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new CycleCountResource($cycleCount->fresh(['warehouse', 'zone', 'assignedTo', 'items']));
    }

    public function approve(string $id)
    {
        $cycleCount = $this->findCycleCount($id);

        try {
            $cycleCount->approve();
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return new CycleCountResource($cycleCount->fresh(['warehouse', 'zone', 'assignedTo', 'items']));
    }

    /**
     * Reveal the expected quantities on an open count, and record that it happened.
     *
     * Counting is blind: `CycleCountItem`'s resource withholds expected quantity and
     * variance while the count is in progress, so the figures are not merely hidden in
     * the interface but absent from the payload.
     *
     * A supervisor can still need them — a line that will not reconcile, a suspected
     * mis-scan. The accepted design decision allows that on one condition: the reveal
     * is written to the audit trail, which is what keeps the count defensible
     * afterwards. Anyone reviewing the count can see that the numbers were shown, to
     * whom and when, and weigh the result accordingly.
     *
     * Revealing on a count that is already closed is not an error and is not recorded —
     * the figures are public by then, and logging it would fill the trail with events
     * that carry no meaning.
     */
    /**
     * Reject a completed count: nothing is adjusted; the count closes as rejected so it
     * can be recounted.
     *
     * POST cycle-counts/{id}/reject { reason? }
     */
    public function reject(Request $request, string $id)
    {
        $count = CycleCount::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
        if ($count->status !== 'completed') {
            return response()->error('Only a completed count can be rejected.', 422);
        }
        if ($count->rules) {
            Counts::thaw($count);
        }
        $count->status = 'rejected';
        $count->meta   = array_merge((array) $count->meta, ['rejected_reason' => $request->input('reason'), 'rejected_at' => now()->toIso8601String()]);
        $count->save();

        return response()->json(['status' => 'rejected', 'count_number' => $count->count_number]);
    }

    public function revealExpected(Request $request, string $id)
    {
        $cycleCount = $this->findCycleCount($id);

        if ($cycleCount->status === 'in_progress') {
            $cycleCount->logAuditEvent(
                AuditEventType::CYCLE_COUNT,
                'Expected Quantities Revealed',
                'expected_revealed',
                $request->input('reason'),
                [
                    'count_number'   => $cycleCount->count_number,
                    'warehouse_uuid' => $cycleCount->warehouse_uuid,
                    'counted_items'  => $cycleCount->counted_items,
                    'total_items'    => $cycleCount->total_items,
                ]
            );
        }

        // Tells the item resource to include the figures it would otherwise withhold.
        $request->attributes->set('pallet.expected_visible', true);

        return new CycleCountResource($cycleCount->fresh(['warehouse', 'zone', 'assignedTo', 'items.product', 'items.binLocation']));
    }

    protected function findCycleCount(string $id): CycleCount
    {
        return CycleCount::where('company_uuid', session('company'))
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

    protected function findZone(string $id, string $warehouseUuid): ?WarehouseZone
    {
        return WarehouseZone::where('company_uuid', session('company'))
            ->where('warehouse_uuid', $warehouseUuid)
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->first();
    }
}
