import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/**
 * Sends a draft to whoever has to agree to it, or approves it at once when no rule asks for anybody. `@args`: `order`,
 * with `warnings` from the form it was written in. Closes with what came of it.
 */
export default class PurchaseOrderSubmitComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked body = null;
    @tracked draft = { approver_uuid: '', message: '' };

    constructor() {
        super(...arguments);
        this.load();
    }

    get order() {
        return this.args.args.order;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/submission`));
        if (body && !this.isDestroying) {
            this.put('draft', 'approver_uuid', body.steps[0]?.people[0]?.uuid ?? '');
        }
    };

    get steps() {
        return this.body?.steps ?? [];
    }

    get first() {
        return this.steps[0];
    }

    get approver() {
        return this.first?.people.find((person) => person.uuid === this.draft.approver_uuid) ?? null;
    }

    setApprover = (person) => this.put('draft', 'approver_uuid', person?.uuid ?? '');

    get total() {
        const { totals, currency, total } = this.order;
        return this.f.money(totals?.total ?? total, currency);
    }

    get sub() {
        return `${this.order.number} · ${this.total}`;
    }

    get rule() {
        const rules = [...new Set(this.steps.map((step) => step.rule))];
        return rules.map((rule) => this.buying.ruleName(rule, true)).join(' · ');
    }

    get approverHint() {
        return this.intl.t('pallet.ui.purchasing.count-people-have-permission-to-approve', { count: this.first?.people.length ?? 0 });
    }

    get checks() {
        const { problems = [], low = [], soon } = this.body ?? {};
        return [
            ...problems.map((text) => ({ text, tone: 'pk-t-crit', icon: 'x' })),
            ...(problems.length ? [] : [{ text: this.intl.t('pallet.ui.purchasing.every-line-has-a-unit-cost'), tone: 'pk-t-ok', icon: 'check' }]),
            ...[
                soon && this.intl.t('pallet.ui.purchasing.expected-date-is-sooner-than-the', { date: this.f.date(soon.expected_at), days: soon.days }),
                ...low.map((line) =>
                    this.intl.t('pallet.ui.purchasing.name-quantity-is-below-the-moq', { name: line.name, quantity: this.f.num(line.quantity), minimum: this.f.num(line.minimum) })
                ),
            ]
                .filter(Boolean)
                .map((text) => ({ text, tone: 'pk-t-warn', icon: 'warning' })),
        ];
    }

    /** It has to be approved, and nobody may. */
    get isLonely() {
        return this.steps.length > 0 && !this.first.people.length;
    }

    openSettings = () => {
        this.args.close(null);
        this.openRoute('orders.purchasing');
    };

    get isBlocked() {
        return !this.body || this.body.problems.length > 0 || (this.steps.length > 0 && !this.approver);
    }

    get button() {
        if (!this.body) {
            return this.intl.t('pallet.ui.purchasing.submit');
        }
        return this.steps.length
            ? this.intl.t('pallet.ui.purchasing.submit-to-name', { name: this.approver?.name ?? '—' })
            : this.intl.t('pallet.ui.purchasing.approve-and-send');
    }

    editFirst = () => {
        this.args.close(null);
        this.flow.entries.some((entry) => entry.component === 'purchase-order/create') || this.buying.edit(this.order);
    };

    submit = async (event) => {
        event.preventDefault();
        const { order, approver } = this;
        const answer = await this.act('submit', () => this.api.post(`purchase-orders/${order.uuid}/submit`, this.draft));
        if (!answer) {
            return;
        }
        this.api.changed('purchase-orders', 'stock');
        if (answer.status === 'approved') {
            this.flow.toast(this.intl.t('pallet.ui.purchasing.number-approved-no-rule-asks-for', { number: order.number }));
        } else {
            this.flow.toast({
                text: this.intl.t('pallet.ui.purchasing.number-sent-to-name-for-approval', { number: order.number, name: approver?.name ?? '' }),
                action: { label: this.intl.t('pallet.ui.purchasing.undo'), fn: () => this.buying.withdraw({ ...order, ...answer }) },
            });
        }
        this.args.close(answer);
    };
}
