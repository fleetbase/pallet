<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Support\Collection;

/**
 * What other extensions add to Pallet's server. Pallet names the places and knows nothing of who fills them; another
 * extension registers in its service provider:
 *
 *     Extensions::add(Extensions::PRODUCT_GROUPS, 'my-group', fn (Builder $query) => $query->whereNull('…'));
 *
 * Adding under a key that is taken replaces it, so a provider that boots twice registers once.
 *
 * A shipping carrier is not a place here: it is a driver with a contract of its own, registered with
 * Carriers\Carriers::register() (see docs/carriers.md).
 */
class Extensions
{
    /** key → fn (Builder $products): a view or rail group of the product list, counted with the others. */
    public const PRODUCT_GROUPS = 'product.groups';

    /** parameter → fn (Builder $products, string $value): a filter of the product list. */
    public const PRODUCT_FILTERS = 'product.filters';

    /** key → fn (Product $product): array of events for the Activity tab: kind, group, id, message, by, at. */
    public const PRODUCT_TIMELINE = 'product.timeline';

    /** column → ['label' => string, 'value' => fn (Product $product)]: a column the product export offers. */
    public const PRODUCT_EXPORT = 'product.export';

    /** key → string[]: keys an extension keeps in a product's meta, which a copy leaves behind. */
    public const PRODUCT_META = 'product.meta';

    /** key → string[]: keys a category may carry for an extension. */
    public const CATEGORY_SETTINGS = 'category.settings';

    /** key → fn (Supplier $supplier): [['owed' => int, 'overdue' => int, 'currency' => string, 'url' => ?string]], in minor units, from whoever keeps the books. */
    public const SUPPLIER_PAYABLES = 'supplier.payables';

    /** key → fn (Warehouse $warehouse): [['name' => string, 'text' => string]], what else relies on a warehouse, shown before it is closed or deleted. */
    public const WAREHOUSE_FACTS = 'warehouse.facts';

    /** key → fn (Warehouse $next, ?Warehouse $now): [['name' => string, 'now' => string, 'after' => string]], what another default warehouse changes for an extension. */
    public const WAREHOUSE_DEFAULT = 'warehouse.default';

    /** key → fn (SalesOrder $order, ?Shipment $shipment): [['name' => string, 'text' => string]], what shipping an order writes elsewhere; with a shipment, what it wrote. */
    public const SHIPPING_WRITES = 'sales.shipping_writes';

    /**
     * key → fn (Shipment $shipment, string $event): void, told after stock was written: `shipped`, `delivered` or `undone`; and when a
     * carrier's booking changed: `booked` (the shipment then has its cost in `price` and `currency`, its `tracking_number` and
     * `tracking_url`), `voided`, and `tracking` (`carrier_status` moved). Ignore the events you do not know: more may come.
     */
    public const SHIPMENT_EVENTS = 'sales.shipment_events';

    /**
     * key → fn (SalesOrder $order, Shipment $shipment): Order[], the Fleet-Ops order that already delivers this sales order, when the extension made one.
     * Our own fleet then uses it, so nobody is sent twice. It stays the extension's: Pallet never cancels it.
     */
    public const DELIVERY_ORDERS = 'sales.delivery_orders';

    /** key → fn (SalesReturn $return, bool $isPreview): [['name' => string, 'text' => string, 'url' => ?string]], what crediting a return writes in the books, or wrote. */
    public const RETURN_CREDITS = 'sales.return_credits';

    /** channel → ['label' => string, 'icon' => string]: where an order came from, when that is not Pallet itself. An extension writes its orders with Selling::save() and `channel`. */
    public const SALES_CHANNELS = 'sales.channels';

    /** key → fn (Builder $orders): a view of the sales order list, counted with the others. */
    public const SALES_VIEWS = 'sales.views';

    /** parameter → fn (Builder $orders, string $value): a filter of the sales order list. */
    public const SALES_FILTERS = 'sales.filters';

    /** key → fn (SalesOrder $order): array a row of the list carries as `ext.{key}`, for a column of the extension. */
    public const SALES_ROWS = 'sales.rows';

    /** key → fn (SalesOrder $order): array the document carries as `ext.{key}`, for its badges, facts, cards and tabs. */
    public const SALES_DOCUMENT = 'sales.document';

    /** key → fn (SalesOrder $order): array of events for the Activity tab: kind (the key it is grouped by), label, action, id, at, by, why, meta. */
    public const SALES_TIMELINE = 'sales.timeline';

    /** key → fn (SalesOrder $order): [['field' => string, 'why' => string]]: fields of an order the extension keeps, so Pallet does not let anybody change them. */
    public const SALES_LOCKS = 'sales.locks';

    /** column → ['label' => string, 'value' => fn (SalesOrder $order)]: a column the sales order export adds. */
    public const SALES_EXPORT = 'sales.export';

    /** section → array of defaults: settings an extension keeps with Pallet's. */
    public const SETTINGS = 'settings';

    /** @var array<string, array<string, mixed>> */
    protected static array $added = [];

    public static function add(string $place, string $key, mixed $what): void
    {
        static::$added[$place][$key] = $what;
    }

    /** @return array<string, mixed> */
    public static function all(string $place): array
    {
        return static::$added[$place] ?? [];
    }

    public static function get(string $place, ?string $key): mixed
    {
        return $key === null ? null : (static::$added[$place][$key] ?? null);
    }

    /** Asks everything added at a place and joins the answers. One that fails is reported and left out. */
    public static function collect(string $place, mixed ...$args): Collection
    {
        return collect(static::all($place))->flatMap(function ($what) use ($args) {
            try {
                return $what instanceof \Closure ? ($what(...$args) ?? []) : (array) $what;
            } catch (\Throwable $e) {
                report($e);

                return [];
            }
        })->values();
    }

    /** Asks everything added at a place and keeps each answer under its own key. One that fails is reported and left out. */
    public static function keyed(string $place, mixed ...$args): array
    {
        $answers = [];
        foreach (static::all($place) as $key => $what) {
            try {
                $answers[$key] = $what(...$args);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $answers;
    }

    /** Takes away what was added, for tests. */
    public static function forget(?string $place = null): void
    {
        $place ? static::$added[$place] = [] : static::$added = [];
    }
}
