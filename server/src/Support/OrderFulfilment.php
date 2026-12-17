<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;

/**
 * Takes the stock a sales order line ships.
 *
 * Units come, in this order, from the order's own holds, from units reserved on the
 * line's row before holds were records, and from what is free, earliest expiry first
 * and across rows. Stock another order holds is never taken: shipping used to ignore
 * the hold records, so a shipped order kept its units reserved for good.
 */
class OrderFulfilment
{
    /** @var array<int, array{inventory: Inventory, hold: ?InventoryReservation, quantity: int, reserved: bool}> */
    public array $steps = [];

    public int $covered = 0;

    private function __construct(public SalesOrderItem $item, public int $quantity)
    {
    }

    /**
     * Work out where a line's units come from, locking the rows. Takes nothing yet.
     * Must run inside the transaction that then calls take().
     */
    public static function plan(SalesOrder $order, SalesOrderItem $item, int $quantity, ?string $inventoryId = null): self
    {
        $plan      = new self($item, $quantity);
        $warehouse = $item->warehouse_uuid ?? $order->warehouse_uuid ?? null;
        $left      = $quantity;

        $rows = Inventory::where('company_uuid', $order->company_uuid)
            ->where('product_uuid', $item->product_uuid)
            ->where('variant_uuid', $item->variant_uuid)
            ->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))
            ->when($inventoryId, fn ($query) => $query->where(fn ($where) => $where->where('uuid', $inventoryId)->orWhere('public_id', $inventoryId)))
            ->when(!$inventoryId, fn ($query) => $query->whereIn('status', ['active', 'available']))
            ->tap(fn ($query) => $inventoryId ? $query : Lots::order($query, $item->product_uuid, $warehouse))
            ->lockForUpdate()
            ->get()
            ->keyBy('uuid');

        if ($rows->isEmpty()) {
            return $plan;
        }

        $holds = InventoryReservation::whereIn('inventory_uuid', $rows->keys())
            ->where('status', 'active')
            ->orderBy('reserved_at')
            ->lockForUpdate()
            ->get();

        foreach ($holds->where('sales_order_uuid', $order->uuid) as $hold) {
            $row  = $rows->get($hold->inventory_uuid);
            $take = min($left, (int) $hold->quantity, (int) $row->reserved_quantity);
            if ($take > 0) {
                $plan->steps[] = ['inventory' => $row, 'hold' => $hold, 'quantity' => $take, 'reserved' => true];
                $left -= $take;
            }
        }

        $own = $item->inventory_uuid ? $rows->get($item->inventory_uuid) : null;
        if ($own && $left > 0) {
            $loose = (int) $own->reserved_quantity - (int) $holds->where('inventory_uuid', $own->uuid)->sum('quantity');
            $take  = min($left, max(0, $loose));
            if ($take > 0) {
                $plan->steps[] = ['inventory' => $own, 'hold' => null, 'quantity' => $take, 'reserved' => true];
                $left -= $take;
            }
        }

        // units nobody holds are not taken from a location where picking has stopped
        $closed = $inventoryId ? collect() : Locations::closed('picking')->whereIn('closed.uuid', $rows->pluck('bin_location_uuid')->filter())->pluck('closed.uuid');
        foreach ($rows as $row) {
            $take = $closed->contains($row->bin_location_uuid) ? 0 : min($left, (int) $row->available_quantity);
            if ($take > 0) {
                $plan->steps[] = ['inventory' => $row, 'hold' => null, 'quantity' => $take, 'reserved' => false];
                $left -= $take;
            }
        }

        $plan->covered = $quantity - $left;

        return $plan;
    }

    public function isCovered(): bool
    {
        return $this->covered >= $this->quantity;
    }

    /**
     * Take the planned units out of stock and use up the holds they came from.
     *
     * @return array<int, array{inventory_uuid: string, quantity: int}> where the units came from
     */
    public function take(array $reference = []): array
    {
        $taken = [];
        foreach ($this->steps as $step) {
            $row = $step['inventory'];
            $ok  = $step['reserved'] ? $row->commitReserved($step['quantity'], $reference) : $row->deduct($step['quantity'], 'fulfilled', $reference);
            if (!$ok) {
                throw new \RuntimeException('Insufficient stock while fulfilling sales order item.');
            }
            if ($step['hold']) {
                $step['hold']->consume($step['quantity']);
            }
            $taken[$row->uuid] = ($taken[$row->uuid] ?? 0) + $step['quantity'];
        }

        return collect($taken)->map(fn ($quantity, $uuid) => ['inventory_uuid' => $uuid, 'quantity' => $quantity])->values()->all();
    }
}
