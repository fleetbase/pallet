import PkComponent, { tracked } from '../../utils/pk-component';

/** Purchase orders for what runs low: one per supplier and warehouse, filled up to the maximum. `@args`: `{ rows }`, low rows. */
export default class InventoryReplenishComponent extends PkComponent {
    @tracked lines = this.args.args.rows.map((row) => ({
        key: row.uuid,
        row,
        quantity: row.order || row.short,
        supplier: row.supplier,
        warehouse: row.warehouse_uuid ? { uuid: row.warehouse_uuid, name: row.warehouse } : null,
    }));

    get orders() {
        const orders = new Map();
        this.lines.forEach((line) => {
            const key = `${line.supplier?.uuid ?? 'none'}:${line.warehouse?.uuid ?? 'none'}`;
            const order = orders.get(key) ?? { key, supplier: line.supplier, warehouse: line.warehouse, lines: [] };
            orders.set(key, { ...order, lines: [...order.lines, line] });
        });
        return [...orders.values()].map((order) => {
            const known = order.lines.every((line) => line.row.cost !== null);
            const currency = order.lines[0].row.currency;
            const cost = order.lines.reduce((sum, line) => sum + (line.row.cost ?? 0) * (Number(line.quantity) || 0), 0);
            return { ...order, currency, cost: `${known ? '' : '≥ '}${this.f.money(cost, currency)}` };
        });
    }

    costOf = ({ row, quantity }) => (row.cost === null ? '—' : this.f.money(row.cost * (Number(quantity) || 0), row.currency));

    setQuantity = (line, event) => {
        const { value } = event.target;
        this.lines = this.lines.map((one) => (one.key === line.key ? { ...one, quantity: value === '' ? '' : Math.max(0, parseInt(value, 10) || 0) } : one));
        this.error = null;
    };

    setOn = (order, key, value) => {
        const keys = order.lines.map((line) => line.key);
        this.lines = this.lines.map((line) => (keys.includes(line.key) ? { ...line, [key]: value } : line));
        this.error = null;
    };

    take = (line) => {
        this.lines = this.lines.filter((one) => one.key !== line.key);
    };

    get wants() {
        return this.lines.filter((line) => Number(line.quantity) > 0);
    }

    get isReady() {
        return this.wants.length > 0 && this.wants.every((line) => line.warehouse);
    }

    save = async () => {
        const made = [];
        const answer = await this.act('save', async () => {
            for (const order of this.orders) {
                const items = order.lines
                    .filter((line) => Number(line.quantity) > 0)
                    .map(({ row, quantity }) => ({ product_uuid: row.product_uuid, sku: row.sku, quantity: Number(quantity), unit_cost: row.cost ?? 0 }));
                if (items.length) {
                    const body = await this.api.post('purchase-orders', {
                        purchase_order: { supplier_uuid: order.supplier?.uuid ?? null, warehouse_uuid: order.warehouse.uuid, status: 'pending', currency: order.currency, items },
                    });
                    made.push(body.purchase_order ?? body);
                    // if the next one is refused, this one is not made twice
                    this.lines = this.lines.filter((line) => !order.lines.some((one) => one.key === line.key));
                }
            }
            return true;
        });
        if (made.length) {
            this.api.changed('purchase-orders', 'stock');
        }
        if (answer) {
            const [first] = made;
            const { openRoute } = this;
            this.flow.toast({
                text: this.intl.t('pallet.ui.stock.count-purchase-orders-made-nothing-has', { count: made.length }),
                action: {
                    label: this.intl.t('pallet.ui.stock.open'),
                    fn: () => (made.length === 1 ? openRoute('orders.purchase-orders.details', first.public_id) : openRoute('orders.purchase-orders')),
                },
            });
            this.args.close(made);
        }
    };
}
