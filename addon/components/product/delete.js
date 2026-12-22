import { tracked } from '@glimmer/tracking';
import ProductEnding from '../../utils/product-ending';

/** Deleting one product: refused with each blocker and its way out, or confirmed by typing its SKU. */
export default class ProductDeleteComponent extends ProductEnding {
    @tracked typed = '';

    get word() {
        return this.product.sku || this.product.name;
    }

    get isSure() {
        return this.typed.trim() === this.word;
    }

    get isBlocked() {
        return this.state?.blockers.length > 0;
    }

    get blockers() {
        const { state, f } = this;
        const places = state.rows
            .slice(0, 3)
            .map((row) => `${row.warehouse ?? '—'} ${f.num(row.on_hand)}`)
            .join(', ');
        const about = {
            stock: () => ({
                name: this.intl.t('pallet.ui.productflows.stock'),
                tone: 'pk-crit',
                detail: this.intl.t('pallet.ui.productflows.count-units-in-rows-rows-places', {
                    count: f.num(state.on_hand),
                    rows: state.rows.length,
                    places: state.rows.length > 3 ? `${places}…` : places,
                }),
                fix: this.intl.t('pallet.ui.productflows.adjust-to-zero'),
                run: this.adjust,
            }),
            lots: () => ({
                name: this.intl.t('pallet.ui.productflows.lots-2'),
                tone: 'pk-warn',
                detail: this.intl.t('pallet.ui.productflows.the-lot-records-still-count-count', { count: f.num(state.lot_units) }),
                fix: this.intl.t('pallet.ui.productflows.recount-the-lots'),
                run: this.recount,
            }),
            reservations: () => ({
                name: this.intl.t('pallet.ui.productflows.reservation'),
                tone: 'pk-warn',
                detail:
                    state.stale_holds.length === state.holds
                        ? this.intl.t('pallet.ui.productflows.count-active-holds-of-units-stale', { count: state.holds, units: f.num(state.held) })
                        : this.intl.t('pallet.ui.productflows.count-active-holds-of-units', { count: state.holds, units: f.num(state.held) }),
                fix: this.intl.t('pallet.ui.productflows.release'),
                run: this.release,
            }),
            kits: (blocker) => ({
                name: this.intl.t('pallet.ui.productflows.kits'),
                tone: 'pk-neu',
                detail: blocker.message,
                fix: this.intl.t('pallet.ui.productflows.view'),
                run: () => this.leaveFor('catalog.products.index.details', blocker.id),
            }),
        };
        const orders = {
            sales: ['sales-orders', this.intl.t('pallet.ui.productflows.sales-orders')],
            purchases: ['purchase-orders', this.intl.t('pallet.ui.productflows.purchase-orders')],
            transfers: ['stock-transfers', this.intl.t('pallet.ui.productflows.transfers')],
        };
        return state.blockers.map((blocker) => {
            const { [blocker.kind]: known } = about;
            const { [blocker.kind]: order } = orders;
            return {
                kind: blocker.kind,
                ...(known
                    ? known(blocker)
                    : {
                          name: order?.[1] ?? f.label(blocker.kind),
                          tone: 'pk-neu',
                          detail: blocker.message,
                          fix: order ? this.intl.t('pallet.ui.productflows.view') : null,
                          run: () => this.viewOrders(blocker.kind),
                      }),
            };
        });
    }

    get keeps() {
        return this.state.movements
            ? this.intl.t('pallet.ui.productflows.count-movements-stay-in-the-ledger', { count: this.state.movements })
            : this.intl.t('pallet.ui.productflows.nothing-to-keep-no-ledger-rows');
    }

    get deletes() {
        return this.product.variant_count
            ? this.intl.t('pallet.ui.productflows.the-product-and-count-variants', { count: this.product.variant_count })
            : this.intl.t('pallet.ui.productflows.the-product-it-has-no-stock');
    }

    /** One row at a time, each through the same preview as any adjustment. */
    adjust = () => {
        const [row] = this.state.rows;
        this.flow.sheet(
            'product/adjust',
            { product: this.product, row, preset: { type: 'correction', quantity: '0' } },
            { width: 640, label: this.intl.t('pallet.ui.productflows.adjust-stock') }
        );
    };

    recount = async () => {
        if (await this.act('recount', () => this.api.post(`products/${this.product.uuid}/recount-lots`))) {
            this.api.changed('lots', 'products');
        }
    };

    release = async () => {
        for (const hold of this.state.active_holds) {
            if (!(await this.act('release', () => this.api.post(`inventory-reservations/${hold.id}/release`)))) {
                return;
            }
        }
        this.api.changed('reservations', 'stock', 'products');
    };

    viewOrders = (kind) => {
        const routes = { sales: 'orders.sales-orders.index', purchases: 'orders.purchase-orders.index', transfers: 'operations.transfers.index' };
        this.leaveFor(routes[kind]);
    };

    leaveFor(...route) {
        this.args.close();
        this.openRoute(...route);
    }

    archiveInstead = () => {
        this.args.close();
        this.flow.dialog('product/archive', { product: this.product }, { width: 640, label: this.intl.t('pallet.ui.productflows.archive-product') });
    };

    delete = async () => {
        this.isGone = true;
        const { product, api, flow } = this;
        const done = await this.act('delete', () => api.delete(`products/${product.uuid}`));
        if (!done) {
            this.isGone = false;
            this.load();
            return;
        }
        const undo = () =>
            api
                .post(`products/${product.uuid}/restore`)
                .then(() => api.changed('products', 'categories'))
                .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' }));
        flow.toast({
            text: this.intl.t('pallet.ui.productflows.deleted-name-it-can-be-restored', { name: product.name }),
            action: { label: this.intl.t('pallet.ui.productflows.undo'), fn: undo },
        });
        // The opener leaves the document first, so nothing on it reads a product that is gone.
        this.args.close('deleted');
        setTimeout(() => api.changed('products', 'categories'), 400);
    };
}
