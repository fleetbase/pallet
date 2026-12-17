import PkComponent, { tracked } from '../../utils/pk-component';

const GROUPED = {
    tracking: ['is_lot_tracked', 'is_serialized', 'is_perishable'],
    reorder: ['reorder_point', 'reorder_quantity'],
    size: ['weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit'],
};
/** What an import reads back: figures Pallet works out from stock stay out of the template. */
const TEMPLATE = [
    'name',
    'sku',
    'barcode',
    'category',
    'supplier',
    'status',
    'unit_price',
    'sale_price',
    'unit_cost',
    'currency',
    'reorder',
    'tags',
    'uom',
    'size',
    'tracking',
    'description',
];
/** The list's own column → the export's. */
const VISIBLE = {
    name: 'name',
    sku: 'sku',
    barcode: 'barcode',
    category: 'category',
    status: 'status',
    unit_price: 'unit_price',
    unit_cost: 'unit_cost',
    on_hand: 'on_hand',
    available: 'available',
    reserved: 'reserved',
    supplier: 'supplier',
    tracking: 'tracking',
    reorder_point: 'reorder',
    tags: 'tags',
};

/** Writes products to a file: which rows, which columns, and how far their stock breaks down. */
export default class ProductExportComponent extends PkComponent {
    @tracked draft = { rows: this.list.pickedCount ? 'picked' : 'view', format: 'csv', stock: 'totals', variants: false };
    @tracked columns = ['name', 'sku', 'barcode', 'category', 'status', 'unit_price', 'unit_cost', 'sale_price', 'currency', 'on_hand', 'available', 'reserved'];

    get list() {
        return this.args.args.list;
    }

    get rowChoices() {
        const { list } = this;
        const tab = list.allTabs.find((candidate) => candidate.id === list.view);
        return [
            list.pickedCount && { id: 'picked', label: this.intl.t('pallet.ui.products.count-selected', { count: list.pickedCount }), count: list.pickedCount },
            list.isNarrowed && {
                id: 'view',
                label:
                    list.view === 'all'
                        ? this.intl.t('pallet.ui.products.what-the-list-shows-count', { count: list.total })
                        : this.intl.t('pallet.ui.products.view-name-count', { name: tab?.label, count: list.total }),
                count: list.total,
            },
            {
                id: list.isNarrowed ? 'all' : 'view',
                label: this.intl.t('pallet.ui.products.all-products-count', { count: list.counts.total ?? list.total }),
                count: list.counts.total ?? list.total,
            },
        ].filter(Boolean);
    }

    get formats() {
        return [
            { id: 'csv', label: this.intl.t('pallet.ui.products.csv') },
            { id: 'xlsx', label: this.intl.t('pallet.ui.products.excel-xlsx') },
            { id: 'template', label: this.intl.t('pallet.ui.products.import-template-round-trips') },
        ];
    }

    get stocks() {
        return [
            { id: 'totals', label: this.intl.t('pallet.ui.products.totals-per-product') },
            { id: 'warehouse', label: this.intl.t('pallet.ui.products.one-row-per-warehouse') },
            { id: 'location', label: this.intl.t('pallet.ui.products.one-row-per-location-and-lot') },
        ];
    }

    get choices() {
        return [
            ['name', this.intl.t('pallet.ui.products.name')],
            ['sku', this.intl.t('pallet.ui.products.sku')],
            ['barcode', this.intl.t('pallet.ui.products.barcode')],
            ['category', this.intl.t('pallet.ui.products.category')],
            ['status', this.intl.t('pallet.ui.products.status')],
            ['unit_price', this.intl.t('pallet.ui.products.unit-price')],
            ['unit_cost', this.intl.t('pallet.ui.products.unit-cost')],
            ['sale_price', this.intl.t('pallet.ui.products.sale-price')],
            ['currency', this.intl.t('pallet.ui.products.currency')],
            ['on_hand', this.intl.t('pallet.ui.products.on-hand')],
            ['available', this.intl.t('pallet.ui.products.available')],
            ['reserved', this.intl.t('pallet.ui.products.reserved')],
            ['tracking', this.intl.t('pallet.ui.products.tracking-flags')],
            ['supplier', this.intl.t('pallet.ui.products.supplier')],
            ['reorder', this.intl.t('pallet.ui.products.reorder-point')],
            ['size', this.intl.t('pallet.ui.products.weight-and-size')],
            ...this.added,
            ['tags', this.intl.t('pallet.ui.products.tags')],
            ['uom', this.intl.t('pallet.ui.products.unit-of-measure')],
            ['description', this.intl.t('pallet.ui.products.description')],
        ].map(([id, label]) => ({ id, label, isOn: this.chosen.includes(id) }));
    }

    /** Columns other extensions write: `[key, label]`, each also the id of its column in the list. */
    get added() {
        return this.extensions.collect('product', 'exports', this.extensions.t);
    }

    get isTemplate() {
        return this.draft.format === 'template';
    }

    get chosen() {
        return this.isTemplate ? TEMPLATE : this.columns;
    }

    get expanded() {
        return this.chosen.flatMap((id) => GROUPED[id] ?? [id]);
    }

    get count() {
        return this.rowChoices.find((choice) => choice.id === this.draft.rows)?.count ?? 0;
    }

    choose = (key, value) => this.put('draft', key, value);

    toggle = (id) => {
        this.columns = this.columns.includes(id) ? this.columns.filter((column) => column !== id) : [...this.columns, id];
    };

    onlyVisible = () => {
        this.columns = this.list.shownColumns.map((column) => VISIBLE[column.id] ?? this.added.find(([id]) => id === column.id)?.[0]).filter(Boolean);
    };

    all = () => {
        this.columns = this.choices.map((choice) => choice.id);
    };

    save = async () => {
        const { rows, format, stock, variants } = this.draft;
        const { list } = this;
        const target =
            rows === 'picked' ? (list.pickedAll ? { filters: this.api.clean(list.scope) } : { ids: list.pickedIds }) : { filters: rows === 'view' ? this.api.clean(list.scope) : {} };
        const done = await this.act('save', () =>
            this.api.download(
                'products/export',
                { ...target, columns: this.expanded, format: format === 'xlsx' ? 'xlsx' : 'csv', ...(this.isTemplate ? {} : { stock, variants }) },
                { method: 'POST', fileName: `products.${format === 'xlsx' ? 'xlsx' : 'csv'}` }
            )
        );
        if (done) {
            this.flow.toast({ text: this.intl.t('pallet.ui.products.count-products-exported', { count: this.count }) });
            this.args.close();
        }
    };
}
