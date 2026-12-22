import PkComponent, { tracked } from '../../utils/pk-component';

/** Who to speak to about this order: gets its emails. Closes with the contact. */
export default class SalesOrderContactComponent extends PkComponent {
    @tracked draft = { name: '', email: '', phone: '', role: '', ...(this.args.args.contact ?? {}) };

    save = (event) => {
        event.preventDefault();
        if (!this.draft.name?.trim() && !this.draft.email?.trim()) {
            this.error = this.intl.t('pallet.ui.selling.write-a-name-or-an-email');
            return;
        }
        this.args.close({ ...this.draft, name: this.draft.name?.trim() ?? '' });
    };
}
