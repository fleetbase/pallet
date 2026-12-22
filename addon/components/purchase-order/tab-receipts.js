import PkComponent, { tracked } from '../../utils/pk-component';
import { printReceiptLabels } from '../../utils/receipts';

/** The receipts of an order, and each one whole. `@doc`: the document. */
export default class PurchaseOrderTabReceiptsComponent extends PkComponent {
    @tracked body = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders', 'stock'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    load = () => this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/receipts`));

    get receipts() {
        const tones = { draft: ['pk-neu', this.intl.t('pallet.ui.receiving.draft')], reversed: ['pk-crit', this.intl.t('pallet.ui.receiving.reversed')], posted: null };
        return (this.body?.receipts ?? []).map((receipt) => ({
            ...receipt,
            isPosted: receipt.status === 'posted',
            tone: tones[receipt.status]?.[0],
            statusName: tones[receipt.status]?.[1],
        }));
    }

    get posted() {
        return this.receipts.filter((receipt) => receipt.isPosted);
    }

    get canReceive() {
        return this.args.doc.canReceive;
    }

    open = (receipt) =>
        receipt.status === 'draft'
            ? this.args.doc.buying.receive(this.order)
            : this.flow.sheet('purchase-order/receipt', { receipt, order: this.order }, { width: 1060, label: receipt.number });
    print = () => this.act('print', () => printReceiptLabels(this, this.posted));
    receive = () => this.args.doc.receive();
}
