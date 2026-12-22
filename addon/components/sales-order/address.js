import PkComponent, { tracked } from '../../utils/pk-component';

/** An address written on the order itself; it is not added to the customer. Closes with the address. */
export default class SalesOrderAddressComponent extends PkComponent {
    @tracked draft = { name: '', line: '', line2: '', city: '', postcode: '', country: '', ...(this.args.args.address ?? {}), uuid: undefined };

    save = (event) => {
        event.preventDefault();
        if (!this.draft.line.trim()) {
            this.error = this.intl.t('pallet.ui.selling.write-the-street-first');
            return;
        }
        this.args.close(this.draft);
    };
}
