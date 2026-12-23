import PkComponent from '../../utils/pk-component';

/** The fields of a supplier while its document is edited. What is typed lives in `@form`, so the document's save bar can read it. */
export default class SupplierFormComponent extends PkComponent {
    get form() {
        return this.args.form;
    }

    get record() {
        return this.args.form.record;
    }

    get preferredText() {
        return this.intl.t('pallet.ui.suppliers.count-products', { count: this.form.draft.preferred.length });
    }

    hold = () => this.args.doc.sourcing.hold(this.record);

    archive = () => this.args.doc.sourcing.archive(this.record);
}
