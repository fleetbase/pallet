import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import { getOwner } from '@ember/application';
import { canPopOut, popOut } from '@fleetbase/ember-ui/utils/pop-out';

const GROUPS = ['out_of_stock', 'unbinned', 'no_price', 'no_barcode', 'no_image', 'kits', 'with_variants', 'tracked'];

/** The catalog: every product, by category, by what needs attention and by type, with the changes many can take at once. */
export default class ProductListComponent extends PkListBase {
    key = 'products';
    endpoint = 'products';
    topics = ['products', 'stock', 'categories'];
    hasHover = true;

    @tracked categories = [];

    /* ── Tabs and rail ──────────────────────────────────────────────────── */

    async loadCounts() {
        this.read('counts', () => this.api.get('products/counts'));
        this.read('categories', async () => (await this.api.get('product-categories')).categories);
    }

    get tabs() {
        const { groups = {}, total, archived } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.products.all'), count: total },
            { id: 'in_stock', label: this.intl.t('pallet.ui.products.in-stock'), count: groups.in_stock },
            { id: 'out_of_stock', label: this.intl.t('pallet.ui.products.out-of-stock'), count: groups.out_of_stock },
            { id: 'low_stock', label: this.intl.t('pallet.ui.products.low-stock'), count: groups.low_stock },
            { id: 'unbinned', label: this.intl.t('pallet.ui.products.unbinned'), count: groups.unbinned },
            { id: 'no_price', label: this.intl.t('pallet.ui.products.no-price'), count: groups.no_price },
            ...this.extensions.collect('product', 'views', this.counts, this.extensions.t),
            { id: 'archived', label: this.intl.t('pallet.ui.products.archived'), count: archived },
        ];
    }

    get groupLabels() {
        return {
            out_of_stock: this.intl.t('pallet.ui.products.out-of-stock'),
            unbinned: this.intl.t('pallet.ui.products.unbinned-stock'),
            no_price: this.intl.t('pallet.ui.products.no-price'),
            no_barcode: this.intl.t('pallet.ui.products.no-barcode'),
            no_image: this.intl.t('pallet.ui.products.no-image'),
            kits: this.intl.t('pallet.ui.products.kits'),
            with_variants: this.intl.t('pallet.ui.products.with-variants'),
            tracked: this.intl.t('pallet.ui.products.lot-or-serial-tracked'),
        };
    }

    get tree() {
        const below = (parent) => this.categories.filter((category) => (category.parent_uuid ?? null) === parent).flatMap((category) => [category, ...below(category.uuid)]);
        return below(null);
    }

    get rail() {
        const { groups = {}, uncategorised, total } = this.counts;
        const now = this.state.group;
        const item = (id, label, icon, count, more = {}) => ({ id, label, icon, count, isOn: now === id, run: () => this.go({ group: now === id ? '' : id }), ...more });
        const of = (id, icon) => item(id, this.groupLabels[id], icon, groups[id]);

        return [
            {
                label: this.intl.t('pallet.ui.products.categories'),
                items: [
                    item('', this.intl.t('pallet.ui.products.all-products'), 'layers', total),
                    item('cat:none', this.intl.t('pallet.ui.products.uncategorised'), 'folder', uncategorised),
                    ...this.tree.map((category) => item(`cat:${category.uuid}`, category.name, 'folder', category.products_total ?? category.products ?? 0, { depth: category.level ?? 1 })),
                    { label: this.intl.t('pallet.ui.products.new-category'), icon: 'plus', link: true, run: () => this.manageCategories({ create: true }) },
                ],
            },
            {
                label: this.intl.t('pallet.ui.products.needs-attention'),
                items: [of('out_of_stock', 'warning'), of('unbinned', 'download'), of('no_price', 'tag'), of('no_barcode', 'barcode'), of('no_image', 'image')],
            },
            {
                label: this.intl.t('pallet.ui.products.type'),
                items: [
                    of('kits', 'kit'),
                    of('with_variants', 'copy'),
                    of('tracked', 'lock'),
                    { label: this.intl.t('pallet.ui.products.manage-categories'), icon: 'gear', link: true, run: () => this.manageCategories() },
                    { label: this.intl.t('pallet.ui.productflows.deleted-products'), icon: 'trash', link: true, run: this.showDeleted },
                ],
            },
        ];
    }

    get baseParams() {
        const { group } = this.state;
        return group?.startsWith('cat:') ? { category: group.slice(4) } : {};
    }

    get scope() {
        const { group, ...scope } = super.scope;
        return { ...scope, group: GROUPS.includes(group) ? group : null };
    }

    /* ── Columns ────────────────────────────────────────────────────────── */

    stockOf(product) {
        const summary = product.inventory_summary ?? {};
        if ((product.available_stock ?? 0) <= 0) {
            return { text: this.intl.t('pallet.ui.products.out-of-stock'), tone: 'pk-crit', dot: true };
        }
        return summary.low_stock
            ? { text: this.intl.t('pallet.ui.products.low-stock'), tone: 'pk-warn', dot: true }
            : { text: this.intl.t('pallet.ui.products.in-stock'), tone: 'pk-ok', dot: true };
    }

    trackingOf(product) {
        if (product.is_kit) {
            return { text: this.intl.t('pallet.ui.products.kit'), tone: 'pk-vio' };
        }
        const parts = [
            product.is_lot_tracked && this.intl.t('pallet.ui.products.lots'),
            product.is_serialized && this.intl.t('pallet.ui.products.serials'),
            product.is_perishable && this.intl.t('pallet.ui.products.perishable'),
            product.requires_quality_check && this.intl.t('pallet.ui.products.quality-check'),
        ].filter(Boolean);
        return { text: parts.join(' · ') || this.intl.t('pallet.ui.products.standard'), muted: !parts.length };
    }

    price(value, product) {
        return Number(value) > 0 ? { text: this.f.money(value, product.currency) } : { text: this.intl.t('pallet.ui.products.not-set'), muted: true };
    }

    get columns() {
        const num = (value) => ({ text: this.f.num(value ?? 0) });
        return [
            { id: 'name', label: this.intl.t('pallet.ui.products.product'), sort: 'name', cell: (p) => ({ text: p.name, strong: true, icon: p.is_kit ? 'kit' : 'box', photo: p.photo_url }) },
            { id: 'sku', label: this.intl.t('pallet.ui.products.sku'), sort: 'sku', cell: (p) => ({ text: p.sku || '—', mono: true, muted: !p.sku }) },
            {
                id: 'category',
                label: this.intl.t('pallet.ui.products.category'),
                cell: (p) => ({ text: p.category?.name ?? this.intl.t('pallet.ui.products.uncategorised'), muted: !p.category }),
            },
            { id: 'stock', label: this.intl.t('pallet.ui.products.stock'), cell: (p) => this.stockOf(p) },
            { id: 'on_hand', label: this.intl.t('pallet.ui.products.on-hand'), align: 'r', cell: (p) => num(p.total_stock) },
            { id: 'available', label: this.intl.t('pallet.ui.products.available'), align: 'r', cell: (p) => num(p.available_stock) },
            { id: 'reserved', label: this.intl.t('pallet.ui.products.reserved'), align: 'r', hidden: true, cell: (p) => num(p.reserved_stock) },
            { id: 'unit_price', label: this.intl.t('pallet.ui.products.unit-price'), align: 'r', sort: 'unit_price', cell: (p) => this.price(p.unit_price, p) },
            { id: 'unit_cost', label: this.intl.t('pallet.ui.products.unit-cost'), align: 'r', sort: 'unit_cost', hidden: true, cell: (p) => this.price(p.unit_cost, p) },
            { id: 'tracking', label: this.intl.t('pallet.ui.products.tracking'), cell: (p) => this.trackingOf(p) },
            { id: 'supplier', label: this.intl.t('pallet.ui.products.supplier'), cell: (p) => ({ text: p.supplier?.name ?? '—', muted: !p.supplier }) },
            {
                id: 'status',
                label: this.intl.t('pallet.ui.products.status'),
                sort: 'status',
                hidden: true,
                cell: (p) => ({ text: this.f.label(p.status ?? 'active'), tone: this.f.tone(p.status ?? 'active') }),
            },
            ...this.extensions.collect('product', 'columns', this.extensions.t),
            { id: 'barcode', label: this.intl.t('pallet.ui.products.barcode'), sort: 'barcode', hidden: true, cell: (p) => ({ text: p.barcode || '—', mono: true, muted: !p.barcode }) },
            {
                id: 'reorder_point',
                label: this.intl.t('pallet.ui.products.reorder-point'),
                align: 'r',
                sort: 'reorder_point',
                hidden: true,
                cell: (p) => (p.reorder_point === null ? { text: this.intl.t('pallet.ui.products.not-set'), muted: true } : num(p.reorder_point)),
            },
            { id: 'tags', label: this.intl.t('pallet.ui.products.tags'), hidden: true, cell: (p) => ({ text: p.tags?.join(', ') || '—', muted: !p.tags?.length }) },
            { id: 'created', label: this.intl.t('pallet.ui.products.created'), sort: 'created_at', hidden: true, cell: (p) => ({ text: this.f.date(p.created_at) }) },
            { id: 'updated', label: this.intl.t('pallet.ui.products.updated'), sort: 'updated_at', hidden: true, cell: (p) => ({ text: this.f.date(p.updated_at) }) },
        ];
    }

    /* ── Filters ────────────────────────────────────────────────────────── */

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.products.is') }];
        const range = [
            { id: 'min', label: this.intl.t('pallet.ui.products.at-least'), short: '≥' },
            { id: 'max', label: this.intl.t('pallet.ui.products.at-most'), short: '≤' },
        ];
        const dates = [
            { id: 'from', label: this.intl.t('pallet.ui.products.on-or-after'), short: '≥' },
            { id: 'to', label: this.intl.t('pallet.ui.products.on-or-before'), short: '≤' },
        ];
        const has = [{ id: 'contains', label: this.intl.t('pallet.ui.products.contains'), short: '' }];
        const one = (param) => (op, value) => ({ [param]: value });
        const between = (param) => (op, value) => ({ [`${param}_${op}`]: value });
        const money = (param) => (op, value) => ({ [`${param}_${op}`]: this.f.toMinor(value, this.currency) });
        const yes = [
            { value: 1, label: this.intl.t('pallet.ui.products.yes') },
            { value: 0, label: this.intl.t('pallet.ui.products.no') },
        ];

        return [
            {
                key: 'status',
                label: this.intl.t('pallet.ui.products.status'),
                type: 'select',
                ops: is,
                params: one('status'),
                options: ['active', 'draft', 'archived'].map((value) => ({ value, label: this.f.label(value) })),
            },
            {
                key: 'category',
                label: this.intl.t('pallet.ui.products.category'),
                type: 'select',
                ops: is,
                params: one('category'),
                options: [{ value: 'none', label: this.intl.t('pallet.ui.products.uncategorised') }, ...this.tree.map((category) => ({ value: category.uuid, label: category.name }))],
            },
            {
                key: 'stock',
                label: this.intl.t('pallet.ui.products.stock-state'),
                type: 'select',
                ops: is,
                params: one('group'),
                options: [
                    { value: 'in_stock', label: this.intl.t('pallet.ui.products.in-stock') },
                    { value: 'out_of_stock', label: this.intl.t('pallet.ui.products.out-of-stock') },
                    { value: 'low_stock', label: this.intl.t('pallet.ui.products.low-stock') },
                    { value: 'unbinned', label: this.intl.t('pallet.ui.products.unbinned') },
                ],
            },
            { key: 'warehouse', label: this.intl.t('pallet.ui.products.warehouse'), type: 'pick', ops: is, endpoint: 'warehouses', params: one('warehouse') },
            {
                key: 'tracking',
                label: this.intl.t('pallet.ui.products.tracking'),
                type: 'select',
                ops: is,
                params: one('tracking'),
                options: [
                    { value: 'standard', label: this.intl.t('pallet.ui.products.standard') },
                    { value: 'lot', label: this.intl.t('pallet.ui.products.lots') },
                    { value: 'serial', label: this.intl.t('pallet.ui.products.serials') },
                    { value: 'perishable', label: this.intl.t('pallet.ui.products.perishable') },
                    { value: 'qc', label: this.intl.t('pallet.ui.products.quality-check') },
                ],
            },
            { key: 'supplier', label: this.intl.t('pallet.ui.products.supplier'), type: 'pick', ops: is, endpoint: 'suppliers', params: one('supplier') },
            ...this.extensions.collect('product', 'filters', this.extensions.t, { is, one }),
            { key: 'variants', label: this.intl.t('pallet.ui.products.has-variants'), type: 'select', ops: is, params: one('variants'), options: yes },
            { key: 'kit', label: this.intl.t('pallet.ui.products.kit'), type: 'select', ops: is, params: one('kit'), options: yes },
            { key: 'price', label: this.intl.t('pallet.ui.products.unit-price'), type: 'money', ops: range, params: money('price') },
            { key: 'cost', label: this.intl.t('pallet.ui.products.unit-cost'), type: 'money', ops: range, params: money('cost') },
            { key: 'barcode', label: this.intl.t('pallet.ui.products.barcode'), type: 'text', ops: has, params: one('barcode') },
            { key: 'tags', label: this.intl.t('pallet.ui.products.tags'), type: 'text', ops: has, params: one('tag') },
            { key: 'created', label: this.intl.t('pallet.ui.products.created'), type: 'date', ops: dates, params: between('created') },
            { key: 'updated', label: this.intl.t('pallet.ui.products.updated'), type: 'date', ops: dates, params: between('updated') },
        ];
    }

    get currency() {
        return this.rows?.[0]?.currency ?? this.f.homeCurrency();
    }

    /* ── Rows ───────────────────────────────────────────────────────────── */

    open(product) {
        this.unhover();
        this.openRoute('catalog.products.index.details', product.public_id);
    }

    create = () => this.openRoute('catalog.products.index.new');

    /* One row's own actions: the same sheets the product's document opens. */
    edit = (row) => this.flow.sheet('product/edit', { id: row.public_id }, { width: 1100, label: this.intl.t('pallet.ui.products.edit-product') });
    adjust = (row) => this.flow.sheet('product/adjust', { product: row, row: null }, { width: 640, label: this.intl.t('pallet.ui.products.adjust-stock') });
    labelsFor = (row) => this.flow.sheet('product/labels', { products: [row] }, { width: 1000, label: this.intl.t('pallet.ui.products.print-labels') });
    duplicate = (row) => this.flow.dialog('product/duplicate', { product: row }, { width: 620, label: this.intl.t('pallet.ui.products.duplicate') });
    archive = (row) => this.flow.dialog('product/archive', { product: row }, { width: 640, label: this.intl.t('pallet.ui.products.archive') });
    remove = (row) => this.flow.dialog('product/delete', { product: row }, { width: 640, label: this.intl.t('pallet.ui.products.delete') });
    restore = async (row) => {
        if (await this.act('restore', () => this.api.post(`products/${row.public_id}/restore`))) {
            this.api.changed('products');
        }
    };
    ownWindow = (row) => {
        const owner = getOwner(this);
        return canPopOut(owner) ? popOut(owner, `/pallet/catalog/products/${row.public_id}`, { title: row.name }) : this.open(row);
    };
    importFile = () => this.flow.sheet('product/import', {}, { width: 1100, label: this.intl.t('pallet.ui.products.import-products') });
    manageCategories = (args = {}) => this.flow.sheet('product/categories', args, { width: 1000, label: this.intl.t('pallet.ui.products.product-categories') });

    showDeleted = () => this.flow.dialog('product/deleted', {}, { width: 720, label: this.intl.t('pallet.ui.productflows.deleted-products') });

    export = () => this.flow.dialog('product/export', { list: this }, { width: 620, label: this.intl.t('pallet.ui.products.export-products') });

    /* ── Changes to many ────────────────────────────────────────────────── */

    get statuses() {
        const counted = (status) => (this.pickedAll ? null : this.pickedRows.filter((product) => (product.status ?? 'active') === status).length);
        return [
            {
                id: 'active',
                label: this.intl.t('pallet.ui.products.active'),
                tone: 'pk-ok',
                note: counted('active') ? this.intl.t('pallet.ui.products.count-now', { count: counted('active') }) : null,
            },
            {
                id: 'draft',
                label: this.intl.t('pallet.ui.products.draft'),
                tone: 'pk-neu',
                note: counted('draft') ? this.intl.t('pallet.ui.products.count-now', { count: counted('draft') }) : this.intl.t('pallet.ui.products.hides-from-picking'),
            },
            {
                id: 'archived',
                label: this.intl.t('pallet.ui.products.archived'),
                tone: 'pk-warn',
                note: counted('archived') ? this.intl.t('pallet.ui.products.count-now', { count: counted('archived') }) : this.intl.t('pallet.ui.products.keeps-history'),
            },
        ];
    }

    /** Applies a change and shows what each product made of it. */
    change = async (changes, label, title) => {
        const result = await this.act('bulk', () => this.api.post('products/bulk', { ...this.bulkTarget, changes, label }));
        this.showResult(result, label, title);
    };

    get bulkTarget() {
        return this.pickedAll ? { all: true, filters: this.api.clean(this.scope) } : { ids: this.pickedIds };
    }

    showResult(result, label, title) {
        if (!result) {
            this.flow.toast({ text: this.error, tone: 'crit' });
            return;
        }
        this.clearPicked();
        this.api.changed('products', 'categories');
        this.flow.dialog('pk-bulk-result', { result, label, title, topics: ['products', 'categories'] }, { width: 780, label: title ?? label });
    }

    setStatus = async (status) => {
        if (status.id === 'archived') {
            this.end('archive');
            return;
        }
        this.change({ status: status.id }, this.intl.t('pallet.ui.products.status-set-to-status', { status: status.label }));
    };

    setCategory = (category) =>
        this.change(
            { category_uuid: category?.uuid ?? null },
            category ? this.intl.t('pallet.ui.products.moved-to-name', { name: category.name }) : this.intl.t('pallet.ui.products.moved-to-uncategorised')
        );

    askFor = (kind) =>
        this.flow.dialog(
            'product/bulk-ask',
            { kind, count: this.pickedCount, tags: [...new Set(this.pickedRows.flatMap((product) => product.tags ?? []))] },
            { width: 440, label: this.intl.t('pallet.ui.products.change-products'), onClose: (answer) => answer && this.change(answer.changes, answer.label) }
        );

    changePrice = () =>
        this.flow.sheet(
            'product/bulk-price',
            { target: this.bulkTarget, count: this.pickedCount },
            { width: 1000, label: this.intl.t('pallet.ui.products.change-price'), onClose: (result) => result && this.showResult(result, this.intl.t('pallet.ui.products.price-change')) }
        );

    end = async (action) => {
        const count = this.pickedCount;
        const isArchive = action === 'archive';
        const agreed = await this.flow.confirm({
            title: isArchive ? this.intl.t('pallet.ui.products.archive-count-products', { count }) : this.intl.t('pallet.ui.products.delete-count-products', { count }),
            body: isArchive ? this.intl.t('pallet.ui.products.they-leave-the-lists-and-the') : this.intl.t('pallet.ui.products.products-that-hold-stock-or-sit'),
            accept: isArchive ? this.intl.t('pallet.ui.products.archive') : this.intl.t('pallet.ui.products.delete'),
            danger: !isArchive,
            icon: isArchive ? 'archive' : 'trash',
        });
        if (agreed) {
            const result = await this.act('bulk', () => this.api.post('products/bulk/end', { ...this.bulkTarget, action }));
            if (result && !isArchive) {
                this.clearPicked();
                this.api.changed('products', 'categories');
                this.flow.dialog('product/end-result', { result }, { width: 780, label: this.intl.t('pallet.ui.productflows.deleted-products') });
                return;
            }
            this.showResult(result, isArchive ? this.intl.t('pallet.ui.products.archive') : this.intl.t('pallet.ui.products.delete'));
        }
    };

    printLabels = () => this.flow.sheet('product/labels', { products: this.pickedRows }, { width: 1000, label: this.intl.t('pallet.ui.products.print-labels') });

    /** What other extensions can do with the products picked. */
    get addedActions() {
        return this.extensions
            .collect('product', 'bulk', this.extensions.t)
            .map((action) => ({ ...action, isOff: action.isSingle && this.pickedCount !== 1, start: () => action.run(this, this.pickedRows) }));
    }
}
