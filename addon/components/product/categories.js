import PkComponent, { tracked } from '../../utils/pk-component';
import { labelTemplates } from '../../utils/product-labels';

const DEEPEST = 3;
const BLANK = { name: '', parent_uuid: null, description: '', sku_prefix: '', label_template: '', is_lot_tracked: false, requires_quality_check: false, reorder_point: null };
const plain = (text) => String(text ?? '').toLowerCase();

/** Product categories: the tree on one side, one category's settings and products on the other. */
export default class ProductCategoriesComponent extends PkComponent {
    @tracked categories = null;
    @tracked uncategorised = 0;
    /** The uuid of the category on show, `new`, or `none` for what has no category. */
    @tracked at = this.args.args.create ? 'new' : null;
    /** Fields other extensions keep with a category: `{ key, label }`. */
    added = this.extensions.collect('category', 'fields', this.extensions.t);
    blank = { ...BLANK, ...Object.fromEntries(this.added.map((field) => [field.key, null])) };
    @tracked draft = { ...this.blank };
    @tracked base = { ...this.blank };
    @tracked store = null;
    @tracked query = '';
    @tracked closed = [];
    @tracked products = null;
    @tracked dragged = null;
    @tracked target = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['products', 'categories'], () => this.load());
        this.args.guard?.(() => this.question);
    }

    get hasLoaded() {
        return this.categories !== null;
    }

    get question() {
        return this.isDirty
            ? {
                  title: this.intl.t('pallet.ui.categories.discard-the-changes'),
                  body:
                      this.at === 'new'
                          ? this.intl.t('pallet.ui.categories.the-new-category-is-not-saved')
                          : this.intl.t('pallet.ui.categories.name-keeps-what-it-had', { name: this.base.name }),
                  accept: this.intl.t('pallet.ui.categories.discard'),
                  cancel: this.intl.t('pallet.ui.categories.keep-editing'),
                  icon: 'warning',
              }
            : null;
    }

    async load() {
        const [categories] = await Promise.all([
            this.read('categories', async () => (await this.api.get('product-categories')).categories),
            this.read('uncategorised', async () => (await this.api.get('products/counts')).uncategorised),
        ]);
        if (!categories || this.isDestroying) {
            return;
        }
        if (!this.at || (!['new', 'none'].includes(this.at) && !this.selected)) {
            this.show(categories[0]?.uuid ?? 'new');
        } else if (!this.isDirty) {
            this.fill();
        }
        this.loadProducts();
    }

    /* ── The tree ───────────────────────────────────────────────────────── */

    get selected() {
        return this.categories?.find((category) => category.uuid === this.at) ?? null;
    }

    get isNew() {
        return this.at === 'new';
    }

    get isNone() {
        return this.at === 'none';
    }

    pathOf(category) {
        const parent = category && this.categories.find((one) => one.uuid === category.parent_uuid);
        return parent ? [...this.pathOf(parent), category.name] : category ? [category.name] : [];
    }

    get path() {
        return this.selected?.parent_uuid ? this.pathOf(this.selected).join(' › ') : '';
    }

    get rows() {
        const query = plain(this.query).trim();
        const isHidden = (category) => category?.parent_uuid && (this.closed.includes(category.parent_uuid) || isHidden(this.categories.find((one) => one.uuid === category.parent_uuid)));
        return this.categories
            .filter((category) => (query ? plain(this.pathOf(category).join(' ')).includes(query) : !isHidden(category)))
            .map((category) => ({
                ...category,
                isOn: category.uuid === this.at,
                isClosed: this.closed.includes(category.uuid),
                hasChildren: category.children > 0 && !query,
                drop: this.target?.uuid === category.uuid ? `pk-pedit-${this.target.where}` : '',
                isDragged: this.dragged === category.uuid,
            }));
    }

    toggleOpen = (uuid, event) => {
        event.stopPropagation();
        this.closed = this.closed.includes(uuid) ? this.closed.filter((one) => one !== uuid) : [...this.closed, uuid];
    };

    show = (at) => {
        this.at = at;
        this.error = null;
        this.fill();
        this.loadProducts();
    };

    choose = async (at, parent = null) => {
        if ((at !== this.at || parent) && (!this.question || (await this.flow.confirm(this.question)))) {
            this.parentForNew = parent;
            this.show(at);
        }
    };

    create = () => this.choose('new', this.selected && this.selected.level < DEEPEST && this.selected.parent_uuid);

    /* ── Moving ─────────────────────────────────────────────────────────── */

    inside(uuid) {
        const below = this.categories.filter((category) => category.parent_uuid === uuid);
        return [uuid, ...below.flatMap((category) => this.inside(category.uuid))];
    }

    heightOf(uuid) {
        const inside = this.categories.filter((category) => this.inside(uuid).includes(category.uuid));
        return Math.max(...inside.map((category) => category.level)) - Math.min(...inside.map((category) => category.level)) + 1;
    }

    fits(uuid, parentUuid) {
        const parent = this.categories.find((category) => category.uuid === parentUuid);
        return !this.inside(uuid).includes(parentUuid) && (parent?.level ?? 0) + (uuid ? this.heightOf(uuid) : 1) <= DEEPEST;
    }

    startDrag = (category, event) => {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', category.name);
        this.dragged = category.uuid;
    };

    endDrag = () => {
        this.dragged = null;
        this.target = null;
    };

    /** Over the top or bottom edge of a row it goes beside it, over the middle inside it. */
    dragOver = (category, event) => {
        if (!this.dragged || this.dragged === category.uuid) {
            return;
        }
        const { top, height } = event.currentTarget.getBoundingClientRect();
        const at = (event.clientY - top) / height;
        const where = at < 0.28 ? 'before' : at > 0.72 ? 'after' : 'into';
        if (!this.fits(this.dragged, where === 'into' ? category.uuid : category.parent_uuid)) {
            this.target = null;
            return;
        }
        event.preventDefault();
        if (this.target?.uuid !== category.uuid || this.target.where !== where) {
            this.target = { uuid: category.uuid, where };
        }
    };

    drop = (category, event) => {
        event.preventDefault();
        const { dragged, target } = this;
        this.endDrag();
        if (!target) {
            return;
        }
        const parent = target.where === 'into' ? category.uuid : category.parent_uuid;
        const siblings = this.categories.filter((one) => (one.parent_uuid ?? null) === (parent ?? null) && one.uuid !== dragged);
        const at = siblings.findIndex((one) => one.uuid === category.uuid);
        this.move(dragged, parent, target.where === 'into' ? siblings.length : target.where === 'before' ? at : at + 1);
    };

    move = async (uuid, parent, position) => {
        const done = await this.act('move', () => this.api.post(`product-categories/${uuid}/move`, { parent_uuid: parent ?? null, position }));
        if (done) {
            this.categories = done.categories;
            if (!this.isDirty) {
                this.fill();
            }
            this.api.changed('categories');
        }
    };

    get places() {
        const siblings = this.categories.filter((one) => (one.parent_uuid ?? null) === (this.selected.parent_uuid ?? null));
        const at = siblings.findIndex((one) => one.uuid === this.at);
        return { at, isFirst: at === 0, isLast: at === siblings.length - 1 };
    }

    step = (by, close) => {
        close();
        this.move(this.at, this.selected.parent_uuid, this.places.at + by);
    };

    /* ── One category ───────────────────────────────────────────────────── */

    fill() {
        const category = this.selected;
        const values = category
            ? Object.fromEntries(Object.entries(this.blank).map(([key, blank]) => [key, category[key] ?? category.defaults?.[key] ?? blank]))
            : { ...this.blank, parent_uuid: this.isNew ? this.parentForNew || null : null };
        this.base = values;
        this.draft = { ...values };
        this.store = this.linked?.store ?? null;
    }

    get parents() {
        return this.categories
            .filter((category) => this.fits(this.isNew ? null : this.at, category.uuid))
            .map((category) => ({ uuid: category.uuid, name: this.pathOf(category).join(' › ') }));
    }

    addInside = (close) => {
        close();
        this.choose('new', this.at);
    };

    get templates() {
        return labelTemplates.call(this);
    }

    /** A field another extension keeps with the category. */
    setAdded = (key, value) => this.put('draft', key, value);

    setOrNone = (key, event) => this.put('draft', key, event.target.value || null);

    flip = (key) => this.put('draft', key, !this.draft[key]);

    get toggles() {
        return [
            { key: 'is_lot_tracked', name: this.intl.t('pallet.ui.categories.lot-tracked') },
            { key: 'requires_quality_check', name: this.intl.t('pallet.ui.categories.quality-check-on-receipt') },
        ].map((toggle) => ({ ...toggle, isOn: this.draft[toggle.key] }));
    }

    get changes() {
        const names = {
            name: this.intl.t('pallet.ui.categories.name'),
            parent_uuid: this.intl.t('pallet.ui.categories.parent'),
            sku_prefix: this.intl.t('pallet.ui.categories.sku-prefix'),
            label_template: this.intl.t('pallet.ui.categories.default-label'),
            description: this.intl.t('pallet.ui.categories.description'),
            is_lot_tracked: this.intl.t('pallet.ui.categories.lot-tracked'),
            requires_quality_check: this.intl.t('pallet.ui.categories.quality-check'),
            reorder_point: this.intl.t('pallet.ui.categories.reorder-point'),
            ...Object.fromEntries(this.added.map((field) => [field.key, field.label])),
        };
        const value = (entry) => (entry === '' || entry === false ? null : (entry ?? null));
        return Object.keys(this.blank)
            .filter((key) => value(this.draft[key]) !== value(this.base[key]))
            .map((key) => names[key]);
    }

    get isDirty() {
        return this.changes.length > 0;
    }

    get changesNote() {
        return this.intl.t('pallet.ui.categories.count-changes-fields', { count: this.changes.length, fields: this.changes.join(', ') });
    }

    get canSave() {
        return this.isDirty && this.draft.name.trim() !== '';
    }

    discard = () => {
        if (this.isNew && this.categories.length) {
            this.show(this.categories[0].uuid);
            return;
        }
        this.fill();
        this.error = null;
    };

    get payload() {
        const { name, description, sku_prefix, label_template, is_lot_tracked, requires_quality_check, reorder_point } = this.draft;
        return {
            name: name.trim(),
            description: description || null,
            sku_prefix: sku_prefix.trim() || null,
            label_template: label_template || null,
            ...Object.fromEntries(this.added.map((field) => [field.key, this.draft[field.key] ?? null])),
            defaults: { ...(this.selected?.defaults ?? {}), is_lot_tracked, requires_quality_check, reorder_point },
        };
    }

    save = async () => {
        const { draft, base, isNew, at } = this;
        const saved = await this.act('save', async () => {
            if (isNew) {
                return this.api.post('product-categories', { ...this.payload, parent_uuid: draft.parent_uuid });
            }
            const done = await this.api.put(`product-categories/${at}`, this.payload);
            return (draft.parent_uuid ?? null) === (base.parent_uuid ?? null) ? done : this.api.post(`product-categories/${at}/move`, { parent_uuid: draft.parent_uuid });
        });
        if (!saved) {
            return;
        }
        this.categories = saved.categories;
        this.flow.toast({ text: this.intl.t('pallet.ui.categories.saved-name', { name: draft.name.trim() }) });
        this.show(saved.category?.uuid ?? at);
        this.api.changed('categories', 'products');
        if (isNew && this.args.args.onCreated) {
            this.args.args.onCreated(saved.category);
            this.args.close(saved.category);
        }
    };

    /* ── Its products ───────────────────────────────────────────────────── */

    loadProducts() {
        if (this.isNew || !this.at) {
            this.products = null;
            return null;
        }
        const { at } = this;
        return this.read('products', async () => {
            const answer = await this.api.get('products', { category: at, limit: 50, sort: 'name' });
            return { at, rows: answer.pallet_products ?? answer.products ?? answer.data ?? [], total: answer.meta?.total };
        });
    }

    get shownProducts() {
        return this.products?.at === this.at ? this.products : null;
    }

    get productRows() {
        return this.shownProducts.rows.map((product) => {
            const isOut = (product.available_stock ?? 0) <= 0;
            const isLow = !isOut && product.inventory_summary?.low_stock;
            return {
                ...product,
                stock: isOut ? this.intl.t('pallet.ui.categories.out-of-stock') : isLow ? this.intl.t('pallet.ui.categories.low-stock') : this.intl.t('pallet.ui.categories.in-stock'),
                tone: isOut ? 'pk-crit' : isLow ? 'pk-warn' : 'pk-ok',
            };
        });
    }

    get productCount() {
        return this.shownProducts?.total ?? this.shownProducts?.rows.length ?? 0;
    }

    get moreProducts() {
        return this.productCount - this.shownProducts.rows.length;
    }

    metaOf = (product) => [product.sku, product.category?.name ?? this.intl.t('pallet.ui.categories.uncategorised')].filter(Boolean).join(' · ');

    addProduct = async (product) => {
        if (!product || product.category_uuid === this.at) {
            return;
        }
        const { name } = this.selected;
        const result = await this.act('add', () =>
            this.api.post('products/bulk', { ids: [product.uuid], changes: { category_uuid: this.at }, label: this.intl.t('pallet.ui.categories.moved-to-name', { name }) })
        );
        if (result) {
            const refused = result.rows?.find((row) => row.outcome === 'failed');
            this.flow.toast(refused ? { text: refused.reason, tone: 'crit' } : { text: this.intl.t('pallet.ui.categories.moved-product-to-name', { product: product.name, name }) });
            this.api.changed('products', 'categories');
        }
    };

    openProduct = async (product) => {
        if (!this.question || (await this.flow.confirm(this.question))) {
            this.args.close();
            this.openRoute('catalog.products.index.details', product.public_id);
        }
    };

    remove = (isMerge, close) => {
        close?.();
        const { selected } = this;
        this.flow.dialog(
            'product/category-delete',
            { category: selected, categories: this.categories, isMerge },
            {
                width: 620,
                label: this.intl.t('pallet.ui.categories.delete-a-category'),
                onClose: (result) => {
                    if (result && !this.isDestroying) {
                        this.categories = result.categories;
                        this.show(result.into ?? result.categories[0]?.uuid ?? 'new');
                    }
                },
            }
        );
    };
}
