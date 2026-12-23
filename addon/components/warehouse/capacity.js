import PkComponent, { tracked } from '../../utils/pk-component';

/** How much a warehouse holds: a number typed in, or whatever its locations add up to. */
export default class WarehouseCapacityComponent extends PkComponent {
    @tracked draft = { from: this.args.args.warehouse.capacity_from, capacity: this.args.args.warehouse.capacity || null };

    save = async () => {
        const { warehouse } = this.args.args;
        const { from, capacity } = this.draft;
        if (await this.act('save', () => this.api.put(`warehouses/${warehouse.public_id}/form`, { capacity_from: from, ...(from === 'set' ? { capacity: capacity ?? 0 } : {}) }))) {
            this.args.close(true);
            this.api.changed('warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.capacity-saved'));
        }
    };
}
