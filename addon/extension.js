import { Widget, ExtensionComponent } from '@fleetbase/ember-core/contracts';

/**
 * Pallet's pages: the dock flyout's sections on the canvas (registered in `engine:pallet` at console boot, like
 * Fleet-Ops') and the classic sidebar's navigator, built from the same tree so the two cannot drift. A section's
 * `key` names its `navigation.<key>.label`; a section without one is the untitled group at the top. Each page is
 * `[key, icon, route under console.pallet, search keywords]`, its label and description `navigation.<key>.*`.
 */
export const PALLET_PAGE_SECTIONS = [
    {
        key: null,
        icon: null,
        items: [['dashboard', 'home', 'home', ['overview', 'warehouse dashboard', 'inventory dashboard']]],
    },
    {
        key: 'catalog',
        icon: 'boxes-stacked',
        items: [
            ['products', 'boxes-stacked', 'catalog.products', ['sku', 'variants', 'items', 'catalog']],
            ['suppliers', 'user-tie', 'catalog.suppliers', ['vendors', 'procurement', 'purchasing']],
        ],
    },
    {
        key: 'facilities',
        icon: 'warehouse',
        items: [
            ['warehouses', 'warehouse', 'facilities.warehouses', ['facilities', 'storage', 'warehouse']],
            ['locations', 'sitemap', 'facilities.locations', ['bins', 'bin locations', 'storage locations', 'warehouse zones', 'areas', 'racks', 'floor']],
        ],
    },
    {
        key: 'inventory',
        icon: 'barcode',
        items: [
            ['inventory-index', 'barcode', 'inventory.index', ['stock', 'inventory levels', 'available quantity']],
            ['batches', 'layer-group', 'inventory.batches', ['batches', 'lot number', 'batch number', 'recall', 'expiry']],
            ['quality', 'shield-halved', 'inventory.quality', ['qc', 'quarantine', 'inspection', 'held stock']],
            ['put-away', 'dolly', 'inventory.put-away', ['putaway', 'unbinned', 'scan', 'bin']],
            ['stock-adjustments', 'sliders-h', 'inventory.adjustments', ['adjustments', 'corrections', 'inventory changes']],
            ['movements', 'timeline', 'inventory.movements', ['ledger', 'stock transactions', 'history']],
            ['kits', 'cubes', 'inventory.kits', ['build', 'assemble', 'break', 'bundle']],
            ['low-stock', 'exclamation-triangle', 'inventory.low-stock', ['reorder', 'low inventory', 'shortage']],
            ['expired-stock', 'calendar-times', 'inventory.expired-stock', ['expiry', 'expiration', 'perishable']],
        ],
    },
    {
        key: 'orders',
        icon: 'file-invoice-dollar',
        items: [
            ['purchase-orders', 'file-invoice-dollar', 'orders.purchase-orders', ['po', 'receiving', 'procurement', 'inbound']],
            ['sales-orders', 'cash-register', 'orders.sales-orders', ['so', 'fulfillment', 'outbound', 'customer orders']],
            ['returns', 'rotate-left', 'orders.returns', ['rma', 'sales returns', 'credit note', 'refund']],
        ],
    },
    {
        key: 'operations',
        icon: 'exchange-alt',
        items: [
            ['transfers', 'exchange-alt', 'operations.transfers', ['stock transfers', 'warehouse transfers']],
            ['cycle-counts', 'clipboard-list', 'operations.cycle-counts', ['counts', 'stock count', 'inventory audit']],
            ['pick-lists', 'list', 'operations.pick-lists', ['picking', 'pick tickets', 'fulfillment']],
            ['waves', 'water', 'operations.waves', ['wave picking', 'batch picking']],
            ['packing', 'box', 'operations.packing', ['pack station', 'cartons', 'packing slip', 'ship']],
            ['reservations', 'lock', 'operations.reservations', ['allocated stock', 'reserved stock', 'holds']],
        ],
    },
    {
        key: 'analytics',
        icon: 'chart-line',
        items: [
            ['reports', 'chart-line', 'analytics.reports', ['reporting', 'analytics', 'warehouse reports']],
            ['audits', 'magnifying-glass', 'analytics.audits', ['audit trail', 'activity', 'events']],
        ],
    },
    {
        // Settings pages: on one of them the dock draws these as the settings rail, under their groups (the fifth entry).
        key: 'settings',
        icon: 'gear',
        items: [
            ['settings-general', 'sliders', 'settings.general', ['default warehouse', 'currency', 'time zone', 'unit of measure', 'date format'], 'organization'],
            ['settings-numbering', 'hashtag', 'settings.numbering', ['document numbers', 'number pattern', 'sequence'], 'organization'],
            ['settings-notifications', 'bell', 'settings.notifications', ['alerts', 'email', 'who is told'], 'organization'],
            ['settings-warehouses', 'warehouse', 'settings.warehouses', ['put-away', 'location names', 'capacity'], 'stock'],
            ['settings-reservations', 'lock', 'settings.reservations', ['holds', 'hold expiry', 'allocation'], 'stock'],
            ['settings-counts', 'clipboard-list', 'settings.counts', ['cycle counts', 'tolerance', 'blind counts', 'programme'], 'stock'],
            ['settings-adjustments', 'sliders-h', 'settings.adjustments', ['approval', 'reasons', 'adjustment rules'], 'stock'],
            ['settings-reorder', 'cart-flatbed', 'settings.reorder', ['reorder point', 'reorder quantity'], 'stock'],
            ['settings-catalog', 'boxes-stacked', 'settings.catalog', ['sku pattern', 'new products'], 'stock'],
            ['settings-labels', 'barcode', 'settings.labels', ['label size', 'barcode prefix'], 'stock'],
            ['settings-scanner', 'mobile-screen-button', 'settings.scanner', ['handheld', 'picker pin'], 'stock'],
            ['settings-purchasing', 'file-invoice-dollar', 'settings.purchasing', ['purchase approvals', 'taxes', 'supplier email'], 'orders'],
            ['settings-receiving', 'dolly', 'settings.receiving', ['over-receipt', 'damage reasons', 'landed costs', 'quarantine'], 'orders'],
            ['settings-sales', 'cash-register', 'settings.sales', ['short stock', 'price lists', 'reserve limit', 'shelf life'], 'orders'],
            ['settings-fulfilment', 'box', 'settings.fulfilment', ['pack stations', 'boxes', 'returns', 'restocking fee'], 'orders'],
            ['settings-carriers', 'truck-fast', 'settings.carriers', ['shipping carriers', 'carrier accounts', 'labels', 'rates', 'tracking'], 'orders'],
            ['settings-extensions', 'puzzle-piece', 'settings.extensions', ['integrations', 'storefront'], 'more'],
        ],
    },
];

