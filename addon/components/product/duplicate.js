import PkComponent, { tracked } from '../../utils/pk-component';

/** A new product from this one: its name, a SKU that is free, and which parts of it to take along. */
export default class ProductDuplicateComponent extends PkComponent {
    @tracked source = null;
    @tracked draft = { name: this.intl.t('pallet.ui.productflows.name-copy', { name: this.product.name }), sku: '', status: 'draft', open: true };
    @tracked off = ['variants'];
    @tracked check = null;
    @tracked suggested = null;
    #timer = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        clearTimeout(this.#timer);
    }

    get product() {
        return this.args.args.product;
    }

    async load() {
        const { sku, uuid } = this.product;
        const [source, codes] = await Promise.all([
            this.read('source', () => this.api.get('products/editor', { id: uuid })),
            (sku ? this.api.get('products/check', { sku }) : this.api.get('products/next-codes', { category: this.product.category_uuid, count: 1 })).catch(() => null),
        ]);
        if (this.isDestroying || !source) {
            return;
        }
        this.suggested = codes?.sku?.suggestion ?? (typeof codes?.sku === 'string' ? codes.sku : null);
        if (!this.draft.sku && this.suggested) {
            this.draft = { ...this.draft, sku: this.suggested };
            this.ask();
        }
    }

    didPut(field, key) {
        if (key === 'sku') {
            clearTimeout(this.#timer);
            this.#timer = setTimeout(() => !this.isDestroying && this.ask(), 300);
        }
    }

    ask() {
        const sku = this.draft.sku.trim();
        return sku ? this.read('check', async () => (await this.api.get('products/check', { sku })).sku) : null;
    }

    get answer() {
        return this.check?.value === this.draft.sku.trim() ? this.check : null;
    }

    useSku = () => this.put('draft', 'sku', this.answer.suggestion);

    get series() {
        return this.suggested && this.draft.sku === this.suggested
            ? this.intl.t('pallet.ui.productflows.next-free-in-the-prefix-series', { prefix: this.suggested.replace(/\d+$/, '') })
            : null;
    }

    get parts() {
        const { source, f } = this;
        const product = source.product;
        const list = (values, none) => values.filter(Boolean).join(' · ') || none;
        const price = Number(product.unit_price) > 0 ? f.money(product.unit_price, product.currency) : this.intl.t('pallet.ui.productflows.no-price-set');
        const tracking = [
            product.is_lot_tracked && this.intl.t('pallet.ui.productflows.lots'),
            product.is_serialized && this.intl.t('pallet.ui.productflows.serials'),
            product.is_perishable && this.intl.t('pallet.ui.productflows.perishable'),
            product.requires_quality_check && this.intl.t('pallet.ui.productflows.quality-check'),
        ];
        const sizes = [
            product.weight && `${f.num(product.weight)} ${product.weight_unit ?? 'kg'}`,
            [product.length, product.width, product.height].some(Boolean) &&
                `${[product.length, product.width, product.height].map((side) => f.num(side, '—')).join(' × ')} ${product.dimensions_unit ?? ''}`,
        ];
        const own = Object.values(source.values ?? {}).filter(Boolean).length;
        return [
            {
                id: 'pricing',
                name: this.intl.t('pallet.ui.productflows.pricing-and-cost'),
                note: this.intl.t('pallet.ui.productflows.currency-currency-price', { currency: product.currency ?? '—', price }),
            },
            {
                id: 'details',
                name: this.intl.t('pallet.ui.productflows.category-tags-and-unit'),
                note: list([
                    product.category?.name ?? this.intl.t('pallet.ui.productflows.uncategorised'),
                    ...(product.tags ?? []),
                    product.uom ?? this.intl.t('pallet.ui.productflows.each'),
                ]),
            },
            { id: 'tracking', name: this.intl.t('pallet.ui.productflows.tracking-flags'), note: list(tracking, this.intl.t('pallet.ui.productflows.standard')) },
            { id: 'measurements', name: this.intl.t('pallet.ui.productflows.measurements'), note: list(sizes, this.intl.t('pallet.ui.productflows.none')), isOff: !sizes.some(Boolean) },
            {
                id: 'suppliers',
                name: this.intl.t('pallet.ui.productflows.suppliers-and-terms'),
                note: source.suppliers ? f.num(source.suppliers) : this.intl.t('pallet.ui.productflows.none'),
                isOff: !source.suppliers,
            },
            {
                id: 'images',
                name: this.intl.t('pallet.ui.productflows.media'),
                note: this.intl.t('pallet.ui.productflows.count-files', { count: product.files?.length ?? 0 }),
                isOff: !product.files?.length,
            },
            {
                id: 'variants',
                name: this.intl.t('pallet.ui.productflows.variants'),
                note: product.variant_count ? this.intl.t('pallet.ui.productflows.count-each-with-a-new-sku', { count: product.variant_count }) : this.intl.t('pallet.ui.productflows.none'),
                isOff: !product.variant_count,
            },
            product.is_kit && { id: 'kit', name: this.intl.t('pallet.ui.productflows.kit-components'), note: this.intl.t('pallet.ui.productflows.the-copy-is-a-kit-too') },
            {
                id: 'reorder',
                name: this.intl.t('pallet.ui.productflows.reorder-settings'),
                note:
                    product.reorder_point === null
                        ? this.intl.t('pallet.ui.productflows.none-set')
                        : this.intl.t('pallet.ui.productflows.point-count', { count: f.num(product.reorder_point) }),
            },
            { id: 'custom', name: this.intl.t('pallet.ui.productflows.custom-fields-and-metadata'), note: own ? this.intl.t('pallet.ui.productflows.count-values', { count: own }) : null },
        ]
            .filter(Boolean)
            .map((part) => ({ ...part, isOn: !part.isOff && !this.off.includes(part.id) }));
    }

    toggle = (id) => {
        this.off = this.off.includes(id) ? this.off.filter((one) => one !== id) : [...this.off, id];
    };

    setStatus = (status) => this.put('draft', 'status', status);

    get isReady() {
        return Boolean(this.source && this.draft.name.trim() && this.draft.sku.trim() && this.answer?.available);
    }

    save = async () => {
        const { name, sku, status, open } = this.draft;
        const made = await this.act('save', () =>
            this.api.post(`products/${this.product.uuid}/duplicate`, { name: name.trim(), sku: sku.trim(), status, copy: this.parts.filter((part) => part.isOn).map((part) => part.id) })
        );
        if (!made) {
            return;
        }
        const { api, flow, openRoute } = this;
        const back = this.product.public_id;
        const text = this.intl.t('pallet.ui.productflows.duplicated-from-as-sku-status', { from: this.product.sku ?? this.product.name, sku: made.sku, status: this.f.label(made.status) });
        const undo = () =>
            api
                .delete(`products/${made.uuid}`)
                .then(() => {
                    openRoute('catalog.products.index.details', back);
                    api.changed('products', 'categories');
                })
                .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' }));
        flow.toast({ text, action: { label: this.intl.t('pallet.ui.productflows.undo'), fn: undo } });
        this.args.close(made);
        api.changed('products', 'categories');
        openRoute(open ? 'catalog.products.index.edit' : 'catalog.products.index.details', made.id);
    };
}
