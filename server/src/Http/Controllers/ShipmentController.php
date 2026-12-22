<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Support\CarrierShipping;
use Fleetbase\Pallet\Support\CarrierTracking;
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

    /* ── With a carrier an extension brought ─────────────────────────── */

    private const ASKED = ['account', 'ship_on', 'insured', 'window_start', 'window_end', 'pod', 'options', 'incoterm', 'export_reason'];

    /** POST shipments/order/{order}/rates { packages, account?, … }: what connected carriers charge for these cartons */
    public function rates(Request $request, string $order)
    {
        return StockControl::attempt(function () use ($request, $order) {
            $order = Selling::find($order);
            if ($why = Shipping::refusal($order)) {
                throw new \RuntimeException($why);
            }

            return CarrierShipping::rates($order, Shipping::ready($order)->when($request->input('packages'), fn ($all, $only) => $all->whereIn('uuid', (array) $only))->values(), $request->only(self::ASKED));
        });
    }

    /** POST shipments/{id}/rates: the same, for a shipment that is there already */
    public function ratesFor(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $shipment = Shipping::find($id);
            if ($why = CarrierShipping::bookRefusal($shipment)) {
                throw new \RuntimeException($why);
            }

            return CarrierShipping::rates($shipment->salesOrder, Package::where('shipment_uuid', $shipment->uuid)->orderBy('number')->get(), ['ship_on' => $shipment->ship_on, 'insured' => $shipment->insured] + $request->only(self::ASKED));
        });
    }

    /** POST shipments/{id}/book { rate? } */
    public function book(Request $request, string $id)
    {
        return $this->step($id, fn ($shipment) => CarrierShipping::bookAgain($shipment, $request->only(['rate'])));
    }

    /** POST shipments/{id}/void { done? }: `done` when it was cancelled with the carrier directly */
    public function void(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $did = CarrierShipping::void(Shipping::find($id), $request->boolean('done'));

            return Shipping::show(Shipping::find($id)) + ['then' => $did['then'], 'pickup_left' => $did['pickup_left'] ?? null];
        });
    }

    /** POST shipments/{id}/track: asks the carrier now */
    public function track(string $id)
    {
        return $this->step($id, fn ($shipment) => CarrierTracking::poll($shipment));
    }

    /** POST shipments/{id}/pickup { from, until, note } */
    public function pickup(Request $request, string $id)
    {
        return $this->step($id, fn ($shipment) => CarrierShipping::pickup($shipment, $request->only(['from', 'until', 'note'])));
    }

    /** DELETE shipments/{id}/pickup: takes the collection back with the carrier */
    public function cancelPickup(string $id)
    {
        return $this->step($id, fn ($shipment) => CarrierShipping::cancelPickup($shipment));
    }

    /** GET shipments/{id}/labels/{paper}: the file as the carrier made it */
    public function label(string $id, string $paper)
    {
        try {
            $shipment = Shipping::find($id);
            $file     = CarrierShipping::file(CarrierShipping::document($paper, $shipment), $shipment->number);

            return response($file['content'], 200, ['Content-Type' => $file['type'], 'Content-Disposition' => 'inline; filename="' . $file['name'] . '"']);
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    /** POST shipments/{id}/labels/{paper}/print { printer }: a ZPL label, to one of the organization's label printers */
    public function printLabel(Request $request, string $id, string $paper)
    {
        return StockControl::attempt(fn () => CarrierShipping::printLabel(CarrierShipping::document($paper, Shipping::find($id)), (string) $request->input('printer')));
    }

    private function step(string $id, callable $do)
    {
        return StockControl::attempt(function () use ($id, $do) {
            $do(Shipping::find($id));

            return Shipping::show(Shipping::find($id));
        });
    }
}
