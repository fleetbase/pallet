<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Shipments our own drivers bring, and returns they fetch, as orders in Fleet-Ops. Pallet makes
 * the order and leaves it to dispatch: it never assigns or dispatches a driver.
 */
class Delivery
{
    public const PROOFS = ['photo', 'signature', 'scan'];

    public static function isOn(): bool
    {
        return class_exists(Order::class);
    }

    /** Why no driver can be sent for an order yet, or null. */
    public static function refusal(SalesOrder $order): ?string
    {
        return match (true) {
            !$order->warehouse?->place_uuid             => ($order->warehouse?->name ?? 'The warehouse') . ' needs an address before a driver can be sent.',
            !Fulfilment::place($order->ship_to)         => "{$order->order_number} has no delivery address.",
            default                                     => null,
        };
    }

    /** Whether the drop-off is on the map, so dispatch can route to it. */
    public static function preview(SalesOrder $order): array
    {
        $address = (array) $order->ship_to;
        $place   = !empty($address['uuid']) ? Place::where('uuid', $address['uuid'])->first() : null;

        return ['to' => self::spot($place) ?? (is_numeric($address['lat'] ?? null) ? ['lat' => (float) $address['lat'], 'lng' => (float) $address['lng']] : null), 'from' => $order->warehouse ? Warehouses::point($order->warehouse) : null];
    }

    private static function spot(?Place $place): ?array
    {
        $at = $place?->location;

        return $at instanceof Point && ((float) $at->getLat() !== 0.0 || (float) $at->getLng() !== 0.0) ? ['lat' => $at->getLat(), 'lng' => $at->getLng()] : null;
    }

    /** The customer's address as a place: the one it was picked from, else one made for this delivery. */
    private static function place(array $address, ?string $name, ?string $phone): Place
    {
        if (!empty($address['uuid']) && ($known = Place::where('uuid', $address['uuid'])->first())) {
            return $known;
        }

        return Place::create(['company_uuid' => session('company'), 'name' => $address['name'] ?? $name, 'street1' => $address['line'] ?? null, 'street2' => $address['line2'] ?? null, 'city' => $address['city'] ?? null, 'postal_code' => $address['postcode'] ?? null, 'country' => $address['country'] ?? null, 'phone' => $phone, 'location' => new Point((float) ($address['lat'] ?? 0), (float) ($address['lng'] ?? 0))]);
    }

    public static function create(SalesOrder $order, Shipment $shipment, Collection $packages): Order
    {
        if ($why = self::refusal($order)) {
            throw new \RuntimeException($why);
        }
        if ($known = self::known($order, $shipment)) {
            $shipment->update(['meta' => ['is_shared_order' => true] + (array) $shipment->meta]);

            return $known;
        }
        $contact = Backorders::contact($order);
        $there   = self::place((array) $order->ship_to, $order->customer?->name, $contact['phone'] ?? null);
        $made    = self::order($order, $order->warehouse->place_uuid, $there->uuid, $packages->map(fn ($package) => [
            'name'   => "CTN-{$package->number}", 'type' => 'package', 'internal_id' => "{$order->order_number}-{$package->number}", 'description' => $package->items->map(fn ($item) => "{$item->quantity} × " . Fulfilment::thing($item->product, $item->variant)['name'])->implode(', '),
            'weight' => $package->weight, 'weight_unit' => 'kg', 'length' => $package->length, 'width' => $package->width, 'height' => $package->height, 'dimensions_unit' => 'cm', 'meta' => ['package' => $package->uuid],
        ])->all(), ['internal_id' => $shipment->number, 'pod' => data_get($shipment->meta, 'pod'), 'start' => $shipment->window_start, 'end' => $shipment->window_end, 'notes' => $shipment->dock ? "Collect at {$shipment->dock}" : null, 'meta' => ['pallet_shipment' => $shipment->public_id]]);

        return $made;
    }

    /** The delivery an extension made for this order already. It serves one shipment: what goes later needs its own. */
    private static function known(SalesOrder $order, Shipment $shipment): ?Order
    {
        $known   = Extensions::collect(Extensions::DELIVERY_ORDERS, $order, $shipment)->first(fn ($one) => $one instanceof Order);
        $isTaken = $known && Shipment::where('sales_order_uuid', $order->uuid)->where('uuid', '!=', $shipment->uuid)->where('fleetops_order_uuid', $known->uuid)->where('status', '!=', 'cancelled')->exists();

        return $known && !$isTaken && !in_array($known->status, ['canceled', 'cancelled', 'order_canceled'], true) ? $known : null;
    }

    /** Whether its Fleet-Ops order is one another extension made and keeps. */
    public static function isShared(Shipment $shipment): bool
    {
        return (bool) data_get($shipment->meta, 'is_shared_order');
    }

