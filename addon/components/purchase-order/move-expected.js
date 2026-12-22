import PkComponent, { tracked } from '../../utils/pk-component';

/** Another date to expect orders on, with why. `@args`: `orders`. */
export default class PurchaseOrderMoveExpectedComponent extends PkComponent {
    @tracked draft = { date: this.args.args.orders.length === 1 ? (this.args.args.orders[0].expected_at ?? '') : '', reason: '' };

    get orders() {
        return this.args.args.orders;
    }

    get sub() {
        const [first] = this.orders;
        return this.orders.length === 1
            ? `${first.number} · ${this.intl.t('pallet.ui.purchasing.now-date', { date: this.f.date(first.expected_at) })}`
            : this.intl.t('pallet.ui.purchasing.count-orders-2', { count: this.orders.length });
    }

    save = async (event) => {
        event.preventDefault();
        const answer = await this.act('save', () =>
            this.api.post('purchase-orders/expected', { ids: this.orders.map((order) => order.uuid), expected_at: this.draft.date, reason: this.draft.reason.trim() || null })
        );
        if (answer) {
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(this.intl.t('pallet.ui.purchasing.count-orders-are-now-expected-date', { count: answer.moved, date: this.f.date(this.draft.date) }));
            this.args.close(true);
        }
    };
}
