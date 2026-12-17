import PkComponent, { tracked } from '../../utils/pk-component';
import Selling from '../../utils/selling';
import { fromCents, toCents } from '../../utils/purchasing';

/** What is agreed with a customer: prices, credit and how fresh its goods have to be. Closes with the customer. */
export default class SalesOrderTermsComponent extends PkComponent {
    selling = new Selling(this);

    get customer() {
        return this.args.args.customer;
    }

    @tracked draft = {
        price_list: this.customer.terms?.price_list ?? '',
        credit_limit: fromCents(this.customer.terms?.credit_limit),
        min_shelf_days: this.customer.terms?.min_shelf_days ?? '',
        allow_partial: this.customer.terms?.allow_partial ?? true,
        delivery_method: this.customer.terms?.delivery_method ?? '',
    };

    get methods() {
        return ['own_fleet', 'carrier', 'pickup'].map((id) => ({ id, name: this.selling.methodName(id) }));
    }

    get symbol() {
        return this.f.symbol(this.args.args.currency);
    }

    flip = () => this.put('draft', 'allow_partial', !this.draft.allow_partial);

    save = async (event) => {
        event.preventDefault();
        const { draft } = this;
        const customer = await this.act('save', () =>
            this.api.put(`sales-orders/customers/${this.customer.uuid}/terms`, {
                ...draft,
                credit_limit: toCents(draft.credit_limit),
                min_shelf_days: draft.min_shelf_days === '' ? null : Number(draft.min_shelf_days),
            })
        );
        customer && this.args.close(customer);
    };
}
