import PkComponent, { tracked } from '../../utils/pk-component';

/** Books a shipment that is there already with a connected carrier. `@args`: `shipment` as the Fulfilment tab has it. */
export default class SalesOrderCarrierBookComponent extends PkComponent {
    @tracked rate = null;

    get shipment() {
        return this.args.args.shipment;
    }

    get path() {
        return `shipments/${this.shipment.id}/rates`;
    }

    get yes() {
        return this.rate?.kind === 'courier' ? this.intl.t('pallet.ui.carriers.book-the-driver') : this.intl.t('pallet.ui.carriers.buy-label');
    }

    get total() {
        const { rate } = this;
        return rate
            ? `${rate.carrier} ${rate.service_name} · ${rate.price === null ? this.intl.t('pallet.ui.carriers.charged-afterwards') : this.f.money(rate.price, rate.currency)}`
            : this.intl.t('pallet.ui.carriers.choose-a-rate');
    }

    body = () => ({});
    choose = (rate) => (this.rate = rate);

    book = async () => {
        const { rate, shipment } = this;
        const done = await this.act('book', () => this.api.post(`shipments/${shipment.id}/book`, { rate: rate.id }));
        if (done) {
            this.api.changed('sales-orders', 'packing', 'stock', 'reservations');
            this.args.close(done);
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.number-is-booked-with-carrier', { number: shipment.number, carrier: rate.carrier }) });
        }
    };
}
