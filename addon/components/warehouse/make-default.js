import PkComponent, { tracked } from '../../utils/pk-component';
import { editWarehouse, generateLocations } from '../../utils/pk-open';

/** Makes one warehouse the default, after showing what starts using it and what does not. `{ warehouse }`, or none to choose. */
export default class WarehouseMakeDefaultComponent extends PkComponent {
    @tracked warehouse = this.args.args.warehouse ?? null;
    @tracked choices = [];
    @tracked info = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    async load() {
        if (!this.args.args.warehouse) {
            await this.read('choices', async () => (await this.api.get('warehouses/table', { status: 'active', limit: 200 })).data);
        }
        this.look();
    }

    look() {
        if (this.warehouse) {
            this.read('info', () => this.api.get(`warehouses/${this.warehouse.uuid}/default`));
        }
    }

    pick = (warehouse) => {
        this.warehouse = warehouse;
        this.info = null;
        this.look();
    };

    get now() {
        return this.info?.now ?? null;
    }

    get isBare() {
        return Boolean(this.info) && (!this.info.zones || !this.info.locations);
    }

    get rows() {
        const name = this.warehouse?.name;
        const ask = this.now?.name ?? this.intl.t('pallet.ui.warehouses.asks-each-time');
        return [
            { what: this.intl.t('pallet.ui.warehouses.new-purchase-orders'), now: ask, after: name },
            { what: this.intl.t('pallet.ui.warehouses.new-sales-orders'), now: ask, after: name },
            { what: this.intl.t('pallet.ui.warehouses.stock-adjustments'), now: ask, after: name },
            // what other extensions say it changes for them
            ...(this.info?.others ?? []).map((row) => ({ what: row.name, now: row.now, after: row.after })),
        ];
    }

    edit = () => {
        this.args.cancel();
        editWarehouse(this.flow, { id: this.warehouse.public_id, focus: 'status' });
    };

    addLocations = () => {
        this.args.cancel();
        generateLocations(this.flow, { warehouse: this.warehouse });
    };

    save = async () => {
        const body = await this.act('save', () => this.api.post('warehouses/default', { warehouse: this.warehouse.uuid }));
        if (!body) {
            return;
        }
        const undo = async () => {
            await this.api.post('warehouses/default', body.was);
            this.api.changed('warehouses');
        };
        this.api.changed('warehouses');
        this.flow.toast({
            text: this.intl.t('pallet.ui.warehouses.name-is-the-default-warehouse', { name: this.warehouse.name }),
            action: { label: this.intl.t('pallet.ui.warehouses.undo'), fn: undo },
        });
        this.args.close(true);
    };
}
