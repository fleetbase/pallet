<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Support\Fulfilment;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Http\Request;

/** The pack station. `{id}` is a sales order: one order is packed at a time. */
class PackingController extends Controller
{
    /** GET packing?warehouse: orders that wait to be packed. */
    public function index(Request $request)
    {
        return response()->json(['data' => Packing::waiting($request->input('warehouse')), 'stations' => array_values((array) PalletSettings::get('fulfilment.stations')), 'refusal' => Fulfilment::refusal('pack sales-order')]);
    }

    /** POST packing/scan { code, order?, package? } */
    public function scan(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            $order = $request->input('order') ? Selling::find($request->input('order')) : null;
            $found = Packing::scan($order, trim((string) $request->input('code')), $request->input('package'));

            return $found + (in_array($found['result'], ['packed', 'extra'], true) ? ['station' => Packing::show($order->refresh())] : []);
        });
    }

    public function show(string $id)
    {
        return response()->json(Packing::show(Selling::find($id)));
    }

    public function start(Request $request, string $id)
    {
        return $this->step($id, fn ($order) => Packing::start($order, $request->input('station')));
    }

    public function addCarton(string $id)
    {
        return $this->step($id, fn ($order) => Packing::addCarton($order));
    }

    /** PUT packing/{id}/cartons/{carton} { box, length, width, height, weight, status, accept } */
    public function carton(Request $request, string $id, string $carton)
    {
        return $this->step($id, fn ($order) => Packing::edit($order, $carton, $request->only(['box', 'length', 'width', 'height', 'weight', 'status', 'accept'])));
    }

    /** PUT packing/{id}/items { carton, key, units } */
    public function items(Request $request, string $id)
    {
        return $this->step($id, fn ($order) => Packing::set($order, (string) $request->input('carton'), (string) $request->input('key'), (int) $request->input('units')));
    }

    public function setAside(Request $request, string $id)
    {
        return $this->step($id, fn ($order) => Packing::setAside($order, (string) $request->input('extra')));
    }

    /** POST packing/{id}/short { key, units, then: back|ship } */
    public function short(Request $request, string $id)
    {
        return $this->step($id, fn ($order) => Packing::short($order, (string) $request->input('key'), (int) $request->input('units'), $request->input('then') === 'back' ? 'back' : 'ship'));
    }

    /** PUT packing/{id} { station, hide_prices, slip_printed, labels_printed } */
    public function note(Request $request, string $id)
    {
        return $this->step($id, fn ($order) => Packing::note($order, $request->only(['station', 'hide_prices', 'slip_printed', 'labels_printed'])));
    }

    public function finish(string $id)
    {
        return $this->step($id, fn ($order) => Packing::finish($order));
    }

    private function step(string $id, callable $do)
    {
        return StockControl::attempt(function () use ($id, $do) {
            $do(Selling::find($id));

            return Packing::show(Selling::find($id));
        });
    }
}
