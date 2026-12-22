import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { next } from '@ember/runloop';

/** One product, whole: what it is, what it costs, where its stock is, how it varies, who supplies it and what happened to it. */
export default class ProductDocumentComponent extends PkDocBase {
    topic = 'products';
    alsoOn = ['stock'];
    listRoute = 'catalog.products.index';
    route = 'catalog.products.index.details';

    @tracked insight = null;
    @tracked stock = null;
    /** Changes in the variant sheet that are not saved: null while nothing is being edited. */
    @tracked unsaved = null;
    /** The variants that were just made, marked New until the document closes. */
    @tracked freshVariants = [];

    constructor() {
        super(...arguments);
        if (this.args.edit) {
            // after this render: a sheet cannot open while the page that shows them is being drawn
            next(() => !this.isDestroying && this.edit());
        }
    }

    async load() {
        const [body, insight, stock] = await Promise.all([
            this.read('body', () => this.first() ?? this.api.get(`products/${this.id}`)),
            this.read('insight', () => this.api.get(`products/${this.id}/insight`)),
            this.read('stock', () => this.api.get(`products/${this.id}/stock`)),
        ]);
        if (!this.isDestroying && body && insight && stock) {
            this.record = body.product ?? body;
        }
    }

    get icon() {
        return this.record?.is_kit ? 'kit' : 'box';
    }

    get photo() {
        return this.record?.photo_url;
    }

    /* ── Head ───────────────────────────────────────────────────────────── */

    get unbinned() {
        return (this.stock?.rows ?? []).filter((row) => !row.location).reduce((sum, row) => sum + row.on_hand, 0);
    }

    /** Stock on the product itself while it has variants: picking has to ask which. */
    get unassigned() {
        return this.record?.variant_count ? (this.stock?.rows ?? []).filter((row) => !row.variant).reduce((sum, row) => sum + row.on_hand, 0) : 0;
    }

    get staleHolds() {
        return (this.stock?.holds ?? []).filter((hold) => hold.stale);
    }

    get badges() {
        const { record } = this;
        if (!record) {
            return [];
        }

        const isOut = (record.available_stock ?? 0) <= 0;
        return [
            { text: this.f.label(record.status ?? 'active'), tone: this.f.tone(record.status ?? 'active'), dot: true },
            {
                text: isOut
                    ? this.intl.t('pallet.ui.product.out-of-stock')
                    : record.inventory_summary?.low_stock
                      ? this.intl.t('pallet.ui.product.low-stock')
                      : this.intl.t('pallet.ui.product.in-stock'),
                tone: isOut ? 'pk-crit' : record.inventory_summary?.low_stock ? 'pk-warn' : 'pk-ok',
            },
            record.is_kit && { text: this.intl.t('pallet.ui.product.kit'), tone: 'pk-vio' },
            record.variant_count && { text: this.intl.t('pallet.ui.product.count-variants', { count: record.variant_count }), tone: 'pk-info' },
            this.unsaved !== null && { text: this.intl.t('pallet.ui.producttabs.editing'), tone: 'pk-info' },
            this.unassigned && { text: this.intl.t('pallet.ui.producttabs.count-unassigned', { count: this.f.num(this.unassigned) }), tone: 'pk-warn' },
            this.unbinned && { text: this.intl.t('pallet.ui.product.unbinned-count', { count: this.f.num(this.unbinned) }), tone: 'pk-warn' },
            record.is_lot_tracked && { text: this.intl.t('pallet.ui.product.lots'), tone: 'pk-neu' },
            record.is_serialized && { text: this.intl.t('pallet.ui.product.serials'), tone: 'pk-neu' },
            ...this.extensions.collect('product', 'badges', record, this.extensions.t),
        ].filter(Boolean);
    }

    get facts() {
        const { record } = this;
        if (!record) {
            return [];
        }

        return [
            { text: record.sku || this.intl.t('pallet.ui.product.no-sku'), mono: Boolean(record.sku), copy: Boolean(record.sku) },
            { text: record.barcode || this.intl.t('pallet.ui.product.no-barcode'), mono: Boolean(record.barcode) },
            Number(record.unit_price) > 0 && { text: this.f.money(record.unit_price, record.currency) },
            { text: record.category?.name ?? this.intl.t('pallet.ui.product.uncategorised') },
            { text: record.supplier?.name ?? this.intl.t('pallet.ui.product.no-supplier') },
            { text: record.uom || this.intl.t('pallet.ui.product.each') },
        ].filter(Boolean);
    }

    get isArchived() {
        return this.record?.status === 'archived';
    }

    get archivedNote() {
        const { archived_at: at, archived_by: name } = this.record.meta ?? {};
        const when = at ? (name ? this.intl.t('pallet.ui.productflows.when-by-name', { when: this.f.when(at), name }) : `${this.f.when(at)}.`) : '';
        const left = this.record.total_stock
            ? this.intl.t('pallet.ui.productflows.hidden-from-lists-and-pickers-count', { count: this.f.num(this.record.total_stock) })
            : this.intl.t('pallet.ui.productflows.hidden-from-lists-and-pickers');
        return [when, left].filter(Boolean).join(' ');
    }

