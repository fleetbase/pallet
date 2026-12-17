import { tracked } from '@glimmer/tracking';
import PkListBase from '../../utils/pk-list';
import Purchasing from '../../utils/purchasing';
import { createPurchaseOrder } from '../../utils/pk-open';

const WITH_SUPPLIER = ['sent', 'confirmed', 'partial'];
const OPEN = ['draft', 'awaiting_approval', 'approved', ...WITH_SUPPLIER];

/** Every purchase order, in views by whose turn it is, with the next step of each one. */
export default class PurchaseOrderListComponent extends PkListBase {
    key = 'purchase-orders';
    endpoint = 'purchase-orders/table';
    topics = ['purchase-orders'];
    defaultSort = '-created';

    buying = new Purchasing(this);

    /** Orders just made from low stock, so the rows they are can be found. */
    get fresh() {
        return (this.state.fresh || '').split(',').filter(Boolean);
    }

    async loadCounts() {
        const scope = { ...this.scope, view: undefined };
        this.read('counts', () => this.api.get('purchase-orders/table/counts', scope));
    }

    get isNarrowed() {
        return Boolean(this.state.q || this.filters.length || this.view !== 'all');
    }

    get tabs() {
        const tab = (id, label) => ({ id, label, count: this.counts[id] });
        return [
            tab('to_approve', this.intl.t('pallet.ui.purchasing.to-approve')),
            tab('to_send', this.intl.t('pallet.ui.purchasing.to-send')),
            tab('awaiting_receipt', this.intl.t('pallet.ui.purchasing.awaiting-receipt')),
            tab('overdue', this.intl.t('pallet.ui.purchasing.overdue')),
            tab('partial', this.intl.t('pallet.ui.purchasing.partially-received')),
            tab('drafts', this.intl.t('pallet.ui.purchasing.drafts')),
            tab('to_close', this.intl.t('pallet.ui.purchasing.to-close')),
            tab('cancelled', this.intl.t('pallet.ui.purchasing.cancelled')),
            tab('all', this.intl.t('pallet.ui.purchasing.all')),
        ];
    }

