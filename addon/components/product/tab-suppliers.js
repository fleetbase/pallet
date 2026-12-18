import PkComponent, { tracked } from '../../utils/pk-component';
import * as open from '../../utils/pk-open';

const BLANK = { supplier: null, supplier_sku: '', lead_time_days: null, min_order_quantity: null, pack_size: null, cost: null, currency: null };

/** Who a product can be bought from, on what terms, what it cost each time, and when to buy more. */
export default class ProductTabSuppliersComponent extends PkComponent {
    @tracked data = null;
    @tracked picked = null;
    @tracked draft = null;
    @tracked editing = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['suppliers', 'products', 'purchase-orders'], this.load);
    }

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    get path() {
        return `products/${this.doc.id}/suppliers`;
    }

    load = () => this.read('data', () => this.api.get(this.path));

    get rows() {
        return (this.data?.suppliers ?? []).map((row) => ({ ...row, cost: row.last_cost ?? row.unit_cost, isEditing: row.id === this.editing, isShown: row.id === this.shown?.id }));
    }

    get preferred() {
        return (this.data?.suppliers ?? []).find((row) => row.is_preferred) ?? null;
    }

    get shown() {
        const rows = this.data?.suppliers ?? [];
        return rows.find((row) => row.id === this.picked) ?? this.preferred ?? rows[0] ?? null;
    }

    show = (row) => {
        this.picked = row.id;
    };

    /** What a cost typed here is in: the supplier row's currency, else the product's. */
    get costCurrency() {
        return this.draft?.currency ?? this.product.currency;
    }

    /* ── Terms, in the row ──────────────────────────────────────────────── */

    add = () => {
        this.editing = null;
        this.error = null;
        this.draft = { ...BLANK, currency: this.product.currency };
    };

    edit = (row) => {
        this.error = null;
        this.editing = row.id;
        this.draft = {
            supplier_sku: row.supplier_sku ?? '',
            lead_time_days: row.lead_time_days,
            min_order_quantity: row.min_order_quantity,
            pack_size: row.pack_size,
            cost: row.unit_cost ?? row.last_cost ?? null,
            currency: row.currency ?? this.product.currency,
        };
    };

    cancel = () => {
        this.editing = null;
        this.draft = null;
        this.error = null;
    };

    onKeydown = (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            event.preventDefault();
            this.cancel();
        }
    };

    save = async (event) => {
        event?.preventDefault();
        const { supplier, cost, ...terms } = this.draft;
        const body = { ...terms, supplier_sku: terms.supplier_sku?.trim() || null, unit_cost: cost ?? null };
        const name = supplier?.name;
        const isNew = !this.editing;
        const saved = await this.act('save', () => (isNew ? this.api.post(this.path, { supplier: supplier?.uuid, ...body }) : this.api.put(`${this.path}/${this.editing}`, body)));
        if (saved) {
            this.took(saved, isNew ? this.intl.t('pallet.ui.producttabs.name-added-as-a-supplier', { name }) : this.intl.t('pallet.ui.producttabs.terms-saved'));
            this.cancel();
        }
    };

    took(data, text) {
        this.data = { ...this.data, suppliers: data.suppliers };
        this.api.changed('products');
        this.flow.toast(text);
    }

    prefer = async (row) => {
        const saved = await this.act('prefer', () => this.api.put(`${this.path}/${row.id}`, { is_preferred: true }));
        if (saved) {
            this.took(saved, this.intl.t('pallet.ui.producttabs.name-is-now-the-preferred-supplier', { name: row.name }));
        }
    };

    remove = async (row) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.producttabs.remove-name-from-this-product', { name: row.name }),
            body:
                row.is_preferred && this.rows.length > 1
                    ? this.intl.t('pallet.ui.producttabs.its-terms-go-and-the-next')
                    : this.intl.t('pallet.ui.producttabs.its-terms-for-this-product-go'),
            accept: this.intl.t('pallet.ui.producttabs.remove'),
            danger: true,
        });
        if (isSure) {
            const saved = await this.act('remove', () => this.api.delete(`${this.path}/${row.id}`));
            if (saved) {
                this.took(saved, this.intl.t('pallet.ui.producttabs.name-removed', { name: row.name }));
            }
        }
    };

    openSupplier = (row) => this.openRoute('catalog.suppliers.index.details', row.supplier_id);

    /* ── What it cost, what is coming ───────────────────────────────────── */

    get receipts() {
        return (this.data?.suppliers ?? [])
            .flatMap((row) => row.receipts.map((receipt) => ({ ...receipt, supplier: row.name, currency: row.currency ?? this.product.currency })))
            .sort((one, other) => new Date(other.received_at) - new Date(one.received_at))
            .slice(0, 12);
    }

    get orders() {
        return (this.data?.suppliers ?? []).flatMap((row) => row.product_orders.map((order) => ({ ...order, supplier: row.name })));
    }

    /** Who Create PO starts from: the preferred one, or the cheapest when that rule is off or none is set. */
    get source() {
        const rows = this.data?.suppliers ?? [];
        const cost = (row) => row.last_cost ?? row.unit_cost ?? Infinity;
        const [cheapest] = [...rows].sort((one, other) => cost(one) - cost(other));
        return (this.rules.use_preferred ? this.preferred : null) ?? cheapest ?? null;
    }

    get reorderPoint() {
        return this.product.reorder_point || null;
    }

    get isLow() {
        return this.reorderPoint !== null && (this.product.available_stock ?? 0) <= this.reorderPoint;
    }

    /** How much to order: the reorder quantity, raised to the supplier’s minimum and rounded up to whole packs. */
    get suggested() {
        const { source } = this;
        const wanted = this.product.reorder_quantity || Math.max(1, (this.reorderPoint ?? 0) * 2 - (this.product.available_stock ?? 0));
        const least = Math.max(wanted, source?.min_order_quantity ?? 0);
        const pack = source?.pack_size || 1;
        return Math.ceil(least / pack) * pack;
    }

    createOrder = (quantity) =>
        open.createPurchaseOrder(this.flow, {
            product: this.product,
            quantity,
            supplier: this.source ? { uuid: this.source.supplier_uuid, public_id: this.source.supplier_id, name: this.source.name } : null,
        });

    /* ── Rules ──────────────────────────────────────────────────────────── */

    get rules() {
        return this.data?.rules ?? {};
    }

    get ruleRows() {
        return [
            { key: 'use_preferred', label: this.intl.t('pallet.ui.producttabs.use-preferred-on-create-po'), note: this.intl.t('pallet.ui.producttabs.falls-back-to-the-cheapest') },
            { key: 'update_cost', label: this.intl.t('pallet.ui.producttabs.update-last-cost-on-receipt'), note: this.intl.t('pallet.ui.producttabs.per-supplier') },
            { key: 'warn_below_minimum', label: this.intl.t('pallet.ui.producttabs.warn-below-moq'), note: this.intl.t('pallet.ui.producttabs.on-purchase-order-lines') },
        ].map((row) => ({ ...row, isOn: Boolean(this.rules[row.key]) }));
    }

    toggleRule = async (row) => {
        const before = this.data;
        this.data = { ...before, rules: { ...before.rules, [row.key]: !row.isOn } };
        const saved = await this.act('rules', () => this.api.put(`products/${this.doc.id}/supplier-rules`, { [row.key]: !row.isOn }));
        this.data = saved ? { ...this.data, rules: saved.rules } : before;
    };
}