/** Registry the dock flyout reads Pallet's pages from (`engine:<header item id>`). */
export const PALLET_PAGES_REGISTRY = 'engine:pallet';

const PALLET_ROUTE_PREFIX = 'console.pallet.';

function translate(t, key) {
    if (typeof t !== 'function') {
        return key;
    }
    try {
        const text = t(key);
        return typeof text === 'string' && text && !text.startsWith('Missing translation') ? text : key;
    } catch {
        return key;
    }
}

/** Pages other extensions registered in a section: menu items of `engine:pallet`, drawn by the `virtual` route. */
function extensionPages(menuService, section) {
    return (menuService?.getMenuItems?.(PALLET_PAGES_REGISTRY) ?? []).filter((item) => (item.section ?? null) === section);
}

/** The page tree as dock flyout menu panels. A panel's pages are read when the menu is drawn: an extension may register after Pallet. */
export function buildPalletPagePanels(t, menuService = null) {
    return PALLET_PAGE_SECTIONS.map((section, sectionIndex) => ({
        title: section.key ? translate(t, `navigation.${section.key}.label`) : null,
        slug: `pallet-${section.key ?? 'home'}`,
        icon: section.icon,
        open: true,
        priority: sectionIndex,
        _isMenuPanel: true,
        get items() {
            const pages = section.items.map(([key, icon, route, , group], index) => ({
                id: `pallet:${route}`,
                title: translate(t, `navigation.${key}.label`),
                icon,
                route: `${PALLET_ROUTE_PREFIX}${route}`,
                priority: index,
                section: section.key ?? 'home',
                // a settings page's group in the settings rail
                ...(group ? { group: translate(t, `navigation.settings-group-${group}.label`) } : {}),
                _isPanelItem: true,
            }));
            // shown here, so not again under the panels
            return [...pages, ...extensionPages(menuService, section.key).map((item) => Object.assign(item, { _isPanelItem: true }))];
        },
    }));
}

