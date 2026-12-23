import PkComponent, { tracked } from '../../utils/pk-component';
import { patternOf, skuOf, strangersIn } from '../../utils/variant-names';

/** Writes the variants’ SKUs from one pattern and the code of each value, showing every old → new first. */
export default class ProductVariantSkusComponent extends PkComponent {
    @tracked pattern = '';
    @tracked options = [];
    @tracked scope = 'empty';
    @tracked problems = [];
    #timer = null;

    constructor() {
        super(...arguments);
        const { options, variants } = this.args.args;
        this.options = options.map((option) => ({ ...option, values: option.values.map((row) => ({ ...row })) }));
        this.pattern = patternOf(options);
        this.scope = variants.some((variant) => !variant.sku) ? 'empty' : 'all';
        this.check();
    }

    get product() {
        return this.args.args.product;
    }

    get chips() {
        return ['{SKU}', ...this.options.map((option) => `{${option.name}}`)];
    }

    get codes() {
        return this.options.flatMap((option, index) => option.values.map((row) => ({ ...row, option: option.name, index })));
    }

    get strangers() {
        return strangersIn(this.pattern, this.options).join(', ');
    }

    get rows() {
        const bad = new Map(this.problems.map((problem) => [problem.uuid, problem]));
        return this.args.args.variants
            .filter((variant) => this.scope === 'all' || !variant.sku)
            .map((variant) => {
                const sku = skuOf(this.pattern, this.product.sku, this.options, variant.option_values ?? {});
                return { uuid: variant.uuid, name: variant.name, from: variant.sku, sku, isSame: sku === variant.sku, problem: bad.get(variant.uuid) };
            });
    }

    get changes() {
        return this.rows.filter((row) => !row.isSame && row.sku);
    }

    get isReady() {
        return this.changes.length && !this.problems.length && !this.strangers;
    }

    get path() {
        return `products/${this.product.public_id}/variants`;
    }

    get body() {
        return this.changes.map(({ uuid, sku }) => ({ uuid, sku }));
    }

    again() {
        this.error = null;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.check(), 300);
    }

    check = async () => {
        const { body } = this;
        const result = body.length ? await this.read('answer', () => this.api.patch(this.path, { rows: body, dry_run: true })) : { problems: [] };
        if (result && !this.isDestroying) {
            this.problems = result.problems.map((problem) => ({ ...problem, uuid: body[problem.index]?.uuid }));
        }
    };

    answer = null;

    setPattern = (event) => {
        this.pattern = event.target.value;
        this.again();
    };

    addPart = (part) => {
        this.pattern = [this.pattern.trim().replace(/-$/, ''), part].filter(Boolean).join('-');
        this.again();
    };

    setCode = (row, event) => {
        const code = event.target.value.trim().toUpperCase();
        this.options = this.options.map((option, index) =>
            index === row.index ? { ...option, values: option.values.map((value) => (value.value === row.value ? { ...value, code } : value)) } : option
        );
        this.again();
    };

    setScope = (scope) => {
        this.scope = scope;
        this.again();
    };

    save = async (event) => {
        event.preventDefault();
        if (!this.isReady) {
            return;
        }

        const saved = await this.act('save', async () => {
            const result = await this.api.patch(this.path, { rows: this.body });
            if (result.problems.length) {
                throw { error: result.problems[0].message };
            }
            // The codes are kept, so the next value’s SKUs are made the same way.
            await this.api.put(`products/${this.product.public_id}/options`, {
                options: this.options.map((option) => ({ ...option, was: option.name, values: option.values.map((row) => ({ ...row, was: row.value })) })),
            });
            return result;
        });
        if (saved) {
            this.api.changed('products');
            this.flow.toast(this.intl.t('pallet.ui.variants.count-skus-written', { count: saved.saved }));
            this.args.close(saved);
        }
    };
}
