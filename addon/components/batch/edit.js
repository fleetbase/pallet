import PkComponent, { tracked } from '../../utils/pk-component';
import { toField } from '../../utils/local-time';

/** The dates of a lot and the supplier's own number for it. */
export default class BatchEditComponent extends PkComponent {
    @tracked draft = { expiry: toField(this.record.expires, false), made: toField(this.record.made, false), supplier: this.record.supplier_lot ?? '' };

    get record() {
        return this.args.args.record;
    }

    get units() {
        return this.f.num(this.record.on_hand);
    }

    save = async (event) => {
        event.preventDefault();
        const { expiry, made, supplier } = this.draft;
        const record = await this.act('save', () =>
            this.api.put(`lots/${this.record.public_id}`, { expiry_date_at: expiry || null, manufacture_date_at: made || null, supplier_lot: supplier || null })
        );
        if (record) {
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.number-saved', { number: record.number }) });
            this.args.close(record);
        }
    };
}
