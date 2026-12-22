import PkComponent, { tracked } from '../../utils/pk-component';

/** Rejects a transfer waiting for approval, or cancels one. `@args`: `{ record, kind: 'reject' | 'cancel' }`. */
export default class StockTransferStopComponent extends PkComponent {
    @tracked reason = '';

    get record() {
        return this.args.args.record;
    }

    get isReject() {
        return this.args.args.kind === 'reject';
    }

    get what() {
        const { record } = this;
        return {
            draft: this.intl.t('pallet.ui.transfers.the-draft-is-closed-nothing-was'),
            pending: this.intl.t('pallet.ui.transfers.the-request-is-closed-nothing-was'),
            approved: this.intl.t('pallet.ui.transfers.n-units-go-back-to-free', { n: this.f.num(record.units), from: record.from?.name }),
            in_transit: this.intl.t('pallet.ui.transfers.the-n-units-in-transit-return', { n: this.f.num(record.shipped), from: record.from?.name }),
        }[record.state];
    }

    stop = async (event) => {
        event.preventDefault();
        const { kind } = this.args.args;
        const record = await this.act(kind, () => this.api.post(`transfers/${this.record.public_id}/${kind}`, { reason: this.reason }));
        if (record) {
            this.flow.toast({
                text: this.isReject
                    ? this.intl.t('pallet.ui.transfers.number-sent-back', { number: record.number })
                    : this.intl.t('pallet.ui.transfers.number-cancelled', { number: record.number }),
            });
            this.args.close(record);
        }
    };
}
