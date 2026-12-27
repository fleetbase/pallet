<?php

/**
 * A model event listener that returns false makes Laravel skip every listener registered after it,
 * other packages' observers included. Pallet listens to Fleet-Ops orders and to its own models; none
 * of those listeners may stop the others, whether or not they act on the event.
 */

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\StockTransfer;

dataset('listened models', [
    'Fleet-Ops order updated'      => [Order::class, 'updated'],
    'receipt saved'                => [Receipt::class, 'saved'],
    'stock transfer saved'         => [StockTransfer::class, 'saved'],
    'cycle count saved'            => [CycleCount::class, 'saved'],
    'purchase order item saved'    => [PurchaseOrderItem::class, 'saved'],
]);

it('lets the listeners after Pallet\'s run', function (string $model, string $event) {
    $reached = false;
    $name    = "eloquent.{$event}: {$model}";
    app('events')->listen($name, function () use (&$reached) {
        $reached = true;
    });

    // an unsaved model: nothing changed, so Pallet's listener has nothing to do
    app('events')->dispatch($name, [new $model()]);

    expect($reached)->toBeTrue();
})->with('listened models');
