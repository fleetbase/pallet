import PkComponent, { tracked } from '../../utils/pk-component';
import { codeOf, combinationsOf, keyOf, nameOf, patternOf, skuOf } from '../../utils/variant-names';

const STORE = 'pallet.product.variants';
const COLUMNS = ['sku', 'barcode', 'unit_cost', 'unit_price', 'sale_price', 'weight', 'status', 'on_hand', 'available', 'stock'];
const SHOWN = ['sku', 'barcode', 'unit_cost', 'unit_price', 'on_hand', 'available', 'stock'];
const IMAGE = /^image\//;

/** How a product varies: its options, every variant with what it inherits, their images and stock, and the next value. */
export default class ProductTabVariantsComponent extends PkComponent {
    @tracked variants = null;
    @tracked setup = null;
    @tracked isSheet = false;
    @tracked shown = SHOWN;
    @tracked closed = [];
    @tracked draft = { option: '', value: '' };
    @tracked dropAt = null;

    constructor() {
        super(...arguments);
        try {
            const kept = JSON.parse(localStorage.getItem(STORE) ?? 'null');
            this.shown = Array.isArray(kept) ? COLUMNS.filter((id) => kept.includes(id)) : SHOWN;
        } catch {
            // Storage that is blocked or broken leaves the usual columns.
        }
        this.load();
        this.listen(['products', 'stock'], this.load);
    }

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    load = () =>
        Promise.all([
            this.read('variants', async () => {
                const body = await this.api.get(`products/${this.doc.id}/variants`);
                return Array.isArray(body) ? body : (body.data ?? Object.values(body).find((value) => Array.isArray(value)) ?? []);
            }),
            this.read('setup', () => this.api.get(`products/${this.doc.id}/options`)),
        ]);

    get isReady() {
        return Boolean(this.variants && this.setup);
    }

    get options() {
        return this.setup?.options ?? [];
    }

    /* ── Stock on none of them ──────────────────────────────────────────── */

    get unassigned() {
        return this.variants?.length ? (this.setup?.unassigned ?? 0) : 0;
    }

    reassign = () =>
        this.flow.dialog(
            'product/variant-reassign',
            { product: this.product, variants: this.variants, stock: this.doc.stock },
            { width: 680, label: this.intl.t('pallet.ui.variants.reassign-stock') }
        );

    /* ── The matrix ─────────────────────────────────────────────────────── */

    get columns() {
        const unit = this.f.symbol(this.product.currency);
        const labels = {
            sku: this.intl.t('pallet.ui.variants.sku'),
            barcode: this.intl.t('pallet.ui.variants.barcode'),
            unit_cost: this.intl.t('pallet.ui.variants.cost-unit', { unit }),
            unit_price: this.intl.t('pallet.ui.variants.price-unit', { unit }),
            sale_price: this.intl.t('pallet.ui.variants.sale-unit', { unit }),
            weight: this.intl.t('pallet.ui.variants.weight'),
            status: this.intl.t('pallet.ui.variants.status'),
            on_hand: this.intl.t('pallet.ui.variants.on-hand'),
            available: this.intl.t('pallet.ui.variants.available'),
            stock: this.intl.t('pallet.ui.variants.stock'),
        };
        return COLUMNS.map((id) => ({
            id,
            label: labels[id],
            isOn: this.shown.includes(id),
            isNumber: ['unit_cost', 'unit_price', 'sale_price', 'weight', 'on_hand', 'available'].includes(id),
        }));
    }

    get visible() {
        return this.columns.filter((column) => column.isOn);
    }

    get span() {
        return this.visible.length + 3;
    }

    toggleColumn = (id) => {
        this.shown = this.shown.includes(id) ? this.shown.filter((column) => column !== id) : COLUMNS.filter((column) => column === id || this.shown.includes(column));
        localStorage.setItem(STORE, JSON.stringify(this.shown));
    };

    /** A value is the product’s when the variant has none of its own, or a copy of it. */
    inherits = (variant, field) => variant[field] === null || variant[field] === undefined || Number(variant[field]) === Number(this.product[field] ?? NaN);

