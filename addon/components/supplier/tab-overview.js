import PkComponent from '../../utils/pk-component';
import { countryName } from '../../utils/supplier';

/** What was agreed with a supplier, where it is, what is owed and who to call. */
export default class SupplierTabOverviewComponent extends PkComponent {
    get record() {
        return this.args.doc.record;
    }

    get terms() {
        const { terms, currency, company_over_receipt } = this.record;
        const { f } = this;
        const none = this.intl.t('pallet.ui.suppliers.not-set');
        const row = (label, value, missing = none) => ({ label, value: value ?? missing, isMissing: value === null || value === undefined });
        return [
            row(this.intl.t('pallet.ui.suppliers.currency'), currency),
            row(this.intl.t('pallet.ui.suppliers.payment'), terms.payment_terms),
            row(this.intl.t('pallet.ui.suppliers.incoterms'), terms.incoterms),
            row(this.intl.t('pallet.ui.suppliers.lead-time'), terms.lead_time_days === undefined ? null : this.intl.t('pallet.ui.suppliers.days-days', { days: terms.lead_time_days })),
            row(this.intl.t('pallet.ui.suppliers.minimum-order'), terms.min_order ? f.money(terms.min_order, currency) : null, this.intl.t('pallet.ui.suppliers.none')),
            row(this.intl.t('pallet.ui.suppliers.free-freight-over'), terms.free_freight ? f.money(terms.free_freight, currency) : null, this.intl.t('pallet.ui.suppliers.none')),
            row(this.intl.t('pallet.ui.suppliers.default-tax'), terms.tax, this.intl.t('pallet.ui.suppliers.none')),
            row(
                this.intl.t('pallet.ui.suppliers.over-receipt'),
                terms.over_receipt === undefined ? this.intl.t('pallet.ui.suppliers.percent-company-default', { percent: f.num(company_over_receipt) }) : `${f.num(terms.over_receipt)}%`
            ),
        ];
    }

    get rules() {
        const { terms } = this.record;
        return [terms.qc_first && this.intl.t('pallet.ui.suppliers.first-3-deliveries-are-checked'), terms.must_confirm && this.intl.t('pallet.ui.suppliers.has-to-confirm-every-po')].filter(
            Boolean
        );
    }

    get billing() {
        const { billing, address } = this.record;
        return billing === 'same' ? address?.text : billing?.text;
    }

    get country() {
        return countryName(this.record.country);
    }

    get books() {
        return this.record.payables.books;
    }

    get credits() {
        return this.args.doc.sourcing.amounts(this.record.payables.credits, null);
    }

    changeAddress = () => this.flow.dialog('supplier/address', { supplier: this.record }, { width: 620 });
    openBooks = () => window.open(this.books.url, '_self');
}