    get actions() {
        if (!this.record) {
            return [];
        }

        return [
            { label: this.intl.t('pallet.ui.product.print-label'), icon: 'printer', run: this.printLabel },
            { label: this.intl.t('pallet.ui.product.adjust-stock'), icon: 'sliders', run: this.adjust },
            this.isArchived
                ? { label: this.intl.t('pallet.ui.product.restore'), icon: 'undo', primary: true, run: this.restore }
                : { label: this.intl.t('pallet.ui.product.edit'), icon: 'pencil', primary: true, run: () => this.edit() },
        ];
    }

    get menu() {
        const { record } = this;
        if (!record) {
            return [];
        }

        return [
            { label: this.intl.t('pallet.ui.product.duplicate'), icon: 'copy', run: this.duplicate },
            {
                label: this.intl.t('pallet.ui.product.generate-variants'),
                icon: 'wand',
                run: this.generate,
                disabled: record.is_kit,
                note: record.is_kit ? this.intl.t('pallet.ui.product.a-kit-is-one-product') : null,
            },
            {
                label: record.is_kit ? this.intl.t('pallet.ui.product.edit-kit-components') : this.intl.t('pallet.ui.product.convert-to-kit'),
                icon: 'kit',
                run: () => (record.is_kit ? this.goTab('kit') : this.convert()),
            },
            ...this.extensions.collect('product', 'menu', record, this.extensions.t, this),
            { rule: true },
            this.isArchived
                ? { label: this.intl.t('pallet.ui.product.restore'), icon: 'undo', run: this.restore }
                : { label: this.intl.t('pallet.ui.product.archive'), icon: 'archive', run: this.archive },
            { label: this.intl.t('pallet.ui.product.delete'), icon: 'trash', danger: true, run: this.remove },
        ];
    }

    /* ── Figures and tabs ───────────────────────────────────────────────── */

    get figures() {
        const { record, insight, stock } = this;
        const warehouses = new Set(stock.rows.filter((row) => row.on_hand > 0).map((row) => row.warehouse?.uuid)).size;
        const stale = this.staleHolds.length;
        const figures = [
            { label: this.intl.t('pallet.ui.product.on-hand'), value: this.f.num(record.total_stock), note: this.intl.t('pallet.ui.product.count-warehouses', { count: warehouses }) },
            {
                label: this.intl.t('pallet.ui.product.available'),
                value: this.f.num(record.available_stock),
                note: record.reserved_stock ? this.intl.t('pallet.ui.product.count-held', { count: this.f.num(record.reserved_stock) }) : this.intl.t('pallet.ui.product.nothing-held'),
            },
            {
                label: this.intl.t('pallet.ui.product.reserved'),
                value: this.f.num(record.reserved_stock),
                note: stale ? this.intl.t('pallet.ui.product.count-stale-holds', { count: stale }) : this.intl.t('pallet.ui.product.count-holds', { count: insight.holds.count }),
                tone: stale ? 'pk-t-warn' : '',
            },
            {
                label: this.intl.t('pallet.ui.product.incoming'),
                value: this.f.num(insight.incoming.units),
                note: insight.incoming.orders ? this.intl.t('pallet.ui.product.count-open-pos', { count: insight.incoming.orders }) : this.intl.t('pallet.ui.product.no-open-pos'),
            },
        ];

        if (record.is_kit) {
            const buildable = insight.components.length ? Math.min(...insight.components.map((component) => component.builds)) : 0;
            return [
                ...figures,
                {
                    label: this.intl.t('pallet.ui.product.buildable'),
                    value: this.f.num(buildable),
                    note: this.intl.t('pallet.ui.product.count-components', { count: insight.components.length }),
                },
                {
                    label: this.intl.t('pallet.ui.product.variants'),
                    value: record.variant_count,
                    note: this.intl.t('pallet.ui.product.count-in-stock', { count: (record.variants ?? []).filter((variant) => variant.available_stock > 0).length }),
                },
                {
                    label: this.intl.t('pallet.ui.product.suppliers'),
                    value: insight.suppliers.length,
                    note: insight.suppliers.length ? this.intl.t('pallet.ui.product.preferred-set') : this.intl.t('pallet.ui.product.none-yet'),
                },
            ];
        }

        const { damaged } = stock.totals ?? {};
        return [
            ...figures,
            damaged && { label: this.intl.t('pallet.ui.productflows.damaged'), value: this.f.num(damaged), note: this.intl.t('pallet.ui.productflows.not-for-sale'), tone: 'pk-t-warn' },
            {
                label: this.intl.t('pallet.ui.product.unbinned'),
                value: this.f.num(this.unbinned),
                note: this.unbinned ? this.intl.t('pallet.ui.product.needs-put-away') : this.intl.t('pallet.ui.product.all-in-a-location'),
                tone: this.unbinned ? 'pk-t-warn' : '',
            },
            { label: this.intl.t('pallet.ui.product.used-in-kits'), value: insight.kits_using, note: insight.kits[0]?.name ?? this.intl.t('pallet.ui.product.in-no-kit') },
            { label: this.intl.t('pallet.ui.product.movements'), value: this.f.num(insight.movements_30d), note: this.intl.t('pallet.ui.product.last-30-days') },
        ].filter(Boolean);
    }

