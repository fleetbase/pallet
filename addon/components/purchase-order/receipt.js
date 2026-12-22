import PkComponent, { tracked } from '../../utils/pk-component';
import { printReceiptLabels } from '../../utils/receipts';

/** One posted receipt: each movement it wrote and what it did to average costs. `@args`: `receipt`, `order`. */
export default class PurchaseOrderReceiptComponent extends PkComponent {
    @tracked receipt = null;
    @tracked isReversing = false;
    @tracked reason = '';

    constructor() {
        super(...arguments);
        this.read('receipt', () => this.api.get(`receipts/${this.args.args.receipt.uuid}`));
    }

    get number() {
        return this.args.args.receipt.number;
    }

    get moves() {
        const states = {
            available: [this.intl.t('pallet.ui.receiving.available'), 'pk-ok'],
            quarantine: [this.intl.t('pallet.ui.receiving.quarantine-2'), 'pk-warn'],
            damaged: [this.intl.t('pallet.ui.receiving.damaged'), 'pk-crit'],
        };
        return this.receipt.movements.map((row) => ({ ...row, stateName: states[row.state]?.[0], tone: states[row.state]?.[1], lotName: row.serial ?? row.lot ?? '—' }));
    }

    print = () => this.act('print', () => printReceiptLabels(this, [this.receipt]));
    startReverse = () => (this.isReversing = true);

    reverse = async (event) => {
        event.preventDefault();
        const answer = await this.act('reverse', () => this.api.post(`receipts/${this.receipt.uuid}/reverse`, { reason: this.reason.trim() }));
        if (answer) {
            this.api.changed('purchase-orders', 'stock', 'locations', 'products');
            this.flow.toast(this.intl.t('pallet.ui.receiving.number-reversed-its-units-are-out', { number: this.number }));
            this.args.close(answer);
        }
    };
}