    get rows() {
        const fresh = new Set(this.doc.freshVariants ?? []);
        const { first } = this;
        return (this.variants ?? []).map((variant) => {
            const money = (field) => ({ text: this.f.toMajor(variant[field] ?? this.product[field], this.product.currency) || '—', isInherited: this.inherits(variant, field) });
            return {
                ...variant,
                group: first ? (variant.option_values?.[first] ?? '') : '',
                isNew: fresh.has(variant.uuid),
                isDrop: this.dropAt === variant.uuid,
                cells: {
                    sku: { text: variant.sku || '—', isMono: true },
                    barcode: { text: variant.barcode || '—', isMono: true },
                    unit_cost: money('unit_cost'),
                    unit_price: money('unit_price'),
                    sale_price: money('sale_price'),
                    weight: variant.weight
                        ? { text: `${this.f.num(variant.weight)} ${variant.weight_unit ?? this.product.weight_unit ?? ''}` }
                        : { text: this.product.weight ? `${this.f.num(this.product.weight)} ${this.product.weight_unit ?? ''}` : '—', isInherited: true },
                    status: { badge: this.f.label(variant.status), tone: this.f.tone(variant.status) },
                    on_hand: { text: this.f.num(variant.total_stock) },
                    available: { text: this.f.num(variant.available_stock) },
                    stock:
                        variant.available_stock > 0
                            ? { badge: this.intl.t('pallet.ui.variants.in-stock'), tone: 'pk-ok pk-dot' }
                            : { badge: this.intl.t('pallet.ui.variants.out'), tone: 'pk-crit pk-dot' },
                },
            };
        });
    }

    get first() {
        return this.options[0]?.name ?? null;
    }

    get groups() {
        const groups = new Map();
        this.rows.forEach((row) => groups.set(row.group, [...(groups.get(row.group) ?? []), row]));
        const order = (this.options[0]?.values ?? []).map(({ value }) => value);
        const place = (name) => (order.includes(name) ? order.indexOf(name) : order.length);
        return [...groups]
            .sort(([one], [other]) => place(one) - place(other))
            .map(([name, rows]) => ({
                name,
                rows,
                label: name ? this.intl.t('pallet.ui.variants.name-count-variants', { name, count: rows.length }) : null,
                isOpen: !this.closed.includes(name),
            }));
    }

    toggleGroup = (name) => {
        this.closed = this.closed.includes(name) ? this.closed.filter((group) => group !== name) : [...this.closed, name];
    };

    get note() {
        const cost = this.f.money(this.product.unit_cost, this.product.currency, null);
        const price = this.f.money(this.product.unit_price || null, this.product.currency, null);
        const from = [cost && this.intl.t('pallet.ui.variants.cost-cost', { cost }), price && this.intl.t('pallet.ui.variants.price-price', { price })].filter(Boolean).join(', ');
        return [
            from ? this.intl.t('pallet.ui.variants.grey-is-inherited-from-the-product', { from }) : this.intl.t('pallet.ui.variants.grey-is-inherited-from-the-product-2'),
            this.intl.t('pallet.ui.variants.stock-is-per-variant-count-units', { count: this.setup?.unassigned ?? 0 }),
        ].join(' ');
    }

    editSheet = () => {
        this.isSheet = true;
        this.doc.setUnsaved?.(0);
    };

    leaveSheet = () => {
        this.isSheet = false;
    };

    fillSkus = () =>
        this.flow.dialog(
            'product/variant-skus',
            { product: this.product, variants: this.variants, options: this.options },
            { width: 680, label: this.intl.t('pallet.ui.variants.fill-sku-pattern') }
        );

    save = async (name, rows, text) => {
        const result = await this.act(name, () => this.api.patch(`products/${this.doc.id}/variants`, { rows }));
        if (result?.problems?.length) {
            this.error = result.problems[0].message;
            return false;
        }
        if (result) {
            this.api.changed('products');
            this.flow.toast(text);
        }
        return Boolean(result);
    };

    setStatus = (row) => {
        const status = row.status === 'active' ? 'inactive' : 'active';
        return this.save(
            'status',
            [{ uuid: row.uuid, status }],
            status === 'active' ? this.intl.t('pallet.ui.variants.name-is-active', { name: row.name }) : this.intl.t('pallet.ui.variants.name-is-inactive', { name: row.name })
        );
    };

