import { inject as service } from '@ember/service';
import PkComponent, { tracked } from '../../utils/pk-component';
import SupplierForm from '../../utils/supplier-form';

/** Where a supplier is: where goods are picked up and returned to, and where its bills come from. */
export default class SupplierAddressComponent extends PkComponent {
    @service fetch;

    @tracked isSame = this.supplier.billing === 'same' || !this.supplier.billing;

    place = new SupplierForm(this, this.supplier);
    billing = new SupplierForm(this, { ...this.supplier, address: typeof this.supplier.billing === 'object' ? this.supplier.billing : null });

    get supplier() {
        return this.args.args.supplier;
    }

    flipSame = () => {
        this.isSame = !this.isSame;
    };

    save = async (event) => {
        event.preventDefault();
        this.place.settle();
        this.billing.settle();
        const of = (form) => form.payload.address ?? null;
        const supplier = { billing_same: this.isSame, country: this.place.draft.country };
        const [address, billing] = [of(this.place), of(this.billing)];
        if (address) {
            supplier.address = address;
        }
        if (billing && !this.isSame) {
            supplier.billing = billing;
        }
        if (await this.act('save', () => this.api.put(`suppliers/${this.supplier.uuid}/document`, { supplier }))) {
            this.api.changed('suppliers');
            this.args.close(true);
        }
    };
}
