import { registerDestructor } from '@ember/destroyable';
import ProductForm from '../../utils/product-form';

/** Everything about a product in one sheet: what was edited is marked and counted, and nothing is lost without asking. */
export default class ProductEditComponent extends ProductForm {
    constructor() {
        super(...arguments);
        this.start();
        // Nothing unsaved: the sheet goes with the page it was opened on.
        const onRoute = (transition) => transition.to && transition.from && transition.to.name !== transition.from.name && !this.dirty.length && this.args.close();
        this.hostRouter.on('routeWillChange', onRoute);
        registerDestructor(this, () => this.hostRouter.off('routeWillChange', onRoute));
    }

    async start() {
        if (await this.load(this.args.args.id)) {
            const { section } = this.args.args;
            requestAnimationFrame(() => !this.isDestroying && section && this.show(section));
        }
    }

    show(section) {
        const place = document.querySelector(`[data-pk-flow] [data-section="${section}"]`);
        place?.scrollIntoView({ block: 'start' });
        place?.querySelector('input,select,textarea,button')?.focus({ preventScroll: true });
    }

    get product() {
        return this.info?.product;
    }

    get sub() {
        const { product, info } = this;
        if (!product) {
            return null;
        }
        const at = `${this.f.fullDate(product.updated_at)} ${this.f.time(product.updated_at)}`;
        const saved = info.saved_by ? this.intl.t('pallet.ui.productedit.last-saved-at-by-name', { at, name: info.saved_by }) : this.intl.t('pallet.ui.productedit.last-saved-at', { at });
        return [product.sku, saved, info.source && this.intl.t('pallet.ui.productedit.copied-from-name', { name: info.source.sku ?? info.source.name })].filter(Boolean).join(' · ');
    }

    get summary() {
        const names = this.dirtyNames;
        return names.length > 5 ? `${names.slice(0, 5).join(', ')}…` : names.join(', ');
    }

    get companyCurrency() {
        const { currency } = this.info.settings;
        return currency && currency !== this.draft.currency ? this.intl.t('pallet.ui.productedit.company-default-currency', { currency }) : null;
    }

    get currencyNote() {
        return this.was('currency') ?? this.companyCurrency;
    }

    goFirst = () => this.goTo(this.problems[0].key);

    /** Writes the edits. Resolves true once the server has them. */
    store = async () => {
        const { product } = this;
        const { dirtyNames } = this;
        const payload = this.payload;
        if (Object.keys(payload).length) {
            await this.api.put(`products/${product.uuid}`, { product: payload });
            this.base = { ...this.base, ...this.draft, files: this.base.files, photo: this.base.photo };
        }
        if (this.hasFileChanges) {
            await this.storeFiles(product);
        }
        this.asksFirst = false;
        this.api.changed('products', ...(this.isDirty('category') || 'category_uuid' in payload ? ['categories'] : []));
        this.flow.toast({ text: this.intl.t('pallet.ui.productedit.saved-name-fields', { name: this.draft.name, fields: dirtyNames.join(', ') }) });
        return true;
    };

    save = async () => {
        if (!this.dirty.length || this.problems.length || this.busy) {
            if (this.problems.length) {
                this.goFirst();
            }
            return;
        }
        if (await this.act('save', this.store)) {
            this.args.close(true);
        } else if (this.hasFileChanges && this.dirty.every((key) => ['files', 'photo'].includes(key))) {
            this.api.changed('products');
        }
    };

    /** A copy or any draft can be set live as it is saved. */
    get isDraft() {
        return this.base?.status === 'draft';
    }

    activate = () => {
        this.put('draft', 'status', 'active');
        return this.save();
    };

    get canDropDraft() {
        return this.isDraft && this.info.source && !this.info.stock.units;
    }

    /** One click while it holds nothing; the note that follows puts it back. */
    dropDraft = async () => {
        const { product } = this;
        if (await this.act('drop', () => this.api.delete(`products/${product.uuid}`))) {
            this.asksFirst = false;
            this.args.close('deleted');
            this.api.changed('products', 'categories');
            this.openRoute('catalog.products.index');
            this.flow.toast({
                text: this.intl.t('pallet.ui.productedit.deleted-the-draft-name', { name: product.name }),
                action: {
                    label: this.intl.t('pallet.ui.productedit.undo'),
                    fn: () => this.api.post(`products/${product.uuid}/restore`).then(() => this.api.changed('products', 'categories')),
                },
            });
        }
    };

    archive = () =>
        this.flow.dialog(
            'product/archive',
            { product: this.product },
            { width: 640, label: this.intl.t('pallet.ui.productedit.archive-product'), onClose: (done) => done && this.leaveNow() }
        );
    remove = () =>
        this.flow.dialog(
            'product/delete',
            { product: this.product },
            { width: 640, label: this.intl.t('pallet.ui.productedit.delete-product'), onClose: (gone) => gone && this.leaveNow(gone) }
        );
    convert = () =>
        this.flow.sheet(
            'product/convert-kit',
            { product: this.product },
            { width: 900, label: this.intl.t('pallet.ui.productedit.convert-to-kit'), onClose: (done) => done && this.start() }
        );

    leaveNow(gone) {
        this.asksFirst = false;
        this.draft = this.base;
        this.args.close();
        if (gone === 'deleted') {
            this.openRoute('catalog.products.index');
        }
    }
}
