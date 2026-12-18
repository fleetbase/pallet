import PkListBase from '../../utils/pk-list';
import { withStock } from '../../utils/pk-stock';
import { canOpen } from '../../utils/pk-open';
import { format } from 'date-fns';

/** The ledger: every change to stock, one line each, by day, with the document it came from and the balance it left. */
export default class InventoryMovementsComponent extends withStock(PkListBase) {
    key = 'movements';
    endpoint = 'stock-ledger';
    topics = ['movements', 'stock', 'adjustments', 'transfers', 'counts', 'reservations'];
    canOpen = canOpen;

    start = () => {
        this.load();
        this.loadCounts();
        if (!this.isListening) {
            this.isListening = true;
            this.listen(this.topics, () => this.refresh());
        }
    };

    get baseParams() {
        const { row, product, pair } = this.state;
        return { row, product, pair };
    }

    get isNarrowed() {
        const { row, product, pair } = this.state;
        return super.isNarrowed || Boolean(row || product || pair);
    }

    clearAll = () => this.go({ q: '', where: '', view: 'all', row: '', product: '', pair: '' });
    clearScope = () => this.go({ row: '', product: '', pair: '' });

    /** What the window was opened for, when it was opened for one thing. */
    get only() {
        const { row, product, pair } = this.state;
        const [first] = this.rows ?? [];
        if (row) {
            return first ? `${first.product} · ${row}` : row;
        }
        return product ? (first?.product ?? product) : pair ? this.intl.t('pallet.ui.ledger.one-move') : null;
    }

    async loadCounts() {
        this.read('counts', () => this.api.get('stock-ledger/counts', { ...this.scope, view: null }));
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.ledger.all'), count: counts.all },
            { id: 'receipts', label: this.intl.t('pallet.ui.ledger.receipts'), count: counts.receipts },
            { id: 'transfers', label: this.intl.t('pallet.ui.ledger.transfers'), count: counts.transfers },
            { id: 'adjustments', label: this.intl.t('pallet.ui.ledger.adjustments'), count: counts.adjustments },
            { id: 'moves', label: this.intl.t('pallet.ui.ledger.moves-and-put-away'), count: counts.moves },
            { id: 'holds', label: this.intl.t('pallet.ui.ledger.reservations'), count: counts.holds },
            { id: 'fulfilment', label: this.intl.t('pallet.ui.ledger.fulfilment'), count: counts.fulfilment },
            { id: 'kits', label: this.intl.t('pallet.ui.ledger.kits'), count: counts.kits },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.ledger.is') }];
        const one = (param) => (op, value) => ({ [param]: value });
        return [
            {
                key: 'from',
                label: this.intl.t('pallet.ui.ledger.from'),
                type: 'date',
                ops: [{ id: 'from', label: this.intl.t('pallet.ui.ledger.on-or-after'), short: '≥' }],
                params: one('from'),
            },
            { key: 'to', label: this.intl.t('pallet.ui.ledger.to'), type: 'date', ops: [{ id: 'to', label: this.intl.t('pallet.ui.ledger.on-or-before'), short: '≤' }], params: one('to') },
            { key: 'warehouse', label: this.intl.t('pallet.ui.ledger.warehouse'), type: 'pick', ops: is, endpoint: 'warehouses', params: one('warehouse') },
            { key: 'product', label: this.intl.t('pallet.ui.ledger.product'), type: 'pick', ops: is, endpoint: 'products', params: one('product') },
            {
                key: 'person',
                label: this.intl.t('pallet.ui.ledger.person'),
                type: 'select',
                ops: is,
                params: one('person'),
                options: this.counts.people ?? [{ value: '', label: this.intl.t('pallet.ui.ledger.anyone') }],
            },
            {
                key: 'direction',
                label: this.intl.t('pallet.ui.ledger.direction'),
                type: 'select',
                ops: is,
                params: one('direction'),
                options: [
                    { value: 'in', label: this.intl.t('pallet.ui.ledger.in') },
                    { value: 'out', label: this.intl.t('pallet.ui.ledger.out') },
                ],
            },
        ];
    }

    get columns() {
        const text =
            (key, more = {}) =>
            (row) => ({ text: row[key] || '—', muted: !row[key], ...more });
        return [
            { id: 'at', label: this.intl.t('pallet.ui.ledger.when'), cell: (row) => ({ text: this.f.time(row.at) }) },
            { id: 'type', label: this.intl.t('pallet.ui.ledger.type'), cell: (row) => ({ text: this.typeName(row), tone: this.typeTone(row) }) },
            { id: 'reference', label: this.intl.t('pallet.ui.ledger.reference') },
            {
                id: 'product',
                label: this.intl.t('pallet.ui.ledger.product'),
                cell: (row) => ({ text: row.product ?? this.intl.t('pallet.ui.ledger.deleted-product'), strong: Boolean(row.product), muted: !row.product }),
            },
            { id: 'sku', label: this.intl.t('pallet.ui.ledger.sku'), hidden: true, cell: text('sku', { mono: true }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.ledger.warehouse'), cell: text('warehouse') },
            { id: 'location', label: this.intl.t('pallet.ui.ledger.location'), cell: text('location', { mono: true }) },
            { id: 'lot', label: this.intl.t('pallet.ui.ledger.lot'), cell: text('lot', { mono: true }) },
            { id: 'reason', label: this.intl.t('pallet.ui.ledger.reason'), hidden: true, cell: text('reason') },
            { id: 'by', label: this.intl.t('pallet.ui.ledger.by'), cell: text('by') },
            {
                id: 'change',
                label: this.intl.t('pallet.ui.ledger.change'),
                align: 'r',
                cell: (row) => ({ text: this.f.signed(row.quantity), class: ['reserved', 'released'].includes(row.type) ? 'pk-muted' : this.changeTone(row.quantity) }),
            },
            { id: 'balance', label: this.intl.t('pallet.ui.ledger.balance'), align: 'r', cell: (row) => ({ text: this.f.num(row.balance, '—'), muted: row.balance === null }) },
        ];
    }

    get days() {
        const days = [];
        (this.rows ?? []).forEach((row) => {
            const key = format(new Date(row.at), 'yyyy-MM-dd');
            if (days.at(-1)?.key !== key) {
                days.push({ key, label: this.f.fullDate(row.at), rows: [] });
            }
            days.at(-1).rows.push(row);
        });
        return days;
    }

    get note() {
        const { no_balance: none, balance_from: from } = this.counts;
        return none && from
            ? this.intl.t('pallet.ui.ledger.balance-is-the-stock-rows-on', { count: none, date: this.f.date(from) })
            : this.intl.t('pallet.ui.ledger.balance-is-the-stock-rows-on-2');
    }

    get totals() {
        return this.meta?.totals;
    }

    open(row) {
        this.state.open = row.id;
    }

    /** The trail J and K walk is by movement id. */
    idOf(row) {
        return row.id;
    }

    get columnCount() {
        return this.shownColumns.length + 1;
    }

    onlyProduct = (row) => this.go({ row: '', product: row.product_id ?? row.product_uuid, pair: '', page: 1 });
    openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id);

    reconcile = () => this.openRoute('inventory.reconcile');

    export = async () => {
        if (!(await this.act('export', () => this.api.download('stock-ledger/export', this.scope, { fileName: 'movements.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
