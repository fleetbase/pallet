import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Routes | canonical grouped routes', function (hooks) {
    setupTest(hooks);

    test('canonical grouped routes resolve', function (assert) {
        [
            'home',
            'catalog/products/index',
            'catalog/products/index/new',
            'catalog/products/index/details',
            'catalog/products/index/edit',
            'catalog/suppliers/index',
            'catalog/suppliers/index/new',
            'catalog/suppliers/index/details',
            'catalog/suppliers/index/edit',
            'facilities/warehouses/index',
            'facilities/warehouses/index/new',
            'facilities/warehouses/index/details',
            'facilities/warehouses/index/edit',
            'facilities/locations/index',
            'facilities/zones/index',
            'inventory/index',
            'inventory/index/new',
            'inventory/index/details',
            'inventory/index/edit',
            'inventory/index/new-stock-adjustment',
            'inventory/batches',
            'inventory/quality',
            'inventory/adjustments',
            'inventory/adjustment-settings',
            'inventory/movements',
            'inventory/reconcile',
            'inventory/put-away',
            'inventory/kits',
            'inventory/low-stock',
            'inventory/expired-stock',
            'orders/purchase-orders',
            'orders/purchase-orders/index',
            'orders/purchase-orders/index/new',
            'orders/purchase-orders/details',
            'orders/purchase-orders/index/edit',
            'orders/purchasing',
            'orders/sales-orders/index',
            'orders/sales-orders/index/new',
            'orders/sales-orders/details',
            'orders/sales-orders/index/edit',
            'operations/transfers/index',
            'operations/transfers/details',
            'operations/cycle-counts/index',
            'operations/cycle-counts/details',
            'operations/cycle-counts/variance',
            'operations/pick-lists/index',
            'operations/pick-lists/details',
            'operations/waves/index',
            'operations/waves/details',
            'operations/reservations',
            'analytics/reports/index',
            'analytics/reports/index/new',
            'analytics/reports/index/details',
            'analytics/reports/index/edit',
            'analytics/audits/index',
            'analytics/audits/index/details',
        ].forEach((routeName) => {
            assert.ok(this.owner.lookup(`route:${routeName}`), `${routeName} route resolves`);
        });
    });
});
