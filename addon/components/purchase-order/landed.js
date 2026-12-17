import PkComponent, { tracked } from '../../utils/pk-component';
import { costName, splitName } from '../../utils/receipts';

const TYPES = ['freight', 'duty', 'insurance', 'handling', 'brokerage', 'other'];
const SPLITS = ['value', 'quantity', 'weight', 'volume', 'manual'];

/** Spreads freight, duty and other bills over what an order brought in. `@args`: `order`. */
export default class PurchaseOrderLandedComponent extends PkComponent {
    @tracked plan = null;
    @tracked costs = [];
    @tracked current = 0;
    @tracked taxes = [];
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.costs.some((cost) => cost.amount)
                ? {
                      title: this.intl.t('pallet.ui.receiving.leave-without-posting'),
                      body: this.intl.t('pallet.ui.receiving.the-costs-entered-here-are-not'),
                      accept: this.intl.t('pallet.ui.receiving.leave'),
                      cancel: this.intl.t('pallet.ui.receiving.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    willDestroy() {
        super.willDestroy(...arguments);
        clearTimeout(this.#timer);
    }

    get order() {
        return this.args.args.order;
    }

    get currency() {
        return this.plan?.currency ?? this.f.homeCurrency();
    }

    types = TYPES.map((id) => ({ id, name: costName.call(this, id) }));
    splits = SPLITS.map((id) => ({ id, name: splitName.call(this, id) }));

    blank = (type, by) => ({ type, supplier: null, billed_by: '', invoice: '', typed: '', amount: 0, tax: '', allocate_by: by, shares: {} });

    start = async () => {
        const plan = await this.read('plan', () => this.api.post(`purchase-orders/${this.order.uuid}/costs/preview`, { costs: [] }));
        if (plan && !this.isDestroying) {
            this.taxes = plan.taxes;
            this.costs = [this.blank('freight', plan.default_by)];
        }
    };

    get payload() {
        return this.costs.map(({ type, supplier, billed_by, invoice, amount, tax, allocate_by, shares }) => {
            const named = this.taxes.find((one) => one.name === tax);
            return {
                type,
                billed_by: supplier?.name ?? billed_by,
                billed_by_uuid: supplier?.uuid ?? null,
                invoice,
                amount,
                tax_name: named?.name ?? null,
                tax_rate: named?.rate ?? 0,
                allocate_by,
                shares,
            };
        });
    }

    look = () => {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.read('plan', () => this.api.post(`purchase-orders/${this.order.uuid}/costs/preview`, { costs: this.payload })), 250);
    };

    change(index, more) {
        this.costs = this.costs.map((cost, at) => (at === index ? { ...cost, ...more } : cost));
        this.current = index;
        this.error = null;
        this.look();
    }

    setText = (index, key, event) => this.change(index, { [key]: event.target.value });
    setAmount = (index, event) => this.change(index, { typed: event.target.value, amount: Math.round(this.f.toMinor(event.target.value, this.currency) || 0) });
    setBiller = (index, supplier) => this.change(index, { supplier, billed_by: supplier?.name ?? '' });
    nameBiller = (index, name) => this.change(index, { supplier: null, billed_by: name });
    billerOf = (cost) => cost.supplier ?? (cost.billed_by ? { name: cost.billed_by } : null);
    setSplit = (by) => this.change(this.current, { allocate_by: by });

    setShare = (line, event) => {
        const { shares } = this.active;
        this.change(this.current, { shares: { ...shares, [line.item]: Math.round(this.f.toMinor(event.target.value, this.currency) || 0) } });
    };

    add = () => {
        const used = this.costs.map((cost) => cost.type);
        this.costs = [...this.costs, this.blank(TYPES.find((type) => !used.includes(type)) ?? 'other', 'value')];
        this.current = this.costs.length - 1;
        this.look();
    };

    drop = (index) => {
        this.costs = this.costs.filter((cost, at) => at !== index);
        this.current = Math.max(0, Math.min(this.current, this.costs.length - 1));
        this.look();
    };

    choose = (index) => (this.current = index);

    get active() {
        return this.costs[this.current] ?? null;
    }

    get activeName() {
        return this.active ? costName.call(this, this.active.type).toLowerCase() : '';
    }

    get rows() {
        return this.costs.map((cost, index) => {
            const on = Object.entries(cost.shares)
                .filter(([, amount]) => amount > 0)
                .map(([item]) => this.plan?.lines.find((line) => line.item === item)?.name);
            return {
                ...cost,
                index,
                isCurrent: index === this.current,
                linesName:
                    cost.allocate_by === 'manual' ? on.filter(Boolean).join(', ') || this.intl.t('pallet.ui.receiving.amounts-by-hand') : this.intl.t('pallet.ui.receiving.all-received'),
            };
        });
    }

    get lines() {
        const { costs, currency } = this;
        return (this.plan?.lines ?? []).map((line) => ({
            ...line,
            byCost: costs.map((cost, index) => (line.parts[index] ? this.f.money(line.parts[index], currency) : '—')),
            typed: this.active?.shares[line.item] ? this.f.toMajor(this.active.shares[line.item], currency) : '',
        }));
    }

    get columns() {
        return this.costs.map((cost) => costName.call(this, cost.type));
    }

    get isManual() {
        return this.active?.allocate_by === 'manual';
    }

    get measures() {
        const { no_weight: weight = 0, no_volume: volume = 0 } = this.plan ?? {};
        const count = Math.max(weight, volume);
        return count ? this.intl.t('pallet.ui.receiving.weight-and-volume-need-product-measurements', { count }) : null;
    }

    get used() {
        return (this.plan?.lines ?? [])
            .filter((line) => line.used > 0)
            .map((line) => `${this.f.num(line.used)} × ${line.name}`)
            .join(', ');
    }

    /** What the server says is wrong, once there is something to say it about. */
    get problems() {
        return this.costs.some((cost) => cost.amount) ? (this.plan?.problems ?? []) : [];
    }

    get isReady() {
        return this.costs.length > 0 && this.costs.every((cost) => cost.amount > 0) && !this.plan?.problems.length && this.plan?.total > 0;
    }

    post = async () => {
        const answer = await this.act('post', () => this.api.post(`purchase-orders/${this.order.uuid}/costs`, { costs: this.payload }));
        if (answer) {
            this.costs = [];
            this.api.changed('purchase-orders', 'stock', 'products');
            this.flow.toast(this.intl.t('pallet.ui.receiving.landed-costs-posted-count-products-revalued', { count: answer.products }));
            this.args.close(answer);
        }
    };
}
