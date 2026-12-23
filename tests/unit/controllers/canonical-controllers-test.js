import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Controllers | canonical grouped controllers', function (hooks) {
    setupTest(hooks);

    test('canonical grouped controllers resolve', function (assert) {
        [
            'catalog/products/index',
            'catalog/products/index/details',
            'catalog/suppliers/index',
            'catalog/suppliers/index/details',
            'facilities/warehouses/index',
            'facilities/warehouses/index/details',
            'inventory/index',
            'inventory/adjustments',
            'inventory/movements',
            'inventory/kits',
            'inventory/batches',
            'inventory/quality',
            'orders/purchase-orders',
            'orders/purchase-orders/details',
            'orders/purchasing',
            'orders/returns',
            'orders/sales-orders',
            'orders/sales-orders/details',
            'operations/transfers',
            'operations/cycle-counts',
            'operations/pick-lists',
            'operations/waves',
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
