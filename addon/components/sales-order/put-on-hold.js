import PkComponent, { tracked } from '../../utils/pk-component';
import Selling from '../../utils/selling';

/** Stops an order until somebody resumes it, with why. What is held for it stays held. `@args`: `order`. */
export default class SalesOrderPutOnHoldComponent extends PkComponent {
    selling = new Selling(this);

    @tracked reason = '';

    get reasons() {
        return [this.intl.t('pallet.ui.selling.payment-not-received'), this.intl.t('pallet.ui.selling.customer-asked-to-wait'), this.intl.t('pallet.ui.selling.address-to-be-checked')];
    }

    use = (reason) => {
        this.reason = reason;
    };

    save = async (event) => {
        event.preventDefault();
        const { order } = this.args.args;
        const answer = await this.act('save', () => this.api.post(`sales-orders/${order.uuid}/hold`, { reason: this.reason.trim() || null }));
        if (answer) {
            this.selling.changed();
            this.flow.toast({
                text: this.intl.t('pallet.ui.selling.number-is-on-hold', { number: order.number }),
                action: { label: this.intl.t('pallet.ui.selling.undo'), fn: () => this.selling.resume(order) },
            });
            this.args.close(answer);
        }
    };
}
