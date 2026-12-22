import PkComponent, { tracked } from '../../utils/pk-component';

/** Gives a pick list to somebody. `{ list }` */
export default class WarehouseAssignComponent extends PkComponent {
    @tracked person = null;

    save = async () => {
        const { list } = this.args.args;
        if (await this.act('save', () => this.api.post(`pick-lists/${list.public_id}/assign`, { assigned_to_uuid: this.person.uuid }))) {
            this.args.close(true);
            this.api.changed('picks', 'warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.number-is-with-name', { number: list.number, name: this.person.name }));
        }
    };

    emailOf = (person) => person.email;
}
