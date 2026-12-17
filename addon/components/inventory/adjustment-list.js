import PkListBase from '../../utils/pk-list';
import { withStock } from '../../utils/pk-stock';
import { adjust } from '../../utils/pk-open';

const TONES = { pending: 'pk-warn', posted: 'pk-ok', rejected: 'pk-crit', reversed: 'pk-neu' };

/** Every adjustment as one line: what changed, why, what it was worth, who asked and where it stands. */
export default class InventoryAdjustmentListComponent extends withStock(PkListBase) {
    key = 'adjustments';
    endpoint = 'stock-adjustments/table';
    topics = ['adjustments', 'stock'];
    defaultSort = '-at';

    async loadCounts() {
        this.read('counts', () => this.api.get('stock-adjustments/table/counts', this.scope));
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.adjustments.all'), count: counts.all },
            { id: 'pending', label: this.intl.t('pallet.ui.adjustments.awaiting-approval'), count: counts.pending },
            { id: 'posted', label: this.intl.t('pallet.ui.adjustments.posted'), count: counts.posted },
            { id: 'rejected', label: this.intl.t('pallet.ui.adjustments.rejected-2'), count: counts.rejected },
            { id: 'reversed', label: this.intl.t('pallet.ui.adjustments.reversed'), count: counts.reversed },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.adjustments.is') }];
        const one = (param) => (op, value) => ({ [param]: value });
        return [
            {
                key: 'from',
                label: this.intl.t('pallet.ui.adjustments.from'),
                type: 'date',
                ops: [{ id: 'from', label: this.intl.t('pallet.ui.adjustments.on-or-after'), short: '≥' }],
                params: one('from'),
            },
            {
                key: 'to',
                label: this.intl.t('pallet.ui.adjustments.to'),
                type: 'date',
                ops: [{ id: 'to', label: this.intl.t('pallet.ui.adjustments.on-or-before'), short: '≤' }],
                params: one('to'),
            },
            { key: 'warehouse', label: this.intl.t('pallet.ui.adjustments.warehouse'), type: 'pick', ops: is, endpoint: 'warehouses', params: one('warehouse') },
            { key: 'product', label: this.intl.t('pallet.ui.adjustments.product'), type: 'pick', ops: is, endpoint: 'products', params: one('product') },
        ];
    }

    stateText = (state) =>
        ({
            pending: this.intl.t('pallet.ui.adjustments.awaiting-approval'),
            posted: this.intl.t('pallet.ui.adjustments.posted'),
            rejected: this.intl.t('pallet.ui.adjustments.rejected-2'),
            reversed: this.intl.t('pallet.ui.adjustments.reversed'),
        })[state] ?? this.f.label(state);

    get columns() {
        const text =
            (key, more = {}) =>
            (row) => ({ text: row[key] || '—', muted: !row[key], ...more });
        return [
            { id: 'number', label: this.intl.t('pallet.ui.adjustments.number'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'at', label: this.intl.t('pallet.ui.adjustments.when'), sort: 'at', cell: (row) => ({ text: this.f.when(row.at) }) },
            {
                id: 'product',
                label: this.intl.t('pallet.ui.adjustments.product'),
                sort: 'product',
                cell: (row) => ({
                    text: row.product ? [row.product, row.variant].filter(Boolean).join(' · ') : this.intl.t('pallet.ui.adjustments.deleted-product'),
                    strong: Boolean(row.product_id),
                    muted: !row.product_id,
                    class: 'pk-stk-long',
                }),
            },
            { id: 'sku', label: this.intl.t('pallet.ui.adjustments.sku'), hidden: true, cell: text('sku', { mono: true }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.adjustments.warehouse'), cell: text('warehouse') },
            {
                id: 'location',
                label: this.intl.t('pallet.ui.adjustments.location'),
                hidden: true,
                cell: (row) => ({ text: this.placeOf(row), mono: Boolean(row.location), muted: !row.location }),
            },
            { id: 'lot', label: this.intl.t('pallet.ui.adjustments.lot'), hidden: true, cell: text('lot', { mono: true }) },
            { id: 'reason', label: this.intl.t('pallet.ui.adjustments.reason'), cell: text('reason', { class: 'pk-stk-long' }) },
            { id: 'reference', label: this.intl.t('pallet.ui.adjustments.reference'), hidden: true, cell: text('reference') },
            { id: 'before', label: this.intl.t('pallet.ui.adjustments.before'), align: 'r', hidden: true, cell: (row) => ({ text: this.f.num(row.before, '—') }) },
            {
                id: 'change',
                label: this.intl.t('pallet.ui.adjustments.change'),
                align: 'r',
                sort: 'change',
                cell: (row) => ({ text: this.f.signed(row.change), class: this.changeTone(row.change) }),
            },
            { id: 'after', label: this.intl.t('pallet.ui.adjustments.after'), align: 'r', hidden: true, cell: (row) => ({ text: this.f.num(row.after, '—') }) },
            { id: 'value', label: this.intl.t('pallet.ui.adjustments.value'), align: 'r', cell: (row) => ({ text: this.money(row.value, row.currency), muted: row.value === null }) },
            { id: 'by', label: this.intl.t('pallet.ui.adjustments.by'), cell: text('by') },
            { id: 'status', label: this.intl.t('pallet.ui.adjustments.status'), cell: (row) => ({ text: this.stateText(row.state), tone: TONES[row.state], dot: true }) },
        ];
    }

    open(row) {
        this.state.open = row.public_id;
    }

    openIt = (row) => this.open(row);
    ledgerOf = (row) => this.openMovements({ q: row.number });
    copyAsNew = (row) =>
        adjust(this.flow, {
            product: { uuid: row.product_uuid, public_id: row.product_id, name: row.product, sku: row.sku },
            row: { uuid: row.inventory_uuid },
            preset: { type: row.kind, quantity: String(Math.abs(row.change)), reason: row.reason, note: row.note ?? '' },
        });
    reverse = (row) => this.flow.dialog('inventory/reverse', { id: row.uuid, number: row.number }, { width: 520, label: this.intl.t('pallet.ui.adjustments.reverse') });
    settings = () => this.openRoute('inventory.adjustment-settings');

    export = async () => {
        if (!(await this.act('export', () => this.api.download('stock-adjustments/table/export', this.scope, { fileName: 'adjustments.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
