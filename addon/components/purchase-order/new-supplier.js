import PkComponent, { tracked } from '../../utils/pk-component';

/** A supplier with just enough to order from: the rest is filled in on its own page. Closes with the supplier. */
export default class PurchaseOrderNewSupplierComponent extends PkComponent {
    @tracked draft = { name: this.args.args.name ?? '', email: '', currency: '', payment_terms: '', lead: '' };

    save = async (event) => {
        event.preventDefault();
        const { draft } = this;
        const terms = Object.fromEntries(
            Object.entries({
                currency: draft.currency.trim().toUpperCase(),
                payment_terms: draft.payment_terms.trim(),
                lead_time_days: draft.lead === '' ? null : Number(draft.lead),
            }).filter(([, value]) => value)
        );
        const supplier = await this.act('save', async () => {
            const body = await this.api.post('suppliers', { supplier: { name: draft.name.trim(), email: draft.email.trim() || null, meta: { terms } } });
            const [row] = await this.api.get('purchase-orders/suppliers', { uuid: (body.supplier ?? body).uuid });
            return row;
        });
        if (supplier) {
            this.api.changed('suppliers');
            this.args.close(supplier);
        }
    };
}