    remove = async (row) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.variants.delete-name', { name: row.name }),
            body: this.intl.t('pallet.ui.variants.its-sku-and-barcode-become-free'),
            accept: this.intl.t('pallet.ui.variants.delete'),
            danger: true,
        });
        if (!isSure) {
            return;
        }

        const result = await this.act('remove', () => this.api.post(`products/${this.doc.id}/variants/undo`, { ids: [row.uuid] }));
        if (result?.kept?.length) {
            this.error = this.intl.t('pallet.ui.variants.name-stays-reason', { name: row.name, reason: result.kept[0].reason });
        } else if (result) {
            this.api.changed('products');
            this.flow.toast(this.intl.t('pallet.ui.variants.name-deleted', { name: row.name }));
        }
    };

    /* ── Images ─────────────────────────────────────────────────────────── */

    get images() {
        const { photo_uuid: photo, files = [] } = this.product;
        return files.filter((file) => IMAGE.test(file.content_type ?? '')).map((file) => ({ uuid: file.uuid, url: file.url, name: file.original_filename, isPrimary: file.uuid === photo }));
    }

    setImage = (row, image) =>
        this.save(
            'image',
            [{ uuid: row.uuid, photo_uuid: image?.uuid ?? null }],
            image ? this.intl.t('pallet.ui.variants.image-set-on-name', { name: row.name }) : this.intl.t('pallet.ui.variants.name-uses-the-products-image', { name: row.name })
        );

    uploadImage = async (row, close, event) => {
        const [file] = event.target.files;
        close?.();
        if (!file) {
            return;
        }

        const stored = await this.act('image', () =>
            this.api.attach(file, { subject: { uuid: this.product.uuid, type: 'pallet:product' }, type: 'pallet_product', path: `pallet-products/${this.product.public_id}` })
        );
        if (stored) {
            await (row ? this.setImage(row, { uuid: stored.uuid }) : null);
            this.api.changed('products');
        }
    };

    dragImage = (image, event) => {
        event.dataTransfer.setData('text/x-pallet-image', image.uuid);
        event.dataTransfer.effectAllowed = 'copy';
    };

    overRow = (row, event) => {
        if (event.dataTransfer.types.includes('text/x-pallet-image')) {
            event.preventDefault();
            this.dropAt = row.uuid;
        }
    };

    leaveRow = () => {
        this.dropAt = null;
    };

    dropImage = (row, event) => {
        event.preventDefault();
        const uuid = event.dataTransfer.getData('text/x-pallet-image');
        this.dropAt = null;
        if (uuid) {
            this.setImage(row, { uuid });
        }
    };

    /* ── What they take from the product ────────────────────────────────── */

    get inheritance() {
        const { product, variants = [], f } = this;
        const own = (field) => variants.filter((variant) => !this.inherits(variant, field)).length;
        const priced = Math.max(own('unit_price'), own('unit_cost'), own('sale_price'));
        const weighed = variants.filter((variant) => variant.weight).length;
        const tracked = [
            product.is_lot_tracked && this.intl.t('pallet.ui.variants.lot-tracked'),
            product.is_serialized && this.intl.t('pallet.ui.variants.serial-tracked'),
            product.is_perishable && this.intl.t('pallet.ui.variants.perishable'),
        ]
            .filter(Boolean)
            .join(', ');
        const prices = `${f.money(product.unit_price || null, product.currency)} / ${f.money(product.unit_cost, product.currency)}`;
        return [
            {
                label: this.intl.t('pallet.ui.variants.price-and-cost'),
                note: priced
                    ? this.intl.t('pallet.ui.variants.own-of-count-have-their-own', { own: priced, count: variants.length })
                    : this.intl.t('pallet.ui.variants.all-count-take-prices', { count: variants.length, prices }),
                isOwn: Boolean(priced),
                canClear: this.copies.length > 0,
            },
            { label: this.intl.t('pallet.ui.variants.tracking-flags'), note: tracked || this.intl.t('pallet.ui.variants.not-lot-or-serial-tracked') },
            {
                label: this.intl.t('pallet.ui.variants.measurements'),
                note: weighed
                    ? this.intl.t('pallet.ui.variants.own-of-count-have-their-own-2', { own: weighed, count: variants.length })
                    : product.weight
                      ? this.intl.t('pallet.ui.variants.weight-weight-unit', { weight: f.num(product.weight), unit: product.weight_unit ?? '' })
                      : this.intl.t('pallet.ui.variants.none-set-on-the-product'),
                isOwn: Boolean(weighed),
            },
            {
                label: this.intl.t('pallet.ui.variants.reorder-settings'),
                note: product.reorder_point
                    ? this.intl.t('pallet.ui.variants.one-point-of-point-for-all', { point: f.num(product.reorder_point) })
                    : this.intl.t('pallet.ui.variants.no-reorder-point-set'),
            },
            { label: this.intl.t('pallet.ui.variants.supplier'), note: product.supplier?.name ?? this.intl.t('pallet.ui.variants.none-set-on-the-product') },
        ];
    }

    /** Variants that store a price or cost of their own, even if it is the same as the product’s today. */
    get copies() {
        return (this.variants ?? []).filter((variant) => ['unit_price', 'unit_cost', 'sale_price'].some((field) => variant[field] !== null && variant[field] !== undefined));
    }

    inheritAll = async () => {
        const { copies } = this;
        const changed = copies.filter((variant) => ['unit_price', 'unit_cost', 'sale_price'].some((field) => !this.inherits(variant, field))).length;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.variants.let-count-variants-take-the-products', { count: copies.length }),
            body: changed ? this.intl.t('pallet.ui.variants.changed-have-values-of-their-own', { changed }) : this.intl.t('pallet.ui.variants.they-hold-a-copy-of-the'),
            accept: this.intl.t('pallet.ui.variants.let-them-inherit'),
            icon: 'link',
            danger: changed > 0,
        });
        if (isSure) {
            this.save(
                'inherit',
                copies.map(({ uuid }) => ({ uuid, unit_price: null, unit_cost: null, sale_price: null })),
                this.intl.t('pallet.ui.variants.the-variants-now-take-the-products')
            );
        }
    };

    get bars() {
        const rows = this.rows.map(({ name, total_stock: count }) => ({ name, count }));
        const most = Math.max(1, ...rows.map((row) => row.count));
        return rows.map((row) => ({ ...row, share: (100 * row.count) / most })).slice(0, 12);
    }

    get stockPlaces() {
        const names = [...new Set((this.doc.stock?.rows ?? []).filter((row) => row.variant && row.on_hand).map((row) => row.warehouse.name))];
        return names.length === 1 ? names[0] : names.length ? this.intl.t('pallet.ui.variants.count-warehouses', { count: names.length }) : '';
    }

    get stockOnVariants() {
        return (this.variants ?? []).reduce((sum, variant) => sum + variant.total_stock, 0);
    }

    /* ── One more value ─────────────────────────────────────────────────── */

    /** The options card asks for a value here, where what it makes can be seen first. */
    addValueTo = (name) => {
        this.draft = { option: name, value: '' };
        this.error = null;
        this.valueField?.scrollIntoView({ block: 'center' });
        this.valueField?.focus({ preventScroll: true });
    };

    setValueField = (element) => {
        this.valueField = element;
    };

    get target() {
        return this.options.find((option) => option.name === this.draft.option) ?? this.options.at(-1) ?? null;
    }

    get addition() {
        const { target } = this;
        const value = this.draft.value.trim();
        if (!target || !value) {
            return null;
        }
        if (target.values.some((row) => row.value.toLowerCase() === value.toLowerCase())) {
            return { isThere: true, rows: [] };
        }

        const next = { value, code: codeOf(value) };
        const options = this.options.map((option) => (option === target ? { ...option, values: [...option.values, next] } : option));
        const there = new Set((this.variants ?? []).map((variant) => keyOf(variant.option_values)));
        const rows = combinationsOf(options.map((option) => (option.name === target.name ? { ...option, values: [next] } : option)))
            .filter((values) => !there.has(keyOf(values)))
            .map((values) => ({ name: nameOf(options, values), sku: this.product.sku ? skuOf(patternOf(options), this.product.sku, options, values) : null, option_values: values }));
        return {
            options,
            rows,
            names:
                rows
                    .slice(0, 3)
                    .map((row) => row.name)
                    .join(', ') + (rows.length > 3 ? ` +${rows.length - 3}` : ''),
        };
    }

    addValue = async (event) => {
        event.preventDefault();
        const { addition } = this;
        if (!addition?.rows.length) {
            return;
        }

        const result = await this.act('value', () =>
            this.api.post(`products/${this.doc.id}/variants/generate`, { options: addition.options, rows: addition.rows, stock: { mode: 'unassigned' } })
        );
        if (result?.problems?.length) {
            this.error = result.problems[0].message;
        } else if (result) {
            this.draft = { option: this.draft.option, value: '' };
            this.doc.made?.(result.created);
        }
    };
}
