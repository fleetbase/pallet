<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Taking units off an order: all of it, some lines or some units.
 *
 * Units nobody held go first, then what was picked, then the holds (other warehouses first).
 * Picked units go back to where they were picked from: they stay held, for nobody, until
 * somebody says they are back on the shelf. What shipped is returned, never cancelled.
 */
class SalesCancelling
{
    public const REASONS = ['Customer reduced the order', 'Customer cancelled', 'Short of stock', 'Ordered by mistake', 'Duplicate order', 'Payment not received', 'Other'];

    /** Why this order cannot be cancelled any more, or null. */
    public static function refusal(SalesOrder $order): ?string
    {
        return match (true) {
            $order->status === 'cancelled'                          => "{$order->order_number} is already cancelled.",
            in_array($order->status, ['fulfilled', 'closed'], true) => 'Everything on it has shipped. Units that shipped come back as a return.',
            default                                                 => null,
        };
    }

    /** Each line with what can still come off it. */
    public static function lines(SalesOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $picked = Selling::picked($order);
        $share  = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order));

        return $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(function ($item) use ($order, $picked, $share) {
            $lists = (int) $picked[$item->uuid] > 0 ? self::picks($order, $item)->map(fn ($pick) => ['units' => (int) $pick->quantity_picked, 'list' => $pick->pickList?->pick_list_number, 'to' => $pick->binLocation?->bin_number])->values()->all() : [];

            return Selling::line($item) + ['ordered' => (int) $item->quantity - OrderAllocation::closed($item), 'cancelled' => OrderAllocation::closed($item), 'shipped' => (int) $item->quantity_fulfilled, 'picked' => (int) $picked[$item->uuid], 'held' => $share[$item->uuid]['held'], 'can' => OrderAllocation::outstanding($item), 'picks' => $lists];
        })->values()->all();
    }

    /** Where a line's units were picked, newest first. */
    private static function picks(SalesOrder $order, SalesOrderItem $item)
    {
        return Selling::stops($order)->with(['pickList', 'binLocation', 'inventory.batch'])->where('quantity_picked', '>', 0)->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)
            ->where(fn ($where) => $where->whereNull('sales_order_item_uuid')->orWhere('sales_order_item_uuid', $item->uuid))->orderByDesc('id')->get();
    }

    /**
     * Take units off.
     *
     * @param array{units?: ?array<string, int>, reason?: ?string, note?: ?string, picked?: 'return'|'keep', tell?: bool, preview?: bool, by_rule?: bool} $data
     *                                                                                                                                                          `units` per line; without it the whole order
     *
     * @return array{units: int, lines: int, released: array, put_backs: array, changes: array, before: int, after: int, status: string, told: ?string}
     */
    public static function cancel(SalesOrder $order, array $data): array
    {
        $done = DB::transaction(function () use ($order, $data) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order)) {
                throw new \RuntimeException($why);
            }
            // the rule for short stock was set by somebody who may; everybody else needs the permission
            if (empty($data['by_rule']) && ($why = Access::refusal('cancel sales-order'))) {
                throw new \RuntimeException($why);
            }
            $isWhole  = !isset($data['units']);
            $picked   = Selling::picked($order);
            $reason   = trim((string) ($data['reason'] ?? '')) ?: null;
            $before   = Selling::totalsOf($order)['total'];
            $released = $backs = $changes = [];
            $units    = 0;
            foreach ($order->items as $item) {
                $can  = OrderAllocation::outstanding($item);
                $take = $isWhole ? $can : max(0, (int) ($data['units'][$item->uuid] ?? 0));
                if ($take < 1) {
                    continue;
                }
                $line = Selling::line($item);
                if ($take > $can) {
                    throw new \RuntimeException("{$line['name']}: only {$can} can still be cancelled.");
                }
                $held = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order))[$item->uuid]['held'];
                $left = $take - min($take, max(0, $can - max($held, (int) $picked[$item->uuid])));
                $off  = min($left, (int) $picked[$item->uuid]);
                foreach (self::unpick($order, $item, $off, ($data['picked'] ?? 'return') === 'keep') as $back) {
                    $backs[] = $back + ['product' => $line['name'], 'sku' => $line['sku'], 'product_uuid' => $line['product_uuid']];
                }
                foreach (Selling::letGo($order, $item, $left - $off, $reason ?: 'Units cancelled') as $gone) {
                    $hold       = $gone['hold'];
                    $released[] = ['number' => $hold->number, 'id' => $hold->public_id, 'product' => $line['name'], 'sku' => $line['sku'], 'lot' => StockControl::lot($hold->inventory), 'warehouse' => $hold->warehouse?->name, 'location' => $hold->inventory?->binLocation?->bin_number, 'units' => $gone['units']];
                }
                $item->meta                                                                     = array_merge((array) $item->meta, ['closed_short' => OrderAllocation::closed($item) + $take, 'closed_reason' => $reason]);
                $item->status                                                                   = OrderAllocation::outstanding($item) > 0 ? $item->status : ($item->quantity_fulfilled > 0 ? 'fulfilled' : 'cancelled');
                OrderAllocation::outstanding($item) === 0 && $item->decision && $item->decision = array_intersect_key((array) $item->decision, ['kind' => 1, 'substitute' => 1]);
                $item->total_price                                                              = Selling::net(Selling::line($item));
                $item->save();
                $changes[] = ['line' => $line['name'], 'sku' => $line['sku'], 'from' => $line['quantity'], 'to' => $line['quantity'] - $take];
                $units += $take;
            }
            if ($units < 1 && !$isWhole) {
                throw new \RuntimeException('Say how many units to cancel.');
            }
            $order->unsetRelations();
            $backs && $order->put_backs = array_merge((array) $order->put_backs, array_map(fn ($back) => $back + ['at' => now()->toIso8601String(), 'by' => session('user')], $backs));
            if ($order->items->every(fn ($item) => OrderAllocation::outstanding($item) === 0)) {
                $order->status = $order->items->sum('quantity_fulfilled') > 0 ? 'closed' : 'cancelled';
                $order->meta   = array_merge((array) $order->meta, ['closed_reason' => $reason, 'closed_at' => now()->toIso8601String()]);
            }
            $order->save();
            Selling::retotal($order);
            $after = (int) $order->total;
            Selling::log($order, 'Cancelled', 'status', ['units' => $units, 'lines' => count($changes), 'changes' => $changes, 'released' => $released, 'put_backs' => array_column($backs, 'number'), 'note' => trim((string) ($data['note'] ?? '')) ?: null, 'total' => [$before, $after], 'is_whole' => in_array($order->status, ['cancelled', 'closed'], true)], $reason);

            return ['units' => $units, 'lines' => count($changes), 'released' => $released, 'put_backs' => $backs, 'changes' => $changes, 'before' => $before, 'after' => $after, 'status' => $order->status, 'told' => null];
        });
        if (!empty($data['tell']) && empty($data['preview'])) {
            $done['told'] = SalesMail::confirm($order->fresh(), true);
        }

        return $done;
    }

    /** What cancelling would do, without doing it. */
    public static function preview(SalesOrder $order, array $data): array
    {
        DB::beginTransaction();
        try {
            return self::cancel($order, ['preview' => true] + $data);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Takes picked units off their pick lists. Sent back, they stay held until they are on the
     * shelf again; kept where they are, they are free for the next order at once.
     */
    private static function unpick(SalesOrder $order, SalesOrderItem $item, int $units, bool $isKept): array
    {
        $backs = [];
        foreach ($units > 0 ? self::picks($order, $item) : [] as $pick) {
            $take = min($units, (int) $pick->quantity_picked);
            if ($take < 1) {
                break;
            }
            $holds = OrderAllocation::holdsOf($order)->where('inventory_uuid', $pick->inventory_uuid)->sortByDesc(fn ($hold) => $hold->pick_list_uuid === $pick->pick_list_uuid ? 1 : 0);
            $kept  = [];
            $left  = $take;
            foreach ($holds as $hold) {
                $part = min($left, (int) $hold->quantity);
                if ($part < 1) {
                    break;
                }
                $isKept ? Holds::release($hold, $part, 'Units cancelled, kept where they are') : $kept[] = self::split($hold, $part, $order)->uuid;
                $left -= $part;
            }
            $pick->quantity_picked -= $take;
            $pick->quantity_requested = max(0, (int) $pick->quantity_requested - $take);
            (int) $pick->quantity_requested > 0 ? $pick->save() : $pick->delete();
            $backs[] = ['id' => (string) Str::uuid(), 'number' => 'PA-' . strtoupper(Str::random(6)), 'units' => $take, 'list' => $pick->pickList?->pick_list_number, 'to' => $pick->binLocation?->bin_number, 'to_uuid' => $pick->bin_location_uuid, 'lot' => $pick->lot_number ?: StockControl::lot($pick->inventory), 'inventory_uuid' => $pick->inventory_uuid, 'holds' => $kept, 'status' => $isKept ? 'kept' : 'open'];
            $units -= $take;
        }

        return $backs;
    }

    /** Part of an order's hold becomes one for nobody: the units are taken, but not free to pick yet. */
    private static function split(InventoryReservation $hold, int $units, SalesOrder $order): InventoryReservation
    {
        $mine = $units === (int) $hold->quantity ? $hold : $hold->replicate(['uuid', 'public_id', 'number', 'id']);
        if ($mine !== $hold) {
            $hold->update(['quantity' => (int) $hold->quantity - $units]);
        }
        $mine->fill(['quantity' => $units, 'sales_order_uuid' => null, 'sales_order_item_uuid' => null, 'pick_list_uuid' => null, 'allocated_at' => null, 'held_for' => 'put_back', 'note' => "Cancelled on {$order->order_number}, to go back on the shelf"])->save();

        return $mine;
    }

    /** The units are back where they came from, so anyone can have them. */
    public static function putBack(SalesOrder $order, string $id): SalesOrder
    {
        return DB::transaction(function () use ($order, $id) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $backs = collect((array) $order->put_backs);
            $one   = $backs->first(fn ($back) => data_get($back, 'id') === $id || data_get($back, 'number') === $id);
            if (!$one || data_get($one, 'status') !== 'open') {
                throw new \RuntimeException('Those units were already put back.');
            }
            foreach (InventoryReservation::whereIn('uuid', (array) $one['holds'])->where('status', 'active')->get() as $hold) {
                Holds::release($hold, null, 'Back on the shelf');
            }
            $order->put_backs = $backs->map(fn ($back) => $back['id'] === $one['id'] ? array_merge($back, ['status' => 'done', 'done_at' => now()->toIso8601String(), 'done_by' => session('user')]) : $back)->values()->all();
            $order->save();
            Selling::log($order, 'Put back', 'stock', ['units' => $one['units'], 'product' => $one['product'], 'to' => $one['to'], 'number' => $one['number']]);

            return $order;
        });
    }
}
