import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import VirtualRoute from '@fleetbase/pallet-engine/routes/virtual';
import { buildPalletPagePanels } from '@fleetbase/pallet-engine/extension';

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
            'orders/returns',
            'orders/sales-orders',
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
            'operations/packing',
            'operations/pack',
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

    // not re-exported into the app: the console has a `virtual` route of its own
    test('a page of another extension is found by section and slug, and listed in its section', function (assert) {
        const page = { slug: 'sync', section: 'orders', title: 'Sync', view: null };
        const pages = [];
        const menuService = {
            getMenuItems: () => pages,
            lookupMenuItem: (registry, slug, view, section) => (registry === 'engine:pallet' && slug === page.slug && section === page.section ? page : undefined),
        };
        this.owner.register('route:pallet-virtual', VirtualRoute);
        this.owner.register('service:universe/menu-service', menuService, { instantiate: false });
        this.owner.register('service:universe', { getViewFromTransition: () => null }, { instantiate: false });
        assert.strictEqual(this.owner.lookup('route:pallet-virtual').model({ section: 'orders', slug: 'sync' }, {}), page);

        const orders = buildPalletPagePanels((key) => key, menuService).find((panel) => panel.slug === 'pallet-orders');
        const before = orders.items.length;
        pages.push(page);
        assert.strictEqual(orders.items.length, before + 1, 'registered after the panel, and there when the menu is drawn');
    });
});
