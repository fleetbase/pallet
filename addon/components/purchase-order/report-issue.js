import PkComponent, { tracked } from '../../utils/pk-component';

/** Writes down something wrong that no receipt recorded: a price on the bill, the wrong item. `@args`: `order`, `reasons`. */
export default class PurchaseOrderReportIssueComponent extends PkComponent {
    @tracked draft = { type: 'price', item: '', quantity: '', billed: '', reason: '' };

    get order() {
        return this.args.args.order;
    }

    get types() {
        return [
            { id: 'price', name: this.intl.t('pallet.ui.receiving.price-on-the-bill') },
            { id: 'wrong_item', name: this.intl.t('pallet.ui.receiving.wrong-item') },
            { id: 'quality', name: this.intl.t('pallet.ui.receiving.quality') },
            { id: 'missing', name: this.intl.t('pallet.ui.receiving.missing-2') },
            { id: 'damaged', name: this.intl.t('pallet.ui.receiving.damaged') },
        ];
    }

    get line() {
        return this.order.lines.find((line) => line.uuid === this.draft.item) ?? null;
    }

    chooseLine = (event) => {
        const line = this.order.lines.find((one) => one.uuid === event.target.value);
        this.draft = { ...this.draft, item: line?.uuid ?? '', quantity: line?.received || '' };
    };

    get isReady() {
        const { type, item, quantity, billed } = this.draft;
        return item && Number(quantity) > 0 && (type !== 'price' || this.f.toMinor(billed) > 0);
    }

    save = async (event) => {
        event.preventDefault();
        const { type, item, quantity, billed, reason } = this.draft;
        const answer = await this.act('save', () =>
            this.api.post(`purchase-orders/${this.order.uuid}/discrepancies`, { type, item, quantity, reason, billed_price: type === 'price' ? this.f.toMinor(billed) : null })
        );
        if (answer) {
            this.api.changed('purchase-orders');
            this.flow.toast(this.intl.t('pallet.ui.receiving.discrepancy-number-added', { number: answer.number }));
            this.args.close(answer);
        }
    };
}
