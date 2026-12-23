import PkComponent, { tracked } from '../../utils/pk-component';

/** What a row of the catalog leaves out: the photo, the barcode and where the stock is. */
export default class ProductHoverComponent extends PkComponent {
    @tracked stock = null;

    constructor() {
        super(...arguments);
        this.read('stock', () => this.api.get(`products/${this.args.product.public_id}/stock`));
    }

    get where() {
        const held = new Map();
        (this.stock?.rows ?? []).forEach((row) => held.set(row.warehouse?.name, (held.get(row.warehouse?.name) ?? 0) + row.on_hand));
        return [...held].map(([name, units]) => `${name} ${this.f.num(units)}`).join(' · ');
    }

    get unbinned() {
        return (this.stock?.rows ?? []).filter((row) => !row.location).reduce((sum, row) => sum + row.on_hand, 0);
    }

    get isUnpriced() {
        return !(Number(this.args.product.unit_price) > 0);
    }
}
