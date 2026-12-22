import PkComponent, { tracked } from '../../utils/pk-component';

/** Closes a count without changing stock: rejected after the count, or called off before. */
export default class CycleCountRejectComponent extends PkComponent {
    @tracked reason = '';

    get record() {
        return this.args.args.record;
    }

    get isReview() {
        return this.record.state === 'review';
    }

    reject = async (event) => {
        event.preventDefault();
        const record = await this.act('reject', () => this.api.post(`counts/${this.record.public_id}/reject`, { reason: this.reason }));
        if (record) {
            this.flow.toast({ text: this.intl.t('pallet.ui.counts.number-closed-stock-stays-as-it', { number: record.number }) });
            this.args.close(record);
        }
    };
}
