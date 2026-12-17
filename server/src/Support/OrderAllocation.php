<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Illuminate\Support\Collection;

/**
 * Who gets the free stock. Open sales orders are served oldest first: each line's
 * outstanding quantity takes first what its own order already holds (active
 * reservations), then what is free at the order's warehouse after every earlier order
 * has taken its share. What is left uncovered is short; open purchase orders for the
 * product cover the shortfall by expected date.
 *
 * One computation shared by the sales order list (Covered / Short), the document and
 * fulfil panel (what can ship now, with FEFO lots), and the backorders view.
 */
class OrderAllocation
{
    public const OPEN = ['pending', 'confirmed', 'allocated', 'processing', 'partial', 'partially_fulfilled'];

    /**
     * @return Collection<int, array> one entry per open order, oldest first
     */
    public static function forCompany(string $companyUuid): Collection
    {
        $orders = SalesOrder::with(['items' => fn ($query) => $query->whereNull('deleted_at')])
            ->where('company_uuid', $companyUuid)
            ->whereIn('status', self::OPEN)
            ->orderBy('created_at')
            ->get();

        // Free stock per product and warehouse: available already excludes holds.
        $free = Inventory::where('company_uuid', $companyUuid)->whereIn('status', ['active', 'available'])
            ->tap(fn ($query) => Locations::allowing($query, 'picking'))
            ->selectRaw('product_uuid, variant_uuid, warehouse_uuid, sum(available_quantity) as free')
            ->groupBy('product_uuid', 'variant_uuid', 'warehouse_uuid')->get()
            ->mapWithKeys(fn ($row) => [self::key($row->product_uuid, $row->variant_uuid, $row->warehouse_uuid) => (int) $row->free])
            ->all();

        $held = InventoryReservation::where('company_uuid', $companyUuid)->where('status', 'active')->whereNotNull('sales_order_uuid')
            ->get(['sales_order_uuid', 'product_uuid', 'variant_uuid', 'quantity'])
            ->groupBy('sales_order_uuid');

        $incoming = self::incoming($companyUuid);

        return $orders->map(function ($order) use (&$free, $held, &$incoming) {
            $orderHolds = ($held[$order->uuid] ?? collect())->groupBy(fn ($hold) => $hold->product_uuid . '|' . $hold->variant_uuid)->map->sum('quantity');
            $lines      = $order->items->map(function ($item) use ($order, &$free, $orderHolds, &$incoming) {
                $outstanding = max(0, (int) $item->quantity - (int) $item->quantity_fulfilled - (int) data_get($item->meta, 'closed_short', 0));
                $warehouse   = $item->warehouse_uuid ?? $order->warehouse_uuid;
                $holdKey     = $item->product_uuid . '|' . $item->variant_uuid;
                $fromHold    = min($outstanding, (int) ($orderHolds[$holdKey] ?? 0));
                $key         = self::key($item->product_uuid, $item->variant_uuid, $warehouse);
                $fromFree    = min($outstanding - $fromHold, max(0, $free[$key] ?? 0));
                $free[$key]  = ($free[$key] ?? 0) - $fromFree;
                $short       = $outstanding - $fromHold - $fromFree;

                $cover = [];
                if ($short > 0) {
                    $productKey = $item->product_uuid . '|' . $item->variant_uuid;
                    foreach ($incoming[$productKey] ?? [] as $i => $po) {
                        if ($short - array_sum(array_column($cover, 'quantity')) <= 0) {
                            break;
                        }
                        $take = min($po['quantity'], $short - array_sum(array_column($cover, 'quantity')));
                        if ($take > 0) {
                            $cover[]                              = ['order' => $po['order'], 'id' => $po['id'], 'quantity' => $take, 'expected' => $po['expected']];
                            $incoming[$productKey][$i]['quantity'] -= $take;
                        }
                    }
                }

                return [
                    'item_uuid'      => $item->uuid,
                    'product_uuid'   => $item->product_uuid,
                    'variant_uuid'   => $item->variant_uuid,
                    'warehouse_uuid' => $warehouse,
                    'ordered'        => (int) $item->quantity,
                    'fulfilled'      => (int) $item->quantity_fulfilled,
                    'closed'         => (int) data_get($item->meta, 'closed_short', 0),
                    'outstanding'    => $outstanding,
                    'held'           => $fromHold,
                    'can_ship'       => $fromHold + $fromFree,
                    'short'          => $short,
                    'cover'          => $cover,
                    'uncovered'      => $short - array_sum(array_column($cover, 'quantity')),
                ];
            })->values();

            return [
                'uuid'         => $order->uuid,
                'id'           => $order->public_id,
                'order_number' => $order->order_number,
                'status'       => $order->status,
                'created_at'   => $order->created_at,
                'outstanding'  => $lines->sum('outstanding'),
                'can_ship'     => $lines->sum('can_ship'),
                'short'        => $lines->sum('short'),
                'lines'        => $lines,
            ];
        });
    }

