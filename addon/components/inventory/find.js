import PkComponent, { tracked } from '../../utils/pk-component';
import { adjust } from '../../utils/pk-open';
import { withStock } from '../../utils/pk-stock';

/** Finds the stock row to adjust, by scanning or by name; a product with no stock yet can be picked too. */
export default class InventoryFindComponent extends withStock(PkComponent) {
    @tracked query = '';
    @tracked stock = null;
    @tracked products = null;
    @tracked message = null;
    #timer = null;

    constructor() {
        super(...arguments);
        this.look();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        clearTimeout(this.#timer);
    }

    look = () => {
        const query = this.query.trim();
        this.read('stock', async () => (await this.api.get('stock', { query, limit: 30, sort: 'name' })).data.filter((row) => row.kind === 'row'));
        this.read('products', async () => (query ? ((await this.api.get('products', { query, limit: 8 })).products ?? []) : []));
    };

    type = (event) => {
        this.query = event.target.value;
        this.message = null;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.look(), 200);
    };

    /** A scanner ends with Enter: ask what the code is, and go on when it can only mean one row. */
    scanned = async (event) => {
        if (event.key !== 'Enter' || !this.query.trim()) {
            return;
        }
        event.preventDefault();
        const code = this.query.trim();
        const found = await this.act('scan', () => this.api.get('scan', { code }));
        const { kind, record } = found ?? {};
        if (!record) {
            this.message = found?.message ?? null;
            return;
        }
        const scope = {
            location: { location: record.uuid },
            product: { product: record.uuid },
            variant: { product: record.product?.uuid },
            lot: { product: record.product?.uuid, query: record.name },
            stock: { product: record.product?.uuid },
        }[kind];
        if (!scope) {
            this.message = this.intl.t('pallet.ui.stock.code-is-a-document-not-stock', { code });
            return;
        }
        const { data } = await this.api.get('stock', { ...scope, limit: 50 });
        const rows = data.filter((row) => row.kind === 'row' && (kind !== 'stock' || row.uuid === record.uuid) && (kind !== 'variant' || row.sku === record.sku));
        this.stock = rows;
        if (rows.length === 1) {
            this.pick(rows[0]);
        } else if (!rows.length) {
            this.message = this.intl.t('pallet.ui.stock.nothing-is-on-hand-for-code', { code });
        }
    };

    get bare() {
        const held = new Set((this.stock ?? []).map((row) => row.product_uuid));
        return (this.products ?? []).filter((product) => !held.has(product.uuid));
    }

    pick = (row) => {
        this.args.close();
        this.adjustRow(row);
    };

    pickProduct = async (product) => {
        const body = await this.act('product', () => this.api.get(`products/${product.uuid}`));
        if (body) {
            this.args.close();
            adjust(this.flow, { product: body.product ?? body });
        }
    };
}
