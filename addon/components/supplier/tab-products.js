import PkComponent, { tracked } from '../../utils/pk-component';

/** What a supplier sells: their number for it, the pack, the price and its breaks, and the list those come from. */
export default class SupplierTabProductsComponent extends PkComponent {
    @tracked body = null;
    @tracked query = '';
    @tracked showsLists = false;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['suppliers', 'products'], this.load);
    }

    get record() {
        return this.args.doc.record;
    }

    load = () => this.read('body', () => this.api.get(`suppliers/${this.record.uuid}/products`));

    get rows() {
        const needle = this.query.trim().toLowerCase();
        const { sourcing } = this.args.doc;
        return (this.body?.rows ?? [])
            .filter((row) => !needle || [row.name, row.sku, row.supplier_sku].some((text) => text?.toLowerCase().includes(needle)))
            .map((row) => ({
                ...row,
                pack: sourcing.packName(row.pack_size, row.pack_name) ?? this.intl.t('pallet.ui.suppliers.each'),
                steps: [
                    { from: row.moq || 1, price: row.price, saving: null },
                    ...row.breaks.map((step) => ({ ...step, saving: row.price ? `${this.f.num(Math.round((1 - step.price / row.price) * 1000) / 10)}%` : null })),
                ],
            }));
    }

    /* ── The list in force ──────────────────────────────────────────────── */

    get lists() {
        return this.body?.lists;
    }

    get notice() {
        const { current, next, ended } = this.lists ?? {};
        const date = (value) => this.f.fullDate(value);
        if (!this.body || (!current && !next && !ended)) {
            return null;
        }
        if (!current) {
            return ended
                ? { tone: 'pk-warn', name: ended.name, text: this.intl.t('pallet.ui.suppliers.ended-date-costs-on-new-pos', { date: date(ended.valid_to) }) }
                : { tone: 'pk-info', name: next.name, text: this.intl.t('pallet.ui.suppliers.starts-date', { date: date(next.valid_from) }) };
        }
        if (!current.valid_to) {
            return { tone: 'pk-info', name: current.name, text: this.intl.t('pallet.ui.suppliers.has-no-end-date-it-is', { date: date(current.valid_from) }) };
        }
        const isSoon = current.days <= 30;
        return {
            tone: isSoon && !next ? 'pk-warn' : 'pk-info',
            name: current.name,
            text: next
                ? this.intl.t('pallet.ui.suppliers.is-valid-until-date-next-starts', { date: date(current.valid_to), next: next.name, start: date(next.valid_from) })
                : this.intl.t('pallet.ui.suppliers.is-valid-until-date-days-days', { date: date(current.valid_to), days: Math.max(0, current.days) }),
        };
    }

    historyOf = (row) =>
        [
            row.valid_to
                ? this.intl.t('pallet.ui.suppliers.from-to-to', { from: this.f.fullDate(row.valid_from), to: this.f.fullDate(row.valid_to) })
                : this.intl.t('pallet.ui.suppliers.from-from', { from: this.f.fullDate(row.valid_from) }),
            this.intl.t('pallet.ui.suppliers.count-products-2', { count: row.summary?.products ?? 0 }),
            this.intl.t('pallet.ui.suppliers.count-changed-2', { count: row.summary?.changed ?? 0 }),
        ].join(' · ');

    flipLists = () => {
        this.showsLists = !this.showsLists;
    };

    /* ── Actions ────────────────────────────────────────────────────────── */

    add = () => this.flow.dialog('supplier/price', { supplier: this.record }, { width: 620 });
    edit = (row) => this.flow.dialog('supplier/price', { supplier: this.record, row }, { width: 620 });
    openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id);
    order = (row) =>
        this.args.doc.sourcing.newOrder(this.record, {
            product: { uuid: row.product_uuid, public_id: row.product_id, name: row.name, sku: row.sku },
            quantity: row.moq || row.pack_size || 1,
        });

    prefer = async (row) => {
        if (await this.act('prefer', () => this.api.put(`suppliers/${this.record.uuid}/products/${row.product_uuid}`, { is_preferred: !row.is_preferred }))) {
            this.api.changed('suppliers', 'products');
        }
    };

    remove = async (row) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.suppliers.take-product-off-this-supplier', { product: row.name }),
            body: this.intl.t('pallet.ui.suppliers.its-price-breaks-and-supplier-sku'),
            accept: this.intl.t('pallet.ui.suppliers.take-off'),
            danger: true,
        });
        if (isSure && (await this.act('remove', () => this.api.delete(`suppliers/${this.record.uuid}/products/${row.product_uuid}`)))) {
            this.api.changed('suppliers', 'products');
        }
    };

    export = async () => {
        await this.act('export', () => this.api.download(`suppliers/${this.record.uuid}/products/export`, {}, { fileName: `price-list-${this.record.code ?? this.record.public_id}.csv` }));
    };
}
