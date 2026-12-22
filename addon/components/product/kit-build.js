import PkComponent, { tracked } from '../../utils/pk-component';

/** Builds kits from their components in one warehouse, or takes them apart again, saying first what will move. */
export default class ProductKitBuildComponent extends PkComponent {
    @tracked draft = { warehouse: '', variant: '', quantity: 1 };
    @tracked here = null;

    constructor() {
        super(...arguments);
        const { kit, product } = this.args.args;
        const [best] = [...kit.warehouses].sort((one, other) => this.roomOf(other) - this.roomOf(one));
        this.draft = { warehouse: best?.uuid ?? '', variant: product.variants?.[0]?.uuid ?? '', quantity: 1 };
        this.load(best?.uuid);
        this.args.guard?.(() => null);
    }

    get options() {
        return this.args.args;
    }

    get isAssembly() {
        return this.options.mode === 'assemble';
    }

    get variants() {
        return this.options.product.variants ?? [];
    }

    roomOf(place) {
        return this.args.args.mode === 'assemble' ? place.buildable : place.prebuilt;
    }

    get places() {
        return this.options.kit.warehouses.map((place) => ({ ...place, room: this.roomOf(place) }));
    }

    get place() {
        return this.places.find((place) => place.uuid === this.draft.warehouse) ?? null;
    }

    get most() {
        return this.place?.room ?? 0;
    }

    load(warehouse) {
        return warehouse ? this.read('here', () => this.api.get(`products/${this.args.args.product.public_id}/kit`, { warehouse })) : null;
    }

    didPut(field, key, value) {
        if (key === 'warehouse') {
            this.load(value);
        }
    }

    get rows() {
        const quantity = Math.max(0, this.draft.quantity ?? 0);
        return (this.here?.components ?? []).map((row) => {
            const moved = row.quantity * quantity;
            const after = this.isAssembly ? row.available - moved : row.available + moved;
            return { ...row, moved, after, isShort: after < 0 };
        });
    }

    get isReady() {
        return this.draft.warehouse && this.draft.quantity >= 1 && this.draft.quantity <= this.most && (!this.variants.length || this.draft.variant);
    }

    get isOver() {
        return this.draft.quantity > this.most;
    }

    takeAll = () => this.put('draft', 'quantity', this.most);

    save = async (event) => {
        event?.preventDefault();
        if (!this.isReady) {
            return;
        }

        const { product, mode } = this.options;
        const { quantity, warehouse, variant } = this.draft;
        const saved = await this.act('save', () => this.api.post(`products/${product.public_id}/${mode}`, { quantity, warehouse, variant: variant || null }));
        if (saved) {
            this.api.changed('stock', 'products', 'kits');
            this.flow.toast(
                this.isAssembly
                    ? this.intl.t('pallet.ui.producttabs.count-kits-assembled-at-place', { count: quantity, place: this.place.name })
                    : this.intl.t('pallet.ui.producttabs.count-kits-taken-apart-at-place', { count: quantity, place: this.place.name })
            );
            this.args.close(saved);
        }
    };
}
