import PkComponent, { tracked } from '../../utils/pk-component';

/** Changes a price on many products, with old → new for every one before anything saves. */
export default class ProductBulkPriceComponent extends PkComponent {
    @tracked draft = { field: 'unit_price', mode: 'increase-percent', value: '', amount: null, round: '0.50', keep: true };
    @tracked preview = null;
    @tracked isChecking = false;
    #timer = null;

    get options() {
        return this.args.args;
    }

    get currency() {
        return this.preview?.rows.find((row) => row.currency)?.currency;
    }

    get isPercent() {
        return this.draft.mode.endsWith('percent');
    }

    get price() {
        const { field, mode, value, amount, round, keep } = this.draft;
        const scale = this.f.minorPer(this.currency);
        return {
            field,
            mode: mode.split('-')[0],
            unit: this.isPercent ? 'percent' : 'amount',
            value: this.isPercent ? Number(value) : amount,
            round: Math.round(Number(round) * scale) || 1,
            keep_sale_below: keep,
        };
    }

    get isReady() {
        return this.isPercent ? this.draft.value !== '' && Number(this.draft.value) >= 0 : this.draft.amount !== null && this.draft.amount >= 0;
    }

    didPut() {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.check(), 250);
    }

    constructor() {
        super(...arguments);
        this.check();
    }

    /** Before an amount is typed this previews no change, so the table already lists the products and their prices. */
    check = async () => {
        this.isChecking = true;
        const price = this.isReady ? this.price : { field: this.draft.field, mode: 'increase', unit: 'percent', value: 0 };
        await this.read('preview', () => this.api.post('products/bulk', { ...this.options.target, changes: { price }, dry_run: true }));
        this.isChecking = false;
    };

    get rows() {
        const { field } = this.draft;
        return (this.preview?.rows ?? []).map((row) => {
            const { [field]: before } = row.before ?? {};
            const { [field]: after } = row.after ?? {};
            const changes = this.isReady && row.outcome === 'changed' && after !== undefined;
            const was = Number(before ?? row.prices?.[field] ?? 0);
            return {
                ...row,
                was,
                old: was > 0 ? this.f.money(was, row.currency) : null,
                next: changes ? this.f.money(after, row.currency) : null,
                change: changes && was > 0 ? `${this.f.signed(Math.round(((after - was) / was) * 1000) / 10)}%` : null,
                cost: Number(row.prices?.unit_cost) > 0 ? this.f.money(row.prices.unit_cost, row.currency) : null,
                sale: changes && row.after.sale_price !== undefined ? this.f.money(row.after.sale_price, row.currency) : null,
                margin: changes && row.margin !== null && row.margin !== undefined ? `${row.margin}%` : null,
                changes,
            };
        });
    }

    get skipped() {
        return this.isReady ? this.rows.filter((row) => !row.changes) : [];
    }

    get unpriced() {
        return this.skipped.filter((row) => !row.old);
    }

    get unpricedNames() {
        return this.unpriced
            .slice(0, 4)
            .map((row) => row.sku || row.name)
            .join(', ');
    }

    get count() {
        return this.rows.filter((row) => row.changes).length;
    }

    get currencies() {
        return new Set(this.rows.map((row) => row.currency).filter(Boolean)).size;
    }

    setTo = () => this.put('draft', 'mode', 'set');

    save = async () => {
        const result = await this.act('save', () =>
            this.api.post('products/bulk', { ...this.options.target, changes: { price: this.price }, label: this.intl.t('pallet.ui.products.price-change') })
        );
        if (result) {
            this.args.close(result);
        }
    };
}
