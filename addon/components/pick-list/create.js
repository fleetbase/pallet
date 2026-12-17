import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';

/** Makes pick lists for orders chosen by hand, without a wave. `@args.order` is the uuid of an order to start with. */
export default class PickListCreateComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked house = this.args.args?.warehouse ?? null;
    @tracked found = null;
    @tracked staff = [];
    @tracked chosen = this.args.args?.order ? [this.args.args.order] : [];
    @tracked grouping = 'order';
    @tracked picker = '';

    constructor() {
        super(...arguments);
        this.begin();
    }

    async begin() {
        await Promise.resolve();
        this.read('staff', () => this.api.get('picking/staff'));
        if (!this.house) {
            await this.read('house', async () => {
                const { data = [] } = await this.api.get('warehouses/table', { limit: 200 });
                return data.find((row) => row.is_default) ?? data[0] ?? null;
            });
        }
        this.look();
    }

    look = () => this.house && this.read('found', () => this.api.post('picking/waves/preview', { warehouse_uuid: this.house.uuid }));

    setHouse = (house) => {
        this.house = house;
        this.chosen = [];
        this.look();
    };

    get orders() {
        return (this.found?.orders ?? []).map((order) => ({ ...order, isOn: this.chosen.includes(order.uuid), zoneNames: order.zones.map((zone) => zone.code).join(', ') || '—' }));
    }

    get units() {
        return this.orders.filter((order) => order.isOn).reduce((sum, order) => sum + order.units, 0);
    }

    tick = (order) => (this.chosen = order.isOn ? this.chosen.filter((uuid) => uuid !== order.uuid) : [...this.chosen, order.uuid]);

    get groupings() {
        return ['order', 'zone', 'batch'].map((id) => ({ id, label: this.words.grouping(id), isOn: id === this.grouping }));
    }

    save = async (event) => {
        event.preventDefault();
        const made = await this.act('save', () => this.api.post('picking/lists', { orders: this.chosen, grouping: this.grouping, assigned_to_uuid: this.picker || null }));
        if (made) {
            this.api.changed('picks', 'sales-orders', 'reservations', 'stock');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.n-pick-lists-made', { n: made.lists.length, number: made.lists[0]?.number }) });
            this.args.close(made.lists);
        }
    };
}
