import PkComponent, { tracked } from '../../utils/pk-component';
import { returnState } from '../../utils/receipts';

const STEPS = ['created', 'awaiting_pickup', 'shipped', 'credited'];

/** One return to a supplier, from created to credited. `@args`: `row` (a return), `order`. */
export default class PurchaseOrderSupplierReturnComponent extends PkComponent {
    @tracked row = this.args.args.row;
    @tracked step = null;
    @tracked draft = { driver: '', reference: '', amount: '', date: '' };

    get state() {
        return returnState.call(this, this.row);
    }

    get isReplacement() {
        return this.row.settle_as === 'replacement';
    }

    get steps() {
        const names = [
            this.intl.t('pallet.ui.receiving.created'),
            this.intl.t('pallet.ui.receiving.awaiting-pickup'),
            this.intl.t('pallet.ui.receiving.shipped'),
            this.isReplacement ? this.intl.t('pallet.ui.receiving.asked-again') : this.intl.t('pallet.ui.receiving.credited'),
        ];
        const at = { draft: 0, awaiting_pickup: 1, shipped: 2, credited: 3, cancelled: 0 }[this.row.status];
        return STEPS.map((id, index) => ({ id, name: names[index], isDone: index < at || (index === at && this.row.status === 'credited'), isOn: index === at }));
    }

    load = () => this.read('row', () => this.api.get(`supplier-returns/${this.row.uuid}`));

    start = (step) => {
        this.step = step;
        this.error = null;
        if (step === 'credit') {
            this.draft = { ...this.draft, amount: this.f.toMajor(this.row.credit, this.row.currency) };
        }
    };

    run = async (step, data, done) => {
        const row = await this.act(step, () => this.api.post(`supplier-returns/${this.row.uuid}/${step}`, data));
        if (row) {
            this.row = row;
            this.step = null;
            this.api.changed('purchase-orders', 'stock', 'locations', 'products');
            this.flow.toast(done);
        }
    };

    ship = (event) => {
        event.preventDefault();
        this.run('ship', { driver: this.draft.driver }, this.intl.t('pallet.ui.receiving.return-number-marked-shipped-units-units', { number: this.row.number, units: this.row.units }));
    };

    credit = (event) => {
        event.preventDefault();
        const { reference, amount, date } = this.draft;
        this.run(
            'credit',
            { reference: reference.trim(), amount: this.f.toMinor(amount, this.row.currency), date: date || null },
            this.intl.t('pallet.ui.receiving.credit-for-number-recorded', { number: this.row.number })
        );
    };

    cancel = async () => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.receiving.cancel-number', { number: this.row.number }),
            body: this.intl.t('pallet.ui.receiving.the-units-go-back-where-they'),
            accept: this.intl.t('pallet.ui.receiving.cancel-return'),
            cancel: this.intl.t('pallet.ui.receiving.keep-it'),
            danger: true,
        });
        isSure && this.run('cancel', {}, this.intl.t('pallet.ui.receiving.number-cancelled', { number: this.row.number }));
    };

    resume = async () => {
        const { row } = this;
        this.args.close();
        this.flow.sheet('purchase-order/return-goods', { order: this.args.args.order, draft: row }, { width: 1060, label: row.number });
    };

    note = () => this.act('note', () => this.api.download(`supplier-returns/${this.row.uuid}/note`, {}, { fileName: `${this.row.number}.pdf` }));
}
