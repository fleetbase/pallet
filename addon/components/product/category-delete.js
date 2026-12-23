import PkComponent, { tracked } from '../../utils/pk-component';

/** Deletes a category, or merges it into another, after saying where everything in it goes. */
export default class ProductCategoryDeleteComponent extends PkComponent {
    @tracked isMerge = Boolean(this.args.args.isMerge);
    @tracked childrenTo = 'parent';
    @tracked productsTo = '';
    @tracked into = '';
    @tracked preview = null;

    constructor() {
        super(...arguments);
        this.look();
    }

    get category() {
        return this.args.args.category;
    }

    get body() {
        return { children_to: this.childrenTo, products_to: this.productsTo || 'none' };
    }

    look() {
        return this.read('preview', () => this.api.post(`product-categories/${this.category.uuid}/remove`, { ...this.body, dry_run: true }));
    }

    get inside() {
        const below = (uuid) => [uuid, ...this.args.args.categories.filter((one) => one.parent_uuid === uuid).flatMap((one) => below(one.uuid))];
        return below(this.category.uuid);
    }

    nameOf = (category) => {
        const parent = this.args.args.categories.find((one) => one.uuid === category.parent_uuid);
        return parent ? `${this.nameOf(parent)} › ${category.name}` : category.name;
    };

    /** Where its products can go: not into itself, nor into what is deleted with it. */
    get places() {
        const gone = this.childrenTo === 'delete' ? this.inside : [this.category.uuid];
        return this.args.args.categories.filter((one) => !gone.includes(one.uuid)).map((one) => ({ uuid: one.uuid, name: this.nameOf(one) }));
    }

    get targets() {
        return this.args.args.categories.filter((one) => !this.inside.includes(one.uuid)).map((one) => ({ uuid: one.uuid, name: this.nameOf(one) }));
    }

    get sub() {
        const { children, products, under } = this.preview;
        const all = products + under;
        return children.length
            ? this.intl.t('pallet.ui.categories.it-has-children-subcategories-and-products', { children: children.length, products: all })
            : all
              ? this.intl.t('pallet.ui.categories.it-has-products-products', { products: all })
              : this.intl.t('pallet.ui.categories.it-is-empty');
    }

    get childNames() {
        return this.preview.children.map((child) => child.name).join(', ');
    }

    get parentName() {
        const parent = this.args.args.categories.find((one) => one.uuid === this.category.parent_uuid);
        return parent ? this.nameOf(parent) : null;
    }

    setChildren = (to) => {
        this.childrenTo = to;
        if (!this.places.some((place) => place.uuid === this.productsTo)) {
            this.productsTo = '';
        }
        this.look();
    };

    setProducts = (event) => {
        this.productsTo = event.target.value;
        this.look();
    };

    setMerge = (isMerge) => {
        this.isMerge = isMerge;
        this.error = null;
    };

    get moving() {
        return this.preview.products + (this.childrenTo === 'delete' ? this.preview.under : 0);
    }

    get result() {
        const { preview } = this;
        const target = this.targets.find((one) => one.uuid === this.into)?.name;
        const stays = (count) => this.intl.t('pallet.ui.categories.count-products-stay', { count });
        const rows = preview.children.map((child) => {
            const place = this.isMerge
                ? this.intl.t('pallet.ui.categories.moves-into-name', { name: target ?? '…' })
                : this.parentName
                  ? this.intl.t('pallet.ui.categories.moves-to-name', { name: this.parentName })
                  : this.intl.t('pallet.ui.categories.top-level');
            return !this.isMerge && this.childrenTo === 'delete'
                ? { name: child.name, text: this.intl.t('pallet.ui.categories.deleted'), isGone: true }
                : { name: child.name, text: `${place} · ${stays(child.products)}` };
        });
        const count = this.isMerge ? preview.products : this.moving;
        if (count) {
            rows.push({
                name: this.intl.t('pallet.ui.categories.products'),
                text: this.intl.t('pallet.ui.categories.count-move-to-name', {
                    count,
                    name: this.isMerge ? (target ?? '…') : (this.places.find((one) => one.uuid === this.productsTo)?.name ?? this.intl.t('pallet.ui.categories.uncategorised-2')),
                }),
            });
        }
        rows.push({ name: this.category.name, text: this.intl.t('pallet.ui.categories.deleted'), isGone: true });
        rows.push(...this.extensions.collect('category', 'facts', this.category, this.extensions.t));
        return rows;
    }

    save = async () => {
        const { category, isMerge, into } = this;
        const done = await this.act('save', () =>
            isMerge ? this.api.post(`product-categories/${category.uuid}/merge`, { into }) : this.api.post(`product-categories/${category.uuid}/remove`, this.body)
        );
        if (done) {
            this.flow.toast({
                text: isMerge
                    ? this.intl.t('pallet.ui.categories.merged-name-into-into', { name: category.name, into: this.targets.find((one) => one.uuid === into).name })
                    : this.intl.t('pallet.ui.categories.deleted-the-category-name', { name: category.name }),
            });
            this.args.close({ categories: done.categories, into: isMerge ? into : null });
            this.api.changed('categories', 'products');
        }
    };
}
