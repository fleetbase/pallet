<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\Shipping;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Http\Request;

/** Shipping packed orders, and what their document shows about it. */
class ShipmentController extends Controller
{
    private const FIELDS = ['method', 'rate', 'carrier', 'service', 'price', 'tracking_number', 'tracking_url', 'insured', 'ship_on', 'expected_at', 'window_start', 'window_end', 'dock', 'post_at', 'pod', 'with', 'packages'];

    /** GET shipments/order/{order}: the Fulfilment tab */
    public function tab(string $order)
    {
        return response()->json(Shipping::tab(Selling::find($order)));
    }

    /** GET shipments/order/{order}/sheet */
    public function sheet(string $order)
    {
        return response()->json(Shipping::sheet(Selling::find($order)));
    }

    /** POST shipments/order/{order} */
    public function ship(Request $request, string $order)
    {
        return StockControl::attempt(fn () => Shipping::show(Shipping::ship(Selling::find($order), $request->only(self::FIELDS))->refresh()));
    }

    public function show(string $id)
    {
        return response()->json(Shipping::show(Shipping::find($id)));
    }

    /** POST shipments/{id}/settle { then: another|anyway|ask|retry|hold, from, note } */
    public function settle(Request $request, string $id)
    {
        return $this->step($id, fn ($shipment) => Shipping::settle($shipment, $request->only(['then', 'from', 'note'])));
    }

    public function collected(string $id)
    {
        return $this->step($id, fn ($shipment) => Shipping::collected($shipment));
    }

    public function delivered(string $id)
    {
        return $this->step($id, fn ($shipment) => Shipping::delivered($shipment));
    }

    public function undo(string $id)
    {
        return $this->step($id, fn ($shipment) => Shipping::undo($shipment));
    }

    public function cancel(string $id)
    {
        return $this->step($id, fn ($shipment) => Shipping::cancel($shipment));
    }

    private function step(string $id, callable $do)
    {
        return StockControl::attempt(function () use ($id, $do) {
            $do(Shipping::find($id));

            return Shipping::show(Shipping::find($id));
        });
    }
}
