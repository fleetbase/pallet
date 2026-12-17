import PkListBase from '../../utils/pk-list';
import ReturnWords from '../../utils/return-words';
import { createReturn } from '../../utils/pk-open';

/** Every return, by what it waits for. */
export default class SalesOrderReturnListComponent extends PkListBase {
    key = 'sales-returns';
    endpoint = 'sales-returns';
    topics = ['sales-returns'];
    words = new ReturnWords(this.intl);

    loadCounts() {
        const of = (field) => this.filters.find((filter) => filter.field === field)?.value ?? null;
        return this.read('counts', () => this.api.get('sales-returns/stats', { warehouse: of('warehouse'), method_of: of('method') }));
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.fulfil.all') },
            { id: 'expected', label: this.intl.t('pallet.ui.fulfil.expected'), count: counts.expected },
            { id: 'received', label: this.intl.t('pallet.ui.fulfil.received'), count: counts.received },
            { id: 'inspecting', label: this.intl.t('pallet.ui.fulfil.inspecting'), count: counts.inspecting },
            { id: 'to_credit', label: this.intl.t('pallet.ui.fulfil.to-credit'), count: counts.to_credit },
            { id: 'closed', label: this.intl.t('pallet.ui.fulfil.closed'), count: counts.closed },
        ];
    }

    get fields() {
        const ops = [{ id: 'is', label: this.intl.t('pallet.ui.fulfil.is') }];
        return [
            {
                key: 'method',
                label: this.intl.t('pallet.ui.fulfil.method'),
                type: 'select',
                ops,
                options: ['drop_off', 'fleetops', 'carrier'].map((value) => ({ value, label: this.words.method(value) })),
                params: (op, value) => ({ method_of: value }),
            },
            { key: 'warehouse', label: this.intl.t('pallet.ui.fulfil.warehouse'), type: 'pick', endpoint: 'warehouses', ops, params: (op, value) => ({ warehouse: value }) },
        ];
    }

    get columns() {
        const { f, words } = this;
        const next = {
            expected: this.intl.t('pallet.ui.fulfil.receive'),
            received: this.intl.t('pallet.ui.fulfil.inspect'),
            inspecting: this.intl.t('pallet.ui.fulfil.inspect'),
            to_credit: this.intl.t('pallet.ui.fulfil.credit'),
        };
        return [
            { id: 'number', label: this.intl.t('pallet.ui.fulfil.return'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'order', label: this.intl.t('pallet.ui.fulfil.order'), cell: (row) => ({ text: row.order.number ?? '—', mono: true }) },
            { id: 'customer', label: this.intl.t('pallet.ui.fulfil.customer'), cell: (row) => ({ text: row.customer ?? this.intl.t('pallet.ui.fulfil.no-customer'), muted: !row.customer }) },
            { id: 'method', label: this.intl.t('pallet.ui.fulfil.method'), cell: (row) => ({ text: words.method(row.method) }) },
            { id: 'units', label: this.intl.t('pallet.ui.fulfil.expected'), align: 'r', cell: (row) => ({ text: f.num(row.units) }) },
            { id: 'received', label: this.intl.t('pallet.ui.fulfil.received'), align: 'r', cell: (row) => ({ text: f.num(row.received) }) },
            { id: 'due', label: this.intl.t('pallet.ui.fulfil.due'), sort: 'due', cell: (row) => ({ text: f.date(row.due) }) },
            { id: 'status', label: this.intl.t('pallet.ui.fulfil.status'), cell: (row) => words.state(row) },
            { id: 'next', label: this.intl.t('pallet.ui.fulfil.next'), cell: (row) => (next[row.status] ? { text: next[row.status], class: 'pk-lk' } : { text: '' }) },
            { id: 'created_at', label: this.intl.t('pallet.ui.fulfil.created'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.when(row.created_at) }) },
        ];
    }

    open = (row) => (this.args.controller.open = row.public_id);

    openOrder = (row) => this.openRoute('orders.sales-orders.details', row.order.id);

    create = () => createReturn(this.flow, {}, { onClose: (made) => made && this.open(made) });

    paper = (row) => this.act('paper', () => this.api.download(`sales-returns/${row.public_id}/pdf`, {}, { fileName: `${row.number}.pdf` }));
}
