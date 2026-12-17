<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\Packing;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Where sales orders stand between their holds and the customer, and what picking, packing, shipping and returns share. */
class Fulfilment
{
    /** Pick lists somebody still has to walk. */
    public const OPEN_LISTS = ['pending', 'released', 'assigned', 'in_progress'];
    /** Walked. `packed` once every order on it is in its cartons. */
    public const DONE_LISTS = ['completed', 'picked', 'packed', 'shipped'];
    public const GONE_LISTS = ['cancelled', 'canceled'];

    /**
     * Units of each order by how far they came, and the stage that makes: `picking`, `to_pack`,
     * `packed`, `handed` (waits for the driver), `stuck` (its shipment could not post), `shipped`, `delivered`, or null before picking.
     *
     * @param iterable<SalesOrder> $orders
     *
     * @return Collection<string, array> by order uuid
     */
    public static function progress(iterable $orders): Collection
    {
        $orders = collect($orders)->keyBy('uuid');
        $ids    = $orders->keys()->all();
        $lines  = self::pickedLines($ids)->groupBy('order_uuid');
        $boxes  = DB::table('pallet_package_items as i')->join('pallet_packages as p', 'p.uuid', '=', 'i.package_uuid')->whereNull('i.deleted_at')->whereNull('p.deleted_at')->whereIn('p.sales_order_uuid', $ids)->get(['p.sales_order_uuid', 'p.uuid', 'p.shipment_uuid', 'i.quantity'])->groupBy('sales_order_uuid');
        $ships  = Shipment::whereIn('sales_order_uuid', $ids)->where('status', '!=', 'cancelled')->orderBy('id')->get()->groupBy('sales_order_uuid');
        $done   = Packing::whereIn('sales_order_uuid', $ids)->orderBy('id')->get()->keyBy('sales_order_uuid');
        $total  = DB::table('pallet_sales_order_items')->whereNull('deleted_at')->whereIn('sales_order_uuid', $ids)->get(['sales_order_uuid', 'quantity', 'quantity_fulfilled', 'meta'])->groupBy('sales_order_uuid');

        return $orders->map(function ($order) use ($lines, $boxes, $ships, $done, $total) {
            $mine      = $lines[$order->uuid] ?? collect();
            $shipments = $ships[$order->uuid] ?? collect();
            $gone      = $shipments->whereNotNull('posted_at');
            $packed    = $boxes[$order->uuid] ?? collect();
            $left      = (int) $packed->whereNotIn('shipment_uuid', $gone->pluck('uuid'))->sum('quantity');
            $items     = $total[$order->uuid] ?? collect();
            $ordered   = (int) $items->sum(fn ($item) => (int) $item->quantity - (int) data_get(json_decode((string) $item->meta, true), 'closed_short', 0));
            $shipped   = (int) $items->sum('quantity_fulfilled');
            $picked    = max(0, (int) $mine->sum('quantity_picked') - ($mine->isEmpty() ? 0 : $shipped));
            $open      = $mine->filter(fn ($line) => in_array($line->list_status, self::OPEN_LISTS, true));
            $waiting   = $shipments->first(fn ($shipment) => $shipment->posted_at === null);
            $isDone    = ($done[$order->uuid] ?? null)?->status === 'finished';
            $stage     = match (true) {
                $waiting?->status === 'held'                                                                                             => 'stuck',
                $waiting !== null                                                                                                        => 'handed',
                $open->isNotEmpty()                                                                                                      => 'picking',
                $left > 0 && $isDone && $left >= $picked                                                                                 => 'packed',
                $picked > 0                                                                                                              => 'to_pack',
                $shipped > 0 && $shipped >= $ordered && $gone->isNotEmpty() && $gone->every(fn ($shipment) => $shipment->delivered_at)    => 'delivered',
                $shipped > 0 && $shipped >= $ordered                                                                                     => 'shipped',
                default                                                                                                                  => null,
            };

            return [
                'stage'     => $stage, 'ordered' => $ordered, 'to_pick' => (int) $open->whereNull('picked_at')->sum('quantity_requested'), 'picked' => $picked, 'packed' => $left, 'shipped' => $shipped,
                'delivered' => (int) $gone->whereNotNull('delivered_at')->sum('units'), 'is_packed' => $isDone, 'packages' => $packed->whereNotIn('shipment_uuid', $gone->pluck('uuid'))->unique('uuid')->count(), 'lists' => $open->pluck('list')->unique()->values()->all(),
                'shipment'  => ($last = $shipments->last()) ? ['id' => $last->public_id, 'number' => $last->number, 'status' => $last->status, 'method' => $last->method, 'carrier' => $last->carrier, 'posted_at' => StockControl::at($last->posted_at), 'delivered_at' => StockControl::at($last->delivered_at)] : null,
            ];
        });
    }

    /** Every pick line of these orders that was not called off. A list made before lines named their order says it itself. */
    public static function pickedLines(array $orders): Collection
    {
        return DB::table('pallet_pick_list_items as i')->join('pallet_pick_lists as l', 'l.uuid', '=', 'i.pick_list_uuid')->whereNull('i.deleted_at')->whereNull('l.deleted_at')->whereNotIn('l.status', self::GONE_LISTS)
            ->where(fn ($query) => $query->whereIn('i.sales_order_uuid', $orders)->orWhere(fn ($old) => $old->whereNull('i.sales_order_uuid')->whereIn('l.sales_order_uuid', $orders)))
            ->selectRaw('i.uuid, i.quantity_requested, i.quantity_picked, i.picked_at, i.status, i.sales_order_item_uuid, i.product_uuid, i.variant_uuid, i.inventory_uuid, i.reservation_uuid, i.lot_number, l.status as list_status, l.pick_list_number as list, l.uuid as list_uuid, coalesce(i.sales_order_uuid, l.sales_order_uuid) as order_uuid')->orderBy('i.id')->get();
    }

