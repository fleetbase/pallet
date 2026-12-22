import buildRoutes from 'ember-engines/routes';

export default buildRoutes(function () {
    this.route('home', { path: '/' });
    this.route('catalog', function () {
        this.route('products', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('index', { path: '/' });
                });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
        this.route('suppliers', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
    });
    this.route('facilities', function () {
        this.route('warehouses', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('layout');
                });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
        this.route('locations', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('new-zone', { path: '/zone/new' });
                this.route('zone', { path: '/zone/:public_id' });
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('index', { path: '/' });
                });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
        this.route('zones', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('index', { path: '/' });
                });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
    });
    this.route('inventory', function () {
        this.route('low-stock');
        this.route('expired-stock');
        this.route('batches');
        // lots held until somebody decides what becomes of them
        this.route('quality', { path: '/batches/quality' });
        this.route('adjustments');
        this.route('adjustment-settings', { path: '/adjustments/rules' });
        this.route('movements');
        this.route('reconcile', { path: '/movements/reconcile' });
        this.route('put-away');
        this.route('kits');
        this.route('index', { path: '/' }, function () {
            this.route('new');
            this.route('new-stock-adjustment');
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
            this.route('edit', { path: '/edit/:public_id' });
        });
    });
    this.route('orders', function () {
        this.route('returns');
        // The list stays drawn under an order, a new one and an edited one (see routes/orders/sales-orders).
        this.route('sales-orders', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/edit/:public_id' });
            });
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
        });
        // The list stays drawn under an order, a new one and an edited one (see routes/orders/purchase-orders).
        this.route('purchase-orders', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/edit/:public_id' });
            });
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
        });
        this.route('purchasing');
    });
    this.route('operations', function () {
        /*
         * Same shape as the order documents: `index` holds the list at path '/', and
         * `details` is a SIBLING rather than a child, because the list template ends
         * with the table and a child route would render underneath the whole thing.
         */
        this.route('transfers', function () {
            this.route('index', { path: '/' });
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
        });
        this.route('cycle-counts', function () {
            this.route('index', { path: '/' });
            // before the count itself, whose path would take the word for an id
            this.route('variance');
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
            /*
             * The count sheet is a sibling of `details`, not a child of it: it is its own
             * full-width working screen, and as a child it would render inside the
             * document's header and panel wrapper.
             */
            this.route('count', { path: '/:public_id/count' });
        });
        this.route('pick-lists', function () {
            this.route('index', { path: '/' });
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
            // beside the document, like the count: a screen of its own
            this.route('pick', { path: '/:public_id/pick' });
        });
        this.route('waves', function () {
            this.route('index', { path: '/' });
            this.route('details', { path: '/:public_id' }, function () {
                this.route('index', { path: '/' });
            });
        });
        this.route('packing');
        this.route('pack', { path: '/packing/:public_id' });
        this.route('reservations');
    });
    this.route('analytics', function () {
        this.route('audits', function () {
            this.route('index', { path: '/' }, function () {
                this.route('details', { path: '/:public_id' });
            });
        });
        this.route('reports', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('result');
                });
                this.route('edit', { path: '/edit/:public_id' });
            });
        });
    });
    // Pallet's settings: each page is a route, so the dock's settings rail marks the open one (see utils/pallet-settings-route).
    this.route('settings', function () {
        [
            'general',
            'numbering',
            'notifications',
            'warehouses',
            'reservations',
            'counts',
            'adjustments',
            'reorder',
            'catalog',
            'labels',
            'scanner',
            'purchasing',
            'receiving',
            'sales',
            'fulfilment',
            'carriers',
            'extensions',
        ].forEach((page) => this.route(page));
    });
    // A page another extension adds to Pallet's menu. Last: every page above keeps its own path.
    this.route('virtual', { path: '/:section/:slug' });
});
