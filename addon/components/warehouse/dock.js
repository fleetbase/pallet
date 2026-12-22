import PkComponent, { tracked } from '../../utils/pk-component';

/** A dock: what it is called, which way trucks go through it and how much it takes. */
export default class WarehouseDockComponent extends PkComponent {
    @tracked draft = { number: '', direction: 'inbound', type: 'leveller', pallets: null, status: 'available', note: '', ...this.args.args.dock };

    get isNew() {
        return !this.args.args.dock;
    }

    get directions() {
        return [
            { id: 'inbound', label: this.intl.t('pallet.ui.warehousedoc.inbound') },
            { id: 'outbound', label: this.intl.t('pallet.ui.warehousedoc.outbound') },
            { id: 'both', label: this.intl.t('pallet.ui.warehousedoc.both') },
        ];
    }

    get types() {
        return [
            { id: 'leveller', label: this.intl.t('pallet.ui.warehousedoc.dock-leveller') },
            { id: 'ground', label: this.intl.t('pallet.ui.warehousedoc.ground-level') },
            { id: 'ramp', label: this.intl.t('pallet.ui.warehousedoc.ramp') },
            { id: 'container', label: this.intl.t('pallet.ui.warehousedoc.container-door') },
        ];
    }

    get isOut() {
        return ['maintenance', 'closed'].includes(this.draft.status);
    }

    setOut = (event) => this.put('draft', 'status', event.target.checked ? 'maintenance' : 'available');

    save = async () => {
        const { warehouse, dock } = this.args.args;
        const { number, direction, type, pallets, status, note } = this.draft;
        const path = `warehouses/${warehouse.uuid}/docks`;
        const values = { number, direction, type, pallets, status, note: this.isOut ? note : '' };
        if (await this.act('save', () => (dock ? this.api.patch(`${path}/${dock.uuid}`, values) : this.api.post(path, values)))) {
            this.args.close(true);
            this.api.changed('docks', 'warehouses');
            this.flow.toast(dock ? this.intl.t('pallet.ui.warehousedoc.dock-saved', { dock: number }) : this.intl.t('pallet.ui.warehousedoc.dock-added', { dock: number }));
        }
    };
}
