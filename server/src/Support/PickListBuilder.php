<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;

/**
 * A pick list for one sales order from what the allocation says can ship now, one line
 * per lot in FEFO order with the lot's location. Used by waves and by one-off pick lists;
 * an order with nothing to ship gets no list, so a list never starts empty.
 */
class PickListBuilder
{
    public static function forOrder(SalesOrder $order, array $attributes = []): ?PickList
    {
        $allocation = OrderAllocation::forOrder($order);
        $lines      = collect($allocation['lines'] ?? [])->filter(fn ($line) => !empty($line['lots']));
        if ($lines->isEmpty()) {
            return null;
        }

        $pickList = PickList::create(array_merge([
            'company_uuid'     => $order->company_uuid,
            'warehouse_uuid'   => $order->warehouse_uuid,
            'sales_order_uuid' => $order->uuid,
            'type'             => 'discrete',
            'priority'         => 5,
            'status'           => 'pending',
        ], array_filter($attributes, fn ($value) => $value !== null)));

        $sequence = 0;
        foreach ($lines as $line) {
            foreach ($line['lots'] as $lot) {
                $row = Inventory::find($lot['inventory_uuid']);
                PickListItem::create([
                    'company_uuid'          => $order->company_uuid,
                    'pick_list_uuid'        => $pickList->uuid,
                    'product_uuid'          => $line['product_uuid'],
                    'variant_uuid'          => $line['variant_uuid'],
                    'inventory_uuid'        => $lot['inventory_uuid'],
                    'bin_location_uuid'     => $row?->bin_location_uuid,
                    'sales_order_item_uuid' => $line['item_uuid'],
                    'quantity_requested'    => $lot['quantity'],
                    'sequence_number'       => ++$sequence,
                    'lot_number'            => $lot['lot'],
                    'status'                => 'pending',
                ]);
            }
        }

        return $pickList;
    }
}