    get tabs() {
        const { record, insight, stock } = this;
        return [
            { id: 'overview', label: this.intl.t('pallet.ui.product.overview') },
            { id: 'stock', label: this.intl.t('pallet.ui.product.stock'), count: stock.rows.length },
            { id: 'variants', label: this.intl.t('pallet.ui.product.variants'), count: record.variant_count ?? 0 },
            { id: 'suppliers', label: this.intl.t('pallet.ui.product.suppliers'), count: insight.suppliers.length },
            { id: 'kit', label: this.intl.t('pallet.ui.product.kit') },
            ...this.addedTabs,
            { id: 'activity', label: this.intl.t('pallet.ui.product.activity'), count: insight.activity_count },
        ];
    }

    /** Tabs other extensions put on a product. */
    get addedTabs() {
        return this.extensions.tabs('product');
    }

    get addedTab() {
        return this.addedTabs.find((tab) => tab.id === this.tab);
    }

    get updated() {
        if (this.unsaved !== null) {
            return this.intl.t('pallet.ui.producttabs.count-unsaved-changes', { count: this.unsaved });
        }

        const at = this.f.fullDate(this.record.updated_at);
        return this.insight.updated_by ? this.intl.t('pallet.ui.product.updated-at-by-name', { at, name: this.insight.updated_by }) : this.intl.t('pallet.ui.product.updated-at', { at });
    }

    /* ── Unsaved work ───────────────────────────────────────────────────── */

    setUnsaved = (count) => {
        if (!this.isDestroying && this.unsaved !== count) {
            this.unsaved = count;
        }
    };

    async mayLeave() {
        return (
            !this.unsaved ||
            this.flow.confirm({
                title: this.intl.t('pallet.ui.producttabs.leave-the-sheet-without-saving'),
                body: this.intl.t('pallet.ui.producttabs.count-changes-to-the-variants-would', { count: this.unsaved }),
                accept: this.intl.t('pallet.ui.producttabs.leave'),
                danger: true,
            })
        );
    }

    #goTab = this.goTab;
    #step = this.step;
    #close = this.close;

    goTab = async (tab) => {
        if (tab !== this.tab && (await this.mayLeave())) {
            this.unsaved = null;
            this.#goTab(tab);
        }
    };

    step = async (by) => (await this.mayLeave()) && this.#step(by);
    close = async () => (await this.mayLeave()) && this.#close();

    /** Shows variants that were just made, marked New. */
    made = (uuids = []) => {
        this.freshVariants = [...this.freshVariants, ...uuids];
        this.api.changed('products', 'stock');
        this.goTab('variants');
    };

    /* ── What its actions open ──────────────────────────────────────────── */

    edit = (section) => this.flow.sheet('product/edit', { id: this.id, section }, { width: 1100, label: this.intl.t('pallet.ui.product.edit-product') });
    adjust = (row) => this.flow.sheet('product/adjust', { product: this.record, row: row?.uuid ? row : null }, { width: 640, label: this.intl.t('pallet.ui.product.adjust-stock') });
    printLabel = () => this.flow.sheet('product/labels', { products: [this.record] }, { width: 1000, label: this.intl.t('pallet.ui.product.print-labels') });
    duplicate = () => this.flow.dialog('product/duplicate', { product: this.record }, { width: 620, label: this.intl.t('pallet.ui.product.duplicate-2') });
    generate = () =>
        this.flow.sheet(
            'product/generate',
            { product: this.record },
            { width: 1000, label: this.intl.t('pallet.ui.product.generate-variants-2'), onClose: (result) => result?.created && this.made(result.created) }
        );
    convert = () => this.flow.sheet('product/convert-kit', { product: this.record }, { width: 900, label: this.intl.t('pallet.ui.product.convert-to-kit-2') });
    archive = () => this.flow.dialog('product/archive', { product: this.record }, { width: 640, label: this.intl.t('pallet.ui.product.archive-2') });
    remove = () => this.flow.dialog('product/delete', { product: this.record }, { width: 640, label: this.intl.t('pallet.ui.product.delete-2'), onClose: (gone) => gone && this.close() });

    restore = async () => {
        if (await this.act('restore', () => this.api.post(`products/${this.id}/restore`))) {
            this.api.changed('products');
            this.flow.toast({ text: this.intl.t('pallet.ui.product.name-is-back-in-the-catalog', { name: this.record.name }) });
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
