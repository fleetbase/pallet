<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Requests\Internal\v1\CreateSupplierRequest;

class SupplierController extends PalletResourceController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'supplier';

    /**
     * Validation for console writes. validateRequest() only applies a request class
     * when this property is set, so without it internal creates were unvalidated and
     * an empty submission produced a supplier with no name at all.
     */
    public $createRequest = CreateSupplierRequest::class;

    public $updateRequest = CreateSupplierRequest::class;

    /**
     * A supplier row says what it supplies and how it delivers: products naming it,
     * open purchase orders, the last order, and the share of received orders that
     * arrived by their expected date.
     */
    public function onQueryRecord($query)
    {
        static::withActivity($query);
    }

    public function onFindRecord($query)
    {
        static::withActivity($query);
    }

    public static function withActivity($query): void
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('vendors.*');
        }
        $orders = 'from pallet_purchase_orders po where po.supplier_uuid = vendors.uuid and po.deleted_at is null';
        $query->selectRaw('(select count(*) from pallet_products p where p.supplier_uuid = vendors.uuid and p.deleted_at is null) as products_count')
            ->selectRaw("(select count(*) {$orders} and po.status in ('pending','approved','ordered','sent','confirmed','partial','partially_received')) as open_orders_count")
            ->selectRaw("(select max(po.created_at) {$orders}) as last_order_at")
            ->selectRaw("(select count(*) {$orders} and po.status in ('received','closed','closed_short')) as received_orders_count")
            ->selectRaw("(select count(*) {$orders} and po.status in ('received','closed','closed_short') and po.expected_delivery_at is not null and po.updated_at <= po.expected_delivery_at + interval 1 day) as on_time_count");
    }
}
