<?php

namespace Fleetbase\Pallet\Http\Filter;

class StockTransactionFilter extends PalletFilter
{
    public function query(?string $query)
    {
        $this->builder->search($query);
    }

    public function transactionType(?string $transactionType)
    {
        $this->builder->searchWhere('transaction_type', $transactionType);
    }

    public function inventory(?string $inventoryUuid)
    {
        $this->builder->where('inventory_uuid', $inventoryUuid);
    }

    public function product(?string $productUuid)
    {
        $this->builder->where('product_uuid', $productUuid);
    }

    public function batch(?string $batchUuid)
    {
        $this->builder->where('batch_uuid', $batchUuid);
    }

    public function warehouse(?string $warehouseUuid)
    {
        $this->builder->where('destination_uuid', $warehouseUuid);
    }

    /**
     * Movements a purchase order's receipts wrote. Receipts name their order in meta
     * (purchase_order_uuid) since the receive rework; older receipts did not.
     */
    public function purchaseOrder(?string $purchaseOrderUuid)
    {
        $this->builder->where('meta->purchase_order_uuid', $purchaseOrderUuid);
    }

    /**
     * The movements ledger's views. Reservations and releases change availability, not
     * on hand, so the ledger leaves them out; each kind is one family of movements.
     */
    public function ledger(?string $kind)
    {
        $this->builder->whereNotIn('transaction_type', ['reserved', 'released']);

        match ($kind) {
            'receipts'    => $this->builder->where('transaction_type', 'received'),
            'fulfilments' => $this->builder->whereIn('transaction_type', ['fulfilled', 'fulfilled_reserved']),
            'transfers'   => $this->builder->where('transaction_type', 'transferred'),
            'adjustments' => $this->builder->where('transaction_type', 'adjusted'),
            'moves'       => $this->builder->whereIn('transaction_type', ['put_away', 'moved']),
            default       => null,
        };
    }

    /** Movements on or after a date (the ledger's From). */
    public function from(?string $date)
    {
        $this->builder->where('created_at', '>=', $date);
    }

    /** Movements on or before a date (the ledger's To), inclusive of that day. */
    public function to(?string $date)
    {
        $this->builder->where('created_at', '<', \Illuminate\Support\Carbon::parse($date)->addDay()->startOfDay());
    }

    /** Movements a sales order's fulfilments wrote (they name the order since references were added). */
    public function salesOrder(?string $salesOrderUuid)
    {
        $this->builder->where('meta->sales_order_uuid', $salesOrderUuid);
    }
}