    get columns() {
        return [
            {
                id: 'number',
                label: this.intl.t('pallet.ui.purchasing.order'),
                sort: 'number',
                cell: (row) => [{ text: row.number, mono: true, strong: true }, ...(this.fresh.includes(row.uuid) ? [{ text: this.intl.t('pallet.ui.purchasing.new'), tone: 'pk-ok' }] : [])],
            },
            {
                id: 'supplier',
                label: this.intl.t('pallet.ui.purchasing.supplier'),
                sort: 'supplier',
                cell: (row) => ({ text: row.supplier?.name ?? this.intl.t('pallet.ui.purchasing.no-supplier'), title: row.supplier?.name, muted: !row.supplier, class: 'pk-po-name' }),
            },
            {
                id: 'warehouse',
                label: this.intl.t('pallet.ui.purchasing.ship-to'),
                sort: 'warehouse',
                cell: (row) => ({ text: row.warehouse?.name ?? '—', title: row.warehouse?.name, muted: !row.warehouse, class: 'pk-po-name' }),
            },
            { id: 'status', label: this.intl.t('pallet.ui.purchasing.status'), sort: 'status', cell: (row) => this.buying.chips(row) },
            {
                id: 'source',
                label: this.intl.t('pallet.ui.purchasing.source'),
                hidden: this.view !== 'drafts' || !this.fresh.length,
                cell: (row) => ({ text: this.buying.sourceName(row.source), tone: 'pk-neu' }),
            },
            {
                id: 'next',
                label: this.intl.t('pallet.ui.purchasing.next-step'),
                cell: (row) => {
                    const { text, icon } = this.buying.nextStep(row);
                    return { text, class: icon ? `pk-po-next ${icon === 'warning' ? 'pk-po-chase' : ''}` : '' };
                },
            },
            {
                id: 'received',
                label: this.intl.t('pallet.ui.purchasing.received'),
                sort: 'received',
                cell: (row) =>
                    row.received || ['received', 'closed', 'closed_short', 'cancelled'].includes(row.status)
                        ? {
                              bar: row.ordered ? (row.received / row.ordered) * 100 : 0,
                              barTone: row.received >= row.ordered && !(row.next?.do === 'resolve') ? 'pk-ok' : 'pk-warn',
                              text: `${this.f.num(row.received)} / ${this.f.num(row.ordered)}`,
                          }
                        : { text: '—', muted: true },
            },
            {
                id: 'total',
                label: this.intl.t('pallet.ui.purchasing.total'),
                align: 'r',
                sort: 'total',
                cell: (row) => (row.currency ? { text: this.f.money(row.total, row.currency) } : { text: this.intl.t('pallet.ui.purchasing.no-currency'), muted: true }),
            },
            {
                id: 'expected',
                label: this.intl.t('pallet.ui.purchasing.expected'),
                sort: 'expected',
                cell: (row) => ({
                    text: this.f.fullDate(row.expected_at),
                    muted: !row.expected_at,
                    strong: row.badges.includes('late'),
                    class: row.badges.includes('late') ? 'pk-t-crit' : '',
                }),
            },
            { id: 'owner', label: this.intl.t('pallet.ui.purchasing.owner'), hidden: true, cell: (row) => ({ text: row.owner?.name ?? '—', muted: !row.owner }) },
            { id: 'lines', label: this.intl.t('pallet.ui.purchasing.lines'), align: 'r', hidden: true, cell: (row) => ({ text: this.f.num(row.lines) }) },
            { id: 'created', label: this.intl.t('pallet.ui.purchasing.created'), sort: 'created', hidden: true, cell: (row) => ({ text: this.f.date(row.created_at) }) },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.purchasing.is') }];
        const pick = (key, label, endpoint) => ({ key, label, type: 'pick', endpoint, ops: is, params: (op, value) => ({ [key]: value }) });
        return [
            pick('supplier', this.intl.t('pallet.ui.purchasing.supplier'), 'purchase-orders/suppliers'),
            pick('warehouse', this.intl.t('pallet.ui.purchasing.ship-to'), 'warehouses'),
            {
                key: 'expected',
                label: this.intl.t('pallet.ui.purchasing.expected'),
                type: 'date',
                ops: [
                    { id: 'before', label: this.intl.t('pallet.ui.purchasing.on-or-before') },
                    { id: 'after', label: this.intl.t('pallet.ui.purchasing.on-or-after') },
                ],
                params: (op, value) => ({ [op === 'before' ? 'expected_to' : 'expected_from']: value }),
            },
            pick('owner', this.intl.t('pallet.ui.purchasing.owner'), 'purchase-orders/buyers'),
            {
                key: 'source',
                label: this.intl.t('pallet.ui.purchasing.source'),
                type: 'select',
                options: ['manual', 'low_stock', 'duplicate', 'api'].map((value) => ({ value, label: this.buying.sourceName(value) })),
                ops: is,
                params: (op, value) => ({ source: value }),
            },
        ];
    }

    /* ── Foot ───────────────────────────────────────────────────────────── */

    get openValue() {
        return (this.meta?.values ?? []).map((row) => this.f.money(row.value, row.currency)).join(' + ');
    }

    @tracked hasRoom = null;

    get isRoomy() {
        return Boolean(this.hasRoom ?? this.currentUser.getOption?.('pallet-po-roomy', false));
    }

    setRoom = (hasRoom) => {
        this.currentUser.setOption?.('pallet-po-roomy', hasRoom);
        this.hasRoom = hasRoom;
    };

    /* ── Actions ────────────────────────────────────────────────────────── */

    open = (row) => this.buying.open(row);
    create = () => createPurchaseOrder(this.flow, {}, { width: 1180 });
    fromLowStock = () => this.buying.sheet('reorder', {}, { label: this.intl.t('pallet.ui.purchasing.create-purchase-orders-from-low-stock') });
    settings = () => this.openRoute('orders.purchasing');

    isWithSupplier = (row) => WITH_SUPPLIER.includes(row.status);
    canReceive = (row) => ['approved', ...WITH_SUPPLIER].includes(row.status) && row.outstanding > 0;
    canEdit = (row) => ['draft', 'approved', ...WITH_SUPPLIER].includes(row.status) && row.revision_state !== 'awaiting';
    canCancel = (row) => OPEN.includes(row.status) && !row.received;
    isDraft = (row) => row.status === 'draft';
    doNext = (row) => this.buying.act(row);
    hasNext = (row) => Boolean(row.next?.do) && row.next.do !== 'approve';

    get remindable() {
        return this.pickedRows.filter((row) => this.isWithSupplier(row));
    }

    get movable() {
        return this.pickedRows.filter((row) => OPEN.includes(row.status));
    }

    get submittable() {
        return this.pickedRows.filter((row) => row.status === 'draft' && row.lines);
    }

    submitPicked = async () => {
        const answer = await this.act('submit', () => this.api.post('purchase-orders/submit', { ids: this.submittable.map((row) => row.uuid) }));
        if (answer) {
            this.clearPicked();
            this.api.changed('purchase-orders');
        }
        this.flow.toast(answer ? this.intl.t('pallet.ui.purchasing.count-orders-submitted', { count: answer.orders.length }) : { text: this.error, tone: 'crit' });
    };

    export = async () => {
        const scope = this.pickedIds.length && !this.pickedAll ? { ids: this.pickedIds } : this.scope;
        if (!(await this.act('export', () => this.api.download('purchase-orders/table/export', scope, { fileName: 'purchase-orders.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /** R receives the order of the row in focus. */
    onKey = (event) => {
        const line = event.target.closest?.('tbody > tr');
        if (event.key?.toLowerCase() !== 'r' || event.target !== line || event.metaKey || event.ctrlKey || event.altKey) {
            return;
        }
        const row = this.rows[[...line.parentNode.children].indexOf(line)];
        if (row && this.canReceive(row)) {
            event.preventDefault();
            this.buying.receive(row);
        }
    };
}
