import PkComponent, { tracked } from '../../utils/pk-component';

/** Stops new orders with a supplier, and keeps why. What is already ordered goes on. */
export default class SupplierHoldComponent extends PkComponent {
    @tracked reason = '';

    get supplier() {
        return this.args.args.supplier;
    }

    save = async (event) => {
        event.preventDefault();
        if (await this.act('save', () => this.api.post(`suppliers/${this.supplier.uuid}/status`, { status: 'on_hold', reason: this.reason }))) {
            this.api.changed('suppliers');
            this.flow.toast(this.intl.t('pallet.ui.suppliers.name-is-on-hold', { name: this.supplier.name }));
            this.args.close(true);
        }
    };
}
