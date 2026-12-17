import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Controllers | canonical grouped controllers', function (hooks) {
    setupTest(hooks);

    test('canonical grouped controllers resolve', function (assert) {
        [
            'catalog/products/index',
            'catalog/products/index/details',
            'catalog/suppliers/index',
            'catalog/suppliers/index/new',
            'catalog/suppliers/index/details',
            'catalog/suppliers/index/edit',
            'facilities/warehouses/index',
            'facilities/warehouses/index/details',
            'inventory/index',
            'inventory/adjustments',
            'inventory/movements',
            'inventory/kits',
            'orders/purchase-orders/index',
            'orders/purchase-orders/index/new',
            'orders/purchase-orders/details',
            'orders/purchase-orders/index/edit',
            'orders/sales-orders/index',
            'orders/sales-orders/index/new',
            'orders/sales-orders/details',
            'orders/sales-orders/index/edit',
            'operations/transfers',
            'operations/cycle-counts/index',
            'operations/cycle-counts/details',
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
        ].forEach((controllerName) => {
            assert.ok(this.owner.lookup(`controller:${controllerName}`), `${controllerName} controller resolves`);
        });
    });
});
