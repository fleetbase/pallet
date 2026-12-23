import { tracked } from '@glimmer/tracking';
import ProductForm from '../../utils/product-form';

/** A new product from little: a name and a SKU, with codes made and checked as they are typed. */
export default class ProductCreateComponent extends ProductForm {
    @tracked after = { open: true, stock: false, another: false };
    @tracked hasTried = false;
    @tracked isMore = false;
    @tracked made = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    get pattern() {
        return this.info.settings.sku_pattern;
    }

    get prefix() {
        return this.info.settings.barcode_prefix;
    }

    get isPrefixed() {
        return Boolean(this.draft.barcode && this.draft.barcode === this.made);
    }

    get shown() {
        return this.hasTried ? this.problems : this.problems.filter((problem) => !['name', 'sku'].includes(problem.key) || (problem.key === 'sku' && this.skuTaken));
    }

    generateBarcode = async () => {
        await this.generate('barcode');
        this.made = this.draft.barcode;
    };

    setAfter = (key, event) => {
        this.after = { ...this.after, [key]: event.target.checked };
        // Another one is typed straight after, so nothing opens over it.
        if (key === 'another' && event.target.checked) {
            this.after = { open: false, stock: false, another: true };
        } else if (event.target.checked) {
            this.after = { ...this.after, another: false };
        }
    };

    setStatus = (status) => this.put('draft', 'status', status);
    more = () => {
        this.isMore = true;
    };

    /** Creates the product and its files. Resolves with it. */
    store = async () => {
        const payload = this.payload;
        const { product } = await this.api.post('products', { product: { ...payload, meta: { ...(payload.meta ?? {}), setup: { open: true } } } });
        this.asksFirst = false;
        if (this.hasFileChanges) {
            // The product exists from here on, so a file that will not upload is said and can be added again later.
            await this.storeFiles(product).catch((error) =>
                this.flow.toast({ text: this.intl.t('pallet.ui.productedit.the-product-was-created-but-not', { reason: this.api.message(error) }), tone: 'crit' })
            );
        }
        this.api.changed('products', 'categories');
        this.tell(product);
        return product;
    };

    tell(product) {
        const { category } = this;
        const text = category
            ? this.intl.t('pallet.ui.productedit.created-name-sku-added-to-category', { name: product.name, sku: product.sku, category: category.path ?? category.name })
            : this.intl.t('pallet.ui.productedit.created-name-sku', { name: product.name, sku: product.sku });
        const { api, flow, openRoute } = this;
        flow.toast({
            text,
            action: {
                label: this.intl.t('pallet.ui.productedit.undo'),
                fn: () =>
                    api
                        .delete(`products/${product.uuid}`)
                        .then(() => {
                            openRoute('catalog.products.index');
                            api.changed('products', 'categories');
                        })
                        .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' })),
            },
        });
    }

    save = async () => {
        this.hasTried = true;
        if (this.busy) {
            return;
        }
        if (this.problems.length) {
            this.goTo(this.problems[0].key);
            return;
        }

        const { open, stock, another } = this.after;
        const product = await this.act('save', this.store);
        if (!product) {
            return;
        }
        if (another) {
            const { category, supplier } = this.draft;
            this.base = { ...this.base, category, supplier };
            this.draft = this.base;
            if (category) {
                this.pickCategory(this.category);
            }
            this.checks = {};
            this.hasTried = false;
            this.asksFirst = true;
            this.goTo('name');
            return;
        }

        const { flow, openRoute } = this;
        const label = this.intl.t('pallet.ui.productedit.adjust-stock');
        const preset = { type: 'add', reason: this.intl.t('pallet.ui.productedit.opening-balance') };
        this.args.close({ went: true });
        openRoute(...(open ? ['catalog.products.index.details', product.public_id] : ['catalog.products.index']));
        if (stock) {
            flow.sheet('product/adjust', { product, preset }, { width: 640, label });
        }
    };
}
