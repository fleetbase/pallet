import PkComponent, { tracked } from './pk-component';

/** What archiving and deleting a product share: what it still holds, and what is tied to it. */
export default class ProductEnding extends PkComponent {
    @tracked state = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'reservations', 'products'], () => !this.isGone && this.load());
    }

    get product() {
        return this.args.args.product;
    }

    load() {
        return this.read('state', () => this.api.get(`products/${this.product.uuid}/ending`));
    }

    get staleUnits() {
        return this.state.stale_holds.reduce((sum, hold) => sum + hold.quantity, 0);
    }

    get rowCount() {
        return this.state.rows.length;
    }

    get orderList() {
        const { sales, purchases, transfers } = this.state.orders;
        return [
            sales && this.intl.t('pallet.ui.productflows.count-sales-orders', { count: sales }),
            purchases && this.intl.t('pallet.ui.productflows.count-purchase-orders', { count: purchases }),
            transfers && this.intl.t('pallet.ui.productflows.count-transfers', { count: transfers }),
        ].filter(Boolean);
    }
}