    /** A driver fetches goods from the customer. */
    public static function fetch(SalesReturn $return, SalesOrder $order, Warehouse $to): Order
    {
        if (!$to->place_uuid || !Fulfilment::place($order->ship_to)) {
            throw new \RuntimeException(!$to->place_uuid ? "{$to->name} needs an address before a driver can bring goods there." : "{$order->order_number} has no address to collect from.");
        }
        $from = self::place((array) $order->ship_to, $order->customer?->name, Backorders::contact($order)['phone'] ?? null);

        return self::order($order, $from->uuid, $to->place_uuid, $return->lines->map(fn ($line) => ['name' => Fulfilment::thing($line->product, $line->variant)['name'], 'sku' => $line->variant?->sku ?: $line->product?->sku, 'type' => 'product', 'description' => "{$line->expected} to return", 'meta' => ['quantity' => $line->expected, 'return_line' => $line->uuid]])->all(), ['internal_id' => $return->number, 'start' => $return->window_start, 'end' => $return->window_end, 'notes' => "Return for {$order->order_number}", 'meta' => ['pallet_return' => $return->public_id]]);
    }

    private static function order(SalesOrder $for, string $from, string $to, array $things, array $with): Order
    {
        $payload = Payload::create(['company_uuid' => session('company'), 'pickup_uuid' => $from, 'dropoff_uuid' => $to, 'type' => 'transport']);
        foreach ($things as $thing) {
            $payload->entities()->create(['company_uuid' => session('company'), 'payload_uuid' => $payload->uuid] + $thing);
        }
        $config = OrderConfig::defaultOrCreate();
        $pod    = in_array($with['pod'] ?? null, self::PROOFS, true) ? $with['pod'] : null;

        return Order::create(array_filter([
            'company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'payload_uuid' => $payload->uuid, 'customer_uuid' => $for->customer_uuid, 'customer_type' => $for->customer_uuid ? \Fleetbase\FleetOps\Models\Contact::class : null, 'order_config_uuid' => $config?->uuid, 'type' => $config?->key ?? 'transport', 'status' => 'created', 'internal_id' => $with['internal_id'],
            'pod_required' => $pod !== null, 'pod_method' => $pod, 'scheduled_at' => $with['start'] ?? null, 'time_window_start' => $with['start'] ?? null, 'time_window_end' => $with['end'] ?? null, 'notes' => $with['notes'] ?? null, 'meta' => $with['meta'],
        ], fn ($value) => $value !== null));
    }

    public static function find(?string $uuid): ?Order
    {
        return $uuid && self::isOn() ? Order::where('uuid', $uuid)->first() : null;
    }

    /** Whether a driver has it or is on the way, so Pallet leaves it alone. */
    public static function isMoving(Shipment $shipment): bool
    {
        $order = self::find($shipment->fleetops_order_uuid);

        if ($order && self::isShared($shipment)) {
            // it can be dispatched long before Pallet packs, so only a driver who set off counts
            return (bool) $order->started;
        }

        return $order && !in_array($order->status, ['canceled', 'cancelled'], true) && ($order->dispatched || $order->started || $order->driver_assigned_uuid);
    }

    /** Calls off an order nobody was sent for. */
    public static function cancel(Shipment $shipment): void
    {
        $order = self::isShared($shipment) ? null : self::find($shipment->fleetops_order_uuid);
        if ($order && !self::isMoving($shipment) && !in_array($order->status, ['canceled', 'cancelled', 'completed'], true)) {
            $order->cancel();
        }
    }

    public static function shown(Shipment $shipment): ?array
    {
        $order = self::find($shipment->fleetops_order_uuid);

        return $order ? self::row($order) : null;
    }

    public static function row(Order $order): array
    {
        $driver = $order->driverAssigned;

        return [
            'uuid' => $order->uuid, 'id' => $order->public_id, 'tracking' => $order->trackingNumber?->tracking_number, 'status' => $order->status, 'driver' => $driver?->name, 'vehicle' => $order->vehicleAssigned?->plate_number ?? $driver?->vehicle?->plate_number, 'started_at' => StockControl::at($order->started_at), 'dispatched' => (bool) $order->dispatched,
            'eta'  => StockControl::at($order->time_window_end ?? $order->scheduled_at),
        ];
    }

    /** A Fleet-Ops order moved: collected posts its shipment, completed closes it. A return that was fetched is marked so. */
    public static function changed(Order $order): void
    {
        // one delivery can bring the orders of several stores
        $shipments = Shipment::where('fleetops_order_uuid', $order->uuid)->where('status', '!=', 'cancelled')->get();
        $return    = $shipments->isNotEmpty() ? null : SalesReturn::where('fleetops_order_uuid', $order->uuid)->first();
        if ($shipments->isEmpty() && !$return) {
            return;
        }
        $had = session('company');
        session(['company' => $order->company_uuid]);
        try {
            $isDone = $order->status === 'completed';
            if ($return && ($order->started || $isDone) && !data_get($return->meta, 'collected_at')) {
                $return->update(['meta' => array_merge((array) $return->meta, ['collected_at' => Carbon::now()->toIso8601String()])]);
            }
            foreach ($shipments as $shipment) {
                if (!$shipment->posted_at && $shipment->status === 'waiting' && ($order->started || $isDone)) {
                    $shipment->driver = $order->driverAssigned?->name;
                    $shipment->save();
                    $shipment = Shipping::post($shipment);
                }
                $isDone && $shipment->posted_at && Shipping::delivered($shipment, false);
            }
        } finally {
            session(['company' => $had]);
        }
    }
}
