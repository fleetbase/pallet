import PkComponent, { tracked } from '../../utils/pk-component';

/** Products deleted in the last 30 days, each of which can still come back. */
export default class ProductDeletedComponent extends PkComponent {
    @tracked rows = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    load() {
        return this.read('rows', async () => (await this.api.get('products/deleted')).products);
    }

    restore = async (row) => {
        if (await this.act('restore', () => this.api.post(`products/${row.id}/restore`))) {
            this.api.changed('products', 'categories');
            this.flow.toast({ text: this.intl.t('pallet.ui.productflows.name-is-back-in-the-catalog', { name: row.name }) });
            this.load();
        }
    };
}
