import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/** What editing an order the supplier already has means, before it starts. `@args`: `order`. */
export default class PurchaseOrderStartRevisionComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked body = null;

    constructor() {
        super(...arguments);
        this.read('body', () => this.api.get(`purchase-orders/${this.args.args.order.uuid}/document`));
    }

    get order() {
        return this.body;
    }

    get sub() {
        const { f, order } = this;
        const words = { number: order.number, supplier: order.supplier?.name ?? '—', date: f.date(order.sent_at), reference: order.supplier_reference };
        if (!order.sent_at) {
            return this.intl.t('pallet.ui.purchasing.number-is-with-supplier', words);
        }
        return order.confirmed_at && order.supplier_reference
            ? this.intl.t('pallet.ui.purchasing.number-was-sent-to-supplier-on', words)
            : this.intl.t('pallet.ui.purchasing.number-was-sent-to-supplier-on-2', words);
    }

    get notes() {
        const { order } = this;
        const now = Math.max(1, order.revision);
        const { received } = order.units;
        return [
            { icon: 'layers', text: this.intl.t('pallet.ui.purchasing.saving-makes-revision-next-revision-now', { next: now + 1, now }) },
            received > 0 && { icon: 'inbox', text: this.intl.t('pallet.ui.purchasing.count-units-are-already-received-a', { count: received }) },
            order.has_rules && { icon: 'shield', text: this.intl.t('pallet.ui.purchasing.raising-the-total-by-more-than', { percent: order.again_over ?? 5 }) },
            { icon: 'send', text: this.intl.t('pallet.ui.purchasing.you-will-be-asked-to-re', { now }) },
        ].filter(Boolean);
    }

    get next() {
        return Math.max(1, this.order?.revision ?? 1) + 1;
    }

    start = () => {
        const { order } = this;
        this.args.close(true);
        this.buying.sheet('revise', { order }, { label: this.intl.t('pallet.ui.purchasing.edit-number', { number: order.number }) });
    };
}
