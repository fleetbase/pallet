import PkComponent, { tracked } from '../../utils/pk-component';
import { transfer } from '../../utils/pk-open';

/** Deletes a warehouse that nothing uses any more; says what still does when something does. */
export default class WarehouseDeleteComponent extends PkComponent {
    @tracked links = null;

    constructor() {
        super(...arguments);
        this.read('links', () => this.api.get(`warehouses/${this.args.args.warehouse.public_id}/links`));
    }

    get rows() {
        const { links } = this;
        return [
            { what: this.intl.t('pallet.ui.warehouses.units-held-here'), count: links.units, blocks: true },
            { what: this.intl.t('pallet.ui.warehouses.open-purchase-orders'), count: links.purchases, blocks: true },
            { what: this.intl.t('pallet.ui.warehouses.open-sales-orders'), count: links.sales, blocks: true },
            { what: this.intl.t('pallet.ui.warehouses.open-transfers'), count: links.transfers_in + links.transfers_out, blocks: true },
            { what: this.intl.t('pallet.ui.warehouses.open-pick-lists'), count: links.pick_lists, blocks: true },
            { what: this.intl.t('pallet.ui.warehouses.open-counts'), count: links.counts },
            ...(links.facts ?? []).map(({ name, text }) => ({ what: name, count: text })),
        ].filter((row) => row.count);
    }

    transfer = () => {
        this.args.cancel();
        transfer(this.flow, { from: this.args.args.warehouse });
    };

    save = async () => {
        const { warehouse } = this.args.args;
        if (await this.act('delete', () => this.api.delete(`warehouses/${warehouse.uuid}`))) {
            this.args.close(true);
            this.api.changed('warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehouses.name-was-deleted', { name: warehouse.name }));
        }
    };
}
