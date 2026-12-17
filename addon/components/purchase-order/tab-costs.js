import PkComponent, { tracked } from '../../utils/pk-component';
import { costName, splitName } from '../../utils/receipts';

/** What an order came to once it was here: the goods, the bills for bringing them in, and what each did to costs. */
export default class PurchaseOrderTabCostsComponent extends PkComponent {
    @tracked body = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders', 'stock'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    load = () => this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/costs`));

    get types() {
        return this.body.types.map((type) => costName.call(this, type)).join(', ');
    }

    get costs() {
        return this.body.costs.map((cost) => ({
            ...cost,
            typeName: costName.call(this, cost.type),
            byName: [splitName.call(this, cost.allocate_by), cost.on.join(', ')].filter(Boolean).join(' · '),
            isPosted: cost.status === 'posted',
        }));
    }

    get history() {
        return this.body.history.map((row) => ({
            ...row,
            isLanded: row.type === 'landed',
            source: row.type === 'landed' ? this.intl.t('pallet.ui.receiving.landed-costs', { costs: row.label }) : row.label,
            unit:
                row.unit_cost === null
                    ? '—'
                    : row.type === 'landed' && row.unit_cost > 0
                      ? `+${this.f.money(row.unit_cost, this.body.currency)}`
                      : this.f.money(row.unit_cost, this.body.currency),
        }));
    }

    add = () => this.flow.sheet('purchase-order/landed', { order: this.order }, { width: 1180, label: this.intl.t('pallet.ui.receiving.landed-costs-2') });

    reverse = async (cost) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.receiving.reverse-name', { name: cost.typeName }),
            body: this.intl.t('pallet.ui.receiving.amount-comes-off-the-cost-of', { amount: this.f.money(cost.amount, this.body.currency) }),
            accept: this.intl.t('pallet.ui.receiving.reverse'),
            danger: true,
        });
        if (isSure && (await this.act('reverse', () => this.api.post(`landed-costs/${cost.uuid}/reverse`)))) {
            this.api.changed('purchase-orders', 'stock', 'products');
            this.flow.toast(this.intl.t('pallet.ui.receiving.name-reversed', { name: cost.typeName }));
        }
    };
}