/** The page tree as Layout::Sidebar::Navigator items (the classic sidebar): sections drill down to their pages. */
export function buildPalletNavigatorItems(t, menuService = null) {
    const page = ([key, icon, route, keywords]) => ({
        label: translate(t, `navigation.${key}.label`),
        description: translate(t, `navigation.${key}.description`),
        icon,
        route: `${PALLET_ROUTE_PREFIX}${route}`,
        keywords,
    });
    const added = ({ title, description, icon, route, routeParams, queryParams }) => ({ label: title, description, icon, route, models: routeParams, queryParams });
    return PALLET_PAGE_SECTIONS.flatMap((section) =>
        section.key
            ? [
                  {
                      label: translate(t, `navigation.${section.key}.label`),
                      description: translate(t, `navigation.${section.key}.description`),
                      icon: section.icon,
                      children: [...section.items.map(page), ...extensionPages(menuService, section.key).map(added)],
                  },
              ]
            : section.items.map(page)
    );
}

/** Register the page tree for the dock flyout. */
export function registerPalletPages(registryService, t, menuService = null) {
    if (!registryService || typeof registryService.register !== 'function') {
        return [];
    }
    const panels = buildPalletPagePanels(t, menuService);
    for (const panel of panels) {
        registryService.register(PALLET_PAGES_REGISTRY, 'menu-panel', panel.slug, panel);
    }
    return panels;
}

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');
        const widgetService = universe.getService('universe/widget-service');
        const registryService = universe.getService('registry');
        const intlService = app.lookup('service:intl');

        // Register header navigation
        menuService.registerHeaderMenuItem('Pallet', 'console.pallet', { icon: 'pallet', priority: 1, description: 'Warehouse and inventory management.' });

        // Pallet's pages for the canvas dock flyout, in collapsible sections like Fleet-Ops'.
        registerPalletPages(registryService, (key) => intlService?.t(key), menuService);

        // Register dashboard and widgets
        this.registerWidgets(widgetService);
    },

    registerWidgets(widgetService) {
        const kpiGridOptions = { w: 3, h: 4, minW: 3, minH: 4 };
        const pairedPanelGridOptions = { w: 6, h: 8, minW: 5, minH: 7 };
        const tallPanelGridOptions = { w: 6, h: 10, minW: 5, minH: 8 };

        const widgets = [
            new Widget({
                id: 'pallet-kpi-total-skus',
                name: 'Total SKUs',
                description: 'Total Pallet products and product variants tracked for inventory.',
                icon: 'boxes-stacked',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-total-skus'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-available-units',
                name: 'Available Units',
                description: 'Inventory units available to promise.',
                icon: 'box-open',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-available-units'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-reserved-units',
                name: 'Reserved Units',
                description: 'Inventory units committed to active reservations and fulfillment.',
                icon: 'lock',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-reserved-units'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-stock-value',
                name: 'Stock Value',
                description: 'Total on-hand stock value across all warehouses.',
                icon: 'sack-dollar',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-stock-value'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-low-stock',
                name: 'Low Stock',
                description: 'Inventory records at or below minimum quantity.',
                icon: 'triangle-exclamation',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-low-stock'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-expiring-soon',
                name: 'Expiring Soon',
                description: 'Inventory lots expiring in the next 30 days.',
                icon: 'calendar-xmark',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-expiring-soon'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-open-pos',
                name: 'Open POs',
                icon: 'file-invoice',
                description: 'Purchase orders still awaiting receipt.',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-open-pos'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-kpi-open-fulfillment',
                name: 'Open Fulfillment',
                description: 'Active reservations, waves, and pick lists requiring execution.',
                icon: 'clipboard-list',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/kpi-open-fulfillment'),
                grid_options: kpiGridOptions,
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'pallet-inventory-health',
                name: 'Inventory Health',
                description: 'In-stock, low-stock, out-of-stock, expired, and expiring inventory posture.',
                icon: 'heart-pulse',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/inventory-health'),
                grid_options: pairedPanelGridOptions,
                category: 'Analytics',
                default: true,
            }),
            new Widget({
                id: 'pallet-warehouse-utilization',
                name: 'Warehouse Utilization',
                description: 'Inventory units, availability, and reservations by warehouse.',
                icon: 'warehouse',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/warehouse-utilization'),
                grid_options: pairedPanelGridOptions,
                category: 'Analytics',
                default: true,
            }),
            new Widget({
                id: 'pallet-stock-movement',
                name: 'Stock Movement',
                description: 'Stock transaction volume by type over the recent operating period.',
                icon: 'arrow-trend-up',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/stock-movement'),
                grid_options: pairedPanelGridOptions,
                category: 'Analytics',
                default: true,
            }),
            new Widget({
                id: 'pallet-fulfillment-workload',
                name: 'Fulfillment Workload',
                description: 'Reservations, waves, pick lists, cycle counts, and transfers grouped by status.',
                icon: 'clipboard-list',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/fulfillment-workload'),
                grid_options: pairedPanelGridOptions,
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'pallet-reorder-risk',
                name: 'Reorder Risk',
                description: 'Products that have fallen at or below their reorder point.',
                icon: 'cart-flatbed',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/reorder-risk'),
                grid_options: tallPanelGridOptions,
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'pallet-expiring-stock',
                name: 'Expiring Stock',
                description: 'Inventory batches that are expiring within the next 30 days',
                icon: 'calendar-xmark',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/expiring-stock'),
                grid_options: tallPanelGridOptions,
                options: { title: 'Expiring Stock' },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'pallet-stock-value',
                name: 'Stock Value by Warehouse',
                description: 'Total inventory value broken down per warehouse',
                icon: 'chart-bar',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/stock-value'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Stock Value by Warehouse' },
                category: 'Legacy',
                default: false,
            }),

            new Widget({
                id: 'pallet-low-stock',
                name: 'Low Stock Alerts',
                description: 'Products that have fallen at or below their minimum stock threshold',
                icon: 'triangle-exclamation',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/low-stock'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Low Stock Alerts' },
                category: 'Legacy',
                default: false,
            }),

            new Widget({
                id: 'pallet-top-products',
                name: 'Top Products by Movement',
                description: 'Most frequently moved products based on stock transactions',
                icon: 'arrow-trend-up',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/top-products'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Top Products by Movement' },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'pallet-po-status',
                name: 'Purchase Order Status',
                description: 'Breakdown of purchase orders by status - pending, partially received, and fully received',
                icon: 'truck-ramp-box',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/po-status'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Purchase Order Status' },
                category: 'Legacy',
                default: false,
            }),
            new Widget({
                id: 'pallet-so-status',
                name: 'Sales Order Status',
                description: 'Breakdown of sales orders by status - pending, partially fulfilled, and fully fulfilled',
                icon: 'file-invoice',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/so-status'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Sales Order Status' },
                category: 'Legacy',
                default: false,
            }),
            new Widget({
                id: 'pallet-recent-activity',
                name: 'Recent Activity',
                description: 'Latest operational audit trail events - stock adjustments, receipts, fulfillments, and cycle counts',
                icon: 'clock-rotate-left',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/recent-activity'),
                grid_options: pairedPanelGridOptions,
                options: { title: 'Recent Activity' },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'pallet-inventory-summary',
                name: 'Inventory Summary (Legacy)',
                description: 'Legacy grouped inventory summary. Replaced by individual Pallet KPI tiles.',
                icon: 'boxes-stacked',
                component: new ExtensionComponent('@fleetbase/pallet-engine', 'widget/inventory-summary'),
                grid_options: { w: 12, h: 6, minW: 8, minH: 5 },
                options: { title: 'Inventory Summary' },
                category: 'Legacy',
                default: false,
            }),
        ];

        widgetService.registerDashboard('pallet');
        widgetService.registerWidgets('pallet', widgets);
    },
};
