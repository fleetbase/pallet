import PkComponent, { tracked } from '../../utils/pk-component';
import { toField } from '../../utils/local-time';

/** Hands packed orders to Fleet-Ops one after another, and says of each what came of it. `@args.orders`: rows of the list. */
export default class SalesOrderHandOverComponent extends PkComponent {
    @tracked results = {};
    @tracked day = toField(new Date(), false);
    today = toField(new Date(), false);

    get orders() {
        return this.args.args.orders;
    }

    get rows() {
        return this.orders.map((order) => ({ ...order, ...(this.results[order.uuid] ?? {}) }));
    }

    get todo() {
        return this.orders.filter((order) => !this.results[order.uuid]?.shipment);
    }

    get isOver() {
        return this.todo.length === 0;
    }

    get wasTried() {
        return Object.keys(this.results).length > 0;
    }

    setDay = (event) => (this.day = event.target.value);

    weight = (kilos) => (kilos ? this.intl.t('pallet.ui.selling.weight-kg', { weight: this.f.num(kilos) }) : '—');

    hand = () =>
        this.act('hand', async () => {
            for (const order of this.todo) {
                let result;
                try {
                    const sheet = await this.api.get(`shipments/order/${order.uuid}/sheet`);
                    const shipment = await this.api.post(`shipments/order/${order.uuid}`, {
                        method: 'own_fleet',
                        ship_on: this.day,
                        dock: sheet.docks[0] ?? null,
                        pod: 'photo',
                        post_at: sheet.stock_leaves === 'now' ? 'now' : 'collection',
                    });
                    result = { shipment };
                } catch (error) {
                    result = { why: this.api.message(error) };
                }
                this.results = { ...this.results, [order.uuid]: result };
            }
            this.api.changed('sales-orders', 'packing', 'stock', 'reservations', 'waves', 'picks');
            return true;
        });
}