    /** One order's allocation, with the lots and locations its free stock comes from, FEFO. */
    public static function forOrder(SalesOrder $order): ?array
    {
        $entry = self::forCompany($order->company_uuid)->firstWhere('uuid', $order->uuid);
        if (!$entry) {
            return null;
        }

        $entry['lines'] = collect($entry['lines'])->map(function ($line) {
            $need = $line['can_ship'];
            $lots = [];
            if ($need > 0) {
                $rows = Inventory::with(['batch:uuid,batch_number', 'binLocation:uuid,bin_number'])
                    ->where('product_uuid', $line['product_uuid'])
                    ->when($line['variant_uuid'], fn ($query, $variant) => $query->where('variant_uuid', $variant), fn ($query) => $query->whereNull('variant_uuid'))
                    ->when($line['warehouse_uuid'], fn ($query, $warehouse) => $query->where('warehouse_uuid', $warehouse))
                    ->whereIn('status', ['active', 'available'])->where('quantity', '>', 0)
                    ->tap(fn ($query) => Locations::allowing($query, 'picking'))
                    ->tap(fn ($query) => Lots::order($query, $line['product_uuid'], $line['warehouse_uuid']))->get();
                foreach ($rows as $row) {
                    if ($need <= 0) {
                        break;
                    }
                    $take   = min($need, (int) $row->quantity);
                    $lots[] = ['inventory_uuid' => $row->uuid, 'lot' => $row->batch?->batch_number ?? $row->lot_number, 'location' => $row->binLocation?->bin_number, 'expiry' => $row->expiry_date_at, 'quantity' => $take];
                    $need -= $take;
                }
            }
            $line['lots'] = $lots;

            return $line;
        })->values();

        return $entry;
    }

    /** Open purchase-order quantities per product, by expected date. */
    private static function incoming(string $companyUuid): array
    {
        $orders = PurchaseOrder::where('company_uuid', $companyUuid)->whereIn('status', Warehouses::INCOMING_PURCHASE)->where('is_incoming', true)
            ->orderByRaw('expected_delivery_at is null, expected_delivery_at asc')->get(['uuid', 'public_id', 'order_number', 'expected_delivery_at']);
        $result = [];
        foreach ($orders as $po) {
            $items = PurchaseOrderItem::where('purchase_order_uuid', $po->uuid)->whereNull('deleted_at')->get(['product_uuid', 'variant_uuid', 'quantity', 'quantity_received']);
            foreach ($items as $item) {
                $left = max(0, (int) $item->quantity - (int) $item->quantity_received);
                if ($left > 0) {
                    $result[$item->product_uuid . '|' . $item->variant_uuid][] = ['order' => $po->order_number, 'id' => $po->public_id, 'quantity' => $left, 'expected' => $po->expected_delivery_at];
                }
            }
        }

        return $result;
    }

    private static function key(?string $product, ?string $variant, ?string $warehouse): string
    {
        return "{$product}|{$variant}|{$warehouse}";
    }
}
