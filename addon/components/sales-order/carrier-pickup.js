import PkComponent, { tracked } from '../../utils/pk-component';
import { toField } from '../../utils/local-time';

/** Asks a carrier to come for a booked shipment. `@args`: `shipment` as the Fulfilment tab has it. */
export default class SalesOrderCarrierPickupComponent extends PkComponent {
    @tracked draft = { day: toField(new Date(), false), from: '', until: '', note: '' };

    get shipment() {
        return this.args.args.shipment;
    }

    get window() {
        const { day, from, until } = this.draft;
        const at = (clock) => (day && clock ? new Date(`${day}T${clock}`) : null);
        return { from: at(from), until: at(until) };
    }

    get needs() {
        const { from, until } = this.window;
        return !from || !until ? this.intl.t('pallet.ui.carriers.say-from-when-until-when-the') : until <= from ? this.intl.t('pallet.ui.carriers.the-window-ends-before-it-starts') : null;
    }

    save = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const { from, until } = this.window;
        const done = await this.act('pickup', () =>
            this.api.post(`shipments/${this.shipment.id}/pickup`, { from: from.toISOString(), until: until.toISOString(), note: this.draft.note.trim() || null })
        );
        if (done) {
            this.api.changed('sales-orders');
            this.args.close(done);
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.carrier-comes-for-number', { carrier: this.shipment.carrier, number: this.shipment.number }) });
        }
    };
}
