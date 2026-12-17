import { inject as service } from '@ember/service';
import PkComponent from '../../utils/pk-component';
import SupplierForm from '../../utils/supplier-form';

/** A new supplier on one sheet: who it is, where orders go, its terms and how its first deliveries are received. */
export default class SupplierCreateComponent extends PkComponent {
    @service fetch;

    form = new SupplierForm(this);

    constructor() {
        super(...arguments);
        const { name } = this.args.args ?? {};
        if (name) {
            Promise.resolve().then(() => this.form.put('name', name));
        }
        this.args.guard?.(() =>
            this.form.changed.length
                ? {
                      title: this.intl.t('pallet.ui.suppliers.leave-without-saving'),
                      body: this.intl.t('pallet.ui.suppliers.the-supplier-is-not-created-yet'),
                      accept: this.intl.t('pallet.ui.suppliers.leave'),
                      danger: true,
                  }
                : null
        );
    }

    get statusTone() {
        return this.form.sourcing.statusTone(this.form.draft.status);
    }

    get statusName() {
        return this.form.sourcing.statusName(this.form.draft.status);
    }

    submit = async (event) => {
        event?.preventDefault();
        const { name } = this.form.draft;
        const supplier = await this.form.save();
        if (supplier) {
            this.flow.toast(this.intl.t('pallet.ui.suppliers.name-created', { name: name.trim() }));
            this.args.close({ went: true, supplier });
            this.openRoute('catalog.suppliers.index.details', supplier.public_id);
        }
    };

    onKey = (event) => {
        if ((event.metaKey || event.ctrlKey) && (event.key === 's' || event.key === 'Enter')) {
            this.submit(event);
        }
    };
}
