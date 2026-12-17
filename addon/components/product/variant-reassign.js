import PkComponent, { tracked } from '../../utils/pk-component';

/** Gives stock that is on the product itself to its variants, in one warehouse or in all of them. */
export default class ProductVariantReassignComponent extends PkComponent {
    @tracked warehouse = '';
    @tracked amounts = {};

    get options() {
        return this.args.args;
    }

    get loose() {
        return (this.options.stock?.rows ?? []).filter((row) => !row.variant && row.on_hand > 0);
    }

    get places() {
        const places = new Map();
        this.loose.forEach((row) => {
            const place = places.get(row.warehouse.uuid) ?? { ...row.warehouse, free: 0 };
            places.set(row.warehouse.uuid, { ...place, free: place.free + row.available });
        });
        return [...places.values()];
    }

    get here() {
        return this.loose.filter((row) => !this.warehouse || row.warehouse.uuid === this.warehouse);
    }

    get free() {
        return this.here.reduce((sum, row) => sum + row.available, 0);
    }

    get held() {
        return this.here.reduce((sum, row) => sum + row.reserved, 0);
    }

    get rows() {
        return this.options.variants.map((variant) => {
            const add = this.amounts[variant.uuid] ?? null;
            return { uuid: variant.uuid, name: variant.name, sku: variant.sku, has: variant.total_stock, add, after: variant.total_stock + (add ?? 0) };
        });
    }

    get given() {
        return Object.values(this.amounts).reduce((sum, amount) => sum + (amount ?? 0), 0);
    }

    get left() {
        return this.free - this.given;
    }

    get over() {
        return Math.max(0, -this.left);
    }

    get isReady() {
        return this.given > 0 && this.left >= 0;
    }

    pickPlace = (event) => {
        this.warehouse = event.target.value;
        this.error = null;
    };

    setAmount = (row, event) => {
        const { value } = event.target;
        this.amounts = { ...this.amounts, [row.uuid]: value === '' ? null : Math.max(0, parseInt(value, 10) || 0) };
        this.error = null;
    };

    /** What is still free goes to this one. */
    giveRest = (row) => {
        this.amounts = { ...this.amounts, [row.uuid]: Math.max(0, (this.amounts[row.uuid] ?? 0) + this.left) };
    };

    splitEvenly = () => {
        const { rows, free } = this;
        const share = Math.floor(free / rows.length);
        this.amounts = Object.fromEntries(rows.map((row, index) => [row.uuid, share + (index < free - share * rows.length ? 1 : 0)]));
    };

    save = async (event) => {
        event.preventDefault();
        if (!this.isReady) {
            return;
        }

        const moves = Object.entries(this.amounts)
            .filter(([, quantity]) => quantity)
            .map(([variant, quantity]) => ({ variant, quantity }));
        const saved = await this.act('save', () => this.api.post(`products/${this.options.product.public_id}/variants/reassign`, { moves, warehouse: this.warehouse || null }));
        if (saved) {
            this.api.changed('stock', 'products');
            this.flow.toast(this.intl.t('pallet.ui.variants.count-units-assigned-to-variants', { count: saved.moved }));
            this.args.close(saved);
        }
    };
}
