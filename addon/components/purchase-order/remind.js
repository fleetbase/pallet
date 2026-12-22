import PkComponent, { tracked } from '../../utils/pk-component';

/** Asks suppliers where their orders are. One order can be reworded; several each get the usual words. `@args`: `orders`. */
export default class PurchaseOrderRemindComponent extends PkComponent {
    @tracked body = null;
    @tracked draft = null;

    constructor() {
        super(...arguments);
        this.isOne && this.load();
    }

    get orders() {
        return this.args.args.orders;
    }

    get order() {
        return this.orders[0];
    }

    get isOne() {
        return this.orders.length === 1;
    }

    get sub() {
        return this.isOne ? `${this.order.number} · ${this.order.supplier?.name ?? '—'}` : this.intl.t('pallet.ui.purchasing.count-orders-one-email-each', { count: this.orders.length });
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/email`));
        if (body?.reminder && !this.isDestroying) {
            const { to, subject, message } = body.reminder;
            this.draft = { to: [to].flat().filter(Boolean), subject, message };
        }
    };

    setTo = (list) => this.put('draft', 'to', list);

    get isBlocked() {
        return this.isOne && (!this.draft || !this.draft.to.length);
    }

    send = async (event) => {
        event.preventDefault();
        const answer = await this.act('send', () => this.api.post('purchase-orders/remind', { ids: this.orders.map((order) => order.uuid), ...(this.isOne ? this.draft : {}) }));
        if (!answer) {
            return;
        }
        this.api.changed('purchase-orders');
        this.flow.toast(
            answer.failed.length
                ? { text: this.intl.t('pallet.ui.purchasing.sent-reminded-not-sent-why', { sent: answer.sent.length, why: answer.failed.join(' ') }), tone: 'crit' }
                : this.intl.t('pallet.ui.purchasing.reminder-sent-for-numbers', { numbers: answer.sent.join(', ') })
        );
        this.args.close(true);
    };
}
