import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/** Who would be asked about an order like this, by the rules as they stand in the form. `@args`: `rules`, `body` of the settings. */
export default class PurchaseOrderTestTotalComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked draft = { total: null, currency: this.f.homeCurrency(), warehouse_uuid: this.args.args.body.warehouses[0]?.uuid ?? '', supplier_uuid: '', is_first: false };
    @tracked answer = null;

    get body() {
        return this.args.args.body;
    }

    /** The company’s own currency, and the ones with a rate that was saved. */
    get currencies() {
        const { currency } = this.draft;
        return [...new Set([this.f.homeCurrency(), ...(this.body.settings.approval.rates ?? []).map((rate) => rate.currency)])].map((code) => ({ code, isOn: code === currency }));
    }

    change = (key, event) => {
        this.draft = { ...this.draft, [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value };
        this.answer = null;
    };

    setTotal = (amount) => {
        this.draft = { ...this.draft, total: amount };
        this.answer = null;
    };

    get isReady() {
        return this.draft.total > 0;
    }

    test = (event) => {
        event.preventDefault();
        const { draft } = this;
        this.loadError = null;
        return this.read('answer', () => this.api.post('purchase-orders/settings/test', { ...draft, rules: this.args.args.rules }));
    };

    get steps() {
        return this.answer.steps.map((step) => ({
            ...step,
            why: this.buying.ruleName(step.rule),
            who: step.people.map((person) => person.name).join(', ') || '—',
        }));
    }
}
