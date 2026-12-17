<?php

namespace Fleetbase\Pallet\Http\Controllers;

/**
 * StockTransactionController — read-only access to the stock movement ledger.
 *
 * Ledger rows are written by the models themselves whenever stock moves
 * (receive, deduct, reserve, commit, transfer, adjust). They are an immutable
 * record, so this controller exposes querying and reading only — creating or
 * editing a movement by hand would let the ledger disagree with the stock it
 * is supposed to explain.
 */
class StockTransactionController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'stock-transaction';

    /**
     * The ledger names where each movement happened. Embedding the whole stock row for
     * that (with=inventory) pulls its warehouse graph in for every movement and, with
     * the other relations, did not return; the location's name is all the list needs.
     */
    public function onQueryRecord($query)
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('pallet_stock_transactions.*');
        }
        $query->selectRaw('(select b.bin_number from pallet_inventories i join pallet_bin_locations b on b.uuid = i.bin_location_uuid where i.uuid = pallet_stock_transactions.inventory_uuid) as location_name');
    }
}