    /* ── Small things ─────────────────────────────────────────────────── */

    /** The next number of a series: WAVE-0001, PL-0001, SHP-0001. Asked for inside the transaction that uses it. */
    public static function next(string $prefix, string $table, string $column = 'number', int $ahead = 1): string
    {
        $last = DB::table($table)->where('company_uuid', session('company'))->where($column, 'like', $prefix . '%')->pluck($column)
            ->map(fn ($number) => preg_match('/^' . preg_quote($prefix, '/') . '(\d{4,7})$/', (string) $number, $found) ? (int) $found[1] : 0)->max() ?? 0;

        return $prefix . str_pad((string) ($last + $ahead), 4, '0', STR_PAD_LEFT);
    }

    /** What one unit weighs, in kilograms, or null when nobody said. */
    public static function kilos(?Product $product, ?ProductVariant $variant = null): ?float
    {
        $of   = $variant && (float) $variant->weight > 0 ? $variant : $product;
        $unit = ['kg' => 1, 'g' => 0.001, 'lb' => 0.45359237, 'lbs' => 0.45359237, 'oz' => 0.028349523][strtolower((string) ($of?->weight_unit ?: 'kg'))] ?? null;

        return $of && $unit && (float) $of->weight > 0 ? (float) $of->weight * $unit : null;
    }

    public static function thing(?Product $product, ?ProductVariant $variant = null): array
    {
        return ['uuid' => $product?->uuid, 'id' => $product?->public_id, 'name' => trim(($product?->name ?? 'A product') . ($variant ? " · {$variant->name}" : '')), 'sku' => $variant?->sku ?: $product?->sku, 'photo' => $product?->photo_url, 'barcode' => $variant?->barcode ?: $product?->barcode, 'variant_uuid' => $variant?->uuid, 'lot_tracked' => (bool) $product?->is_lot_tracked];
    }

    /** An order the way these screens name one. */
    public static function order(?SalesOrder $order): ?array
    {
        return $order ? [
            'uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id, 'customer' => $order->customer?->name, 'customer_id' => $order->customer?->public_id, 'ship_by' => $order->expected_delivery_at ? \Illuminate\Support\Carbon::parse($order->expected_delivery_at)->format('Y-m-d') : null, 'delivery' => $order->delivery_method,
            'channel' => $order->channel, 'channel_reference' => $order->channel_reference, 'on_hold' => $order->on_hold_at !== null, 'hold_reason' => $order->hold_reason, 'status' => $order->status,
        ] : null;
    }

    public static function zone(?BinLocation $bin): ?array
    {
        return $bin?->zone ? ['uuid' => $bin->zone->uuid, 'code' => $bin->zone->code ?: $bin->zone->name, 'name' => $bin->zone->name] : null;
    }

    /** An address on one line. */
    public static function place(mixed $address): ?string
    {
        return implode(', ', array_filter(array_map(fn ($part) => ((array) $address)[$part] ?? null, ['line', 'line2', 'city', 'postcode', 'country']))) ?: null;
    }

    /** Where a warehouse is, in lines. */
    public static function warehouse(?Warehouse $warehouse): ?array
    {
        $place = $warehouse?->place;

        return $warehouse ? ['uuid' => $warehouse->uuid, 'id' => $warehouse->public_id, 'name' => $warehouse->name, 'line' => $place ? implode(', ', array_filter([$place->street1, $place->street2, $place->city, $place->postal_code, $place->country])) : null, 'point' => Warehouses::point($warehouse)] : null;
    }

    /** The day it is at a warehouse: in its own time zone, else Pallet's, else the one at its address, else the one of whoever looks. */
    public static function today(?Warehouse $warehouse, ?string $zoneHere = null): Carbon
    {
        $place = $warehouse?->place;
        $point = $place?->location;
        $at    = $point && ((float) $point->getLat() || (float) $point->getLng()) ? [(float) $point->getLat(), (float) $point->getLng()] : [null, null];
        $here  = in_array($zoneHere, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $zoneHere : null;
        $zone  = $warehouse?->timezone ?: PalletSettings::get('general.timezone') ?: Warehouses::timezoneAt($at[0], $at[1], $place?->country) ?: $here;

        return now()->timezone($zone ?: config('app.timezone'))->startOfDay();
    }

    public static function box(Package $package): array
    {
        return ['name' => $package->box, 'length' => $package->length, 'width' => $package->width, 'height' => $package->height, 'volume' => $package->length && $package->width && $package->height ? round($package->length * $package->width * $package->height / 1000000, 3) : null];
    }

    /** Why this person may not, or null. Nothing is guarded before Pallet's permissions are installed. */
    public static function refusal(string $permission): ?string
    {
        return Access::isInstalled() ? Access::refusal($permission) : null;
    }

    /** Refuses in words when somebody may not do this: Fleetbase's permissions decide, nothing else does. */
    public static function allow(string $permission): void
    {
        if ($why = self::refusal($permission)) {
            throw new \RuntimeException($why);
        }
    }

    /** Everybody who can be asked for something. */
    public static function people(string $permission): array
    {
        return Access::people($permission)->map(fn ($user) => ['uuid' => $user->uuid, 'name' => $user->name])->values()->all();
    }

    /** Tells everybody else who may decide. */
    public static function ask(string $subject, string $message, string $id, string $route): int
    {
        $people = Access::people('approve sales-order')->where('uuid', '!=', session('user'));
        $people->isNotEmpty() && \Illuminate\Support\Facades\Notification::send($people, new \Fleetbase\Pallet\Notifications\FulfilmentAsked($subject, $message, $id, $route));

        return $people->count();
    }
}
