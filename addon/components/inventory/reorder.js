import PkComponent, { tracked } from '../../utils/pk-component';

/** When these products run low in these warehouses, and how much to fill up to. `@args`: `{ rows }`, stock or low rows. */
export default class InventoryReorderComponent extends PkComponent {
    @tracked draft = this.from();

    from() {
        const { rows } = this.args.args;
        const same = (key) => (rows.every((row) => row[key] === rows[0][key]) ? (rows[0][key] ?? '') : '');
        return { point: same('reorder_point'), max: same('max') };
    }

    get rows() {
        return [...new Map(this.args.args.rows.map((row) => [`${row.product_uuid}:${row.warehouse_uuid}`, row])).values()].filter((row) => row.warehouse_uuid);
    }

    get sub() {
        const [first] = this.rows;
        return this.rows.length === 1 ? `${first.product} · ${first.warehouse}` : this.intl.t('pallet.ui.stock.count-products-each-in-its-warehouse', { count: this.rows.length });
    }

    save = async (event) => {
        event.preventDefault();
        const { point, max } = this.draft;
        const answer = await this.act('save', () =>
            this.api.put('stock/reorder', {
                rows: this.rows.map((row) => ({ product: row.product_uuid, warehouse: row.warehouse_uuid })),
                reorder_point: point === '' ? null : point,
                max_quantity: max === '' ? null : max,
            })
        );
        if (answer) {
            this.api.changed('stock', 'products');
            this.flow.toast({ text: this.intl.t('pallet.ui.stock.reorder-point-saved-for-count-products', { count: answer.saved }) });
            this.args.close(true);
        }
    };
}
