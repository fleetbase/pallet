import PkComponent, { tracked } from '../../utils/pk-component';

/** Undoes an adjustment with an opposite one, after showing what that does. `@args`: `{ id, number }`. */
export default class InventoryReverseComponent extends PkComponent {
    @tracked look = null;
    @tracked note = '';

    constructor() {
        super(...arguments);
        this.read('look', () => this.api.post(`stock-adjustments/${this.args.args.id}/reverse`, { dry_run: true }));
    }

    get needs() {
        return this.look?.approval?.required;
    }

    get lines() {
        const { on_hand: hand, available } = this.look;
        return [
            { label: this.intl.t('pallet.ui.adjustments.on-hand'), ...hand },
            { label: this.intl.t('pallet.ui.adjustments.available'), ...available },
        ];
    }

    post = async () => {
        const { number, id } = this.args.args;
        const answer = await this.act('post', () => this.api.post(`stock-adjustments/${id}/reverse`, { note: this.note || null }));
        if (answer) {
            this.api.changed('adjustments', 'stock', 'products');
            this.flow.toast({
                text: this.needs ? this.intl.t('pallet.ui.adjustments.reversal-of-number-sent-for-approval', { number }) : this.intl.t('pallet.ui.adjustments.number-reversed', { number }),
            });
            this.args.close(answer);
        }
    };
}
