import PkListBase from '../../utils/pk-list';
import { openDocument } from '../../utils/pk-open';

/** Units held for quality control, oldest first, and what was decided about them. */
export default class BatchQualityComponent extends PkListBase {
    key = 'quality';
    endpoint = 'lots/quality';
    topics = ['lots', 'stock'];

    async loadCounts() {
        this.read('counts', () => this.api.get('lots/quality/counts'));
    }

    get isQueue() {
        return !['released', 'rejected'].includes(this.state.view);
    }

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.lots.qc-queue'), count: views.queue },
            { id: 'released', label: this.intl.t('pallet.ui.lots.released-today'), count: views.released },
            { id: 'rejected', label: this.intl.t('pallet.ui.lots.rejected'), count: views.rejected },
        ];
    }

    get fields() {
        return [
            {
                key: 'warehouse',
                label: this.intl.t('pallet.ui.lots.warehouse'),
                type: 'pick',
                endpoint: 'warehouses',
                ops: [{ id: 'is', label: this.intl.t('pallet.ui.lots.is') }],
                params: (op, value) => ({ warehouse: value }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        const base = [
            {
                id: 'lot',
                label: this.intl.t('pallet.ui.lots.lot'),
                cell: (row) => ({ text: row.lot ?? this.intl.t('pallet.ui.lots.without-a-lot'), mono: Boolean(row.lot), strong: true, muted: !row.lot }),
            },
            { id: 'product', label: this.intl.t('pallet.ui.lots.product'), cell: (row) => ({ text: f.text(row.product?.name), icon: 'box', photo: row.product?.photo }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.lots.warehouse'), cell: (row) => ({ text: f.text(row.warehouse?.name) }) },
            {
                id: 'location',
                label: this.intl.t('pallet.ui.lots.location'),
                cell: (row) => ({ text: row.location ?? this.intl.t('pallet.ui.lots.unbinned'), mono: Boolean(row.location), muted: !row.location }),
            },
            { id: 'quantity', label: this.intl.t('pallet.ui.lots.units'), align: 'r', cell: (row) => ({ text: f.num(row.quantity) }) },
        ];
        if (!this.isQueue) {
            return [
                ...base,
                { id: 'released', label: this.intl.t('pallet.ui.lots.released'), align: 'r', cell: (row) => ({ text: f.num(row.look?.released ?? 0) }) },
                { id: 'rejected', label: this.intl.t('pallet.ui.lots.rejected'), align: 'r', cell: (row) => ({ text: f.num(row.look?.rejected ?? 0) }) },
                { id: 'by', label: this.intl.t('pallet.ui.lots.by'), cell: (row) => ({ text: f.text(row.look?.by) }) },
                { id: 'at', label: this.intl.t('pallet.ui.lots.posted'), cell: (row) => ({ text: f.when(row.look?.posted_at) }) },
            ];
        }
        return [
            ...base,
            {
                id: 'from',
                label: this.intl.t('pallet.ui.lots.from'),
                cell: (row) => ({ text: row.from?.reference ?? row.from?.reason ?? '—', mono: Boolean(row.from?.reference), muted: !row.from?.reference }),
            },
            { id: 'days', label: this.intl.t('pallet.ui.lots.waiting'), align: 'r', cell: (row) => ({ text: this.intl.t('pallet.ui.lots.n-d', { n: row.days }), strong: row.days >= 5 }) },
            {
                id: 'check',
                label: this.intl.t('pallet.ui.lots.check'),
                cell: (row) =>
                    row.returning
                        ? { text: this.intl.t('pallet.ui.lots.to-return-to-the-supplier'), tone: 'pk-warn' }
                        : row.look?.status === 'inspecting'
                          ? { text: this.intl.t('pallet.ui.lots.inspecting'), tone: 'pk-info', dot: true }
                          : { text: this.intl.t('pallet.ui.lots.waiting'), tone: 'pk-neu', dot: true },
            },
        ];
    }

    open = (row) =>
        this.flow.sheet(
            'batch/inspect',
            { id: row.uuid },
            { width: 900, label: this.intl.t('pallet.ui.lots.quality-control'), onClose: (done) => done && this.api.changed('lots', 'stock', 'locations') }
        );

    openLot = (row) => this.openRoute('inventory.batches', { queryParams: { open: row.batch_id, show: '' } });

    openSource = (row) => openDocument(this, row.from.link);

    export = () => this.act('export', () => this.api.download('lots/quality/export', this.scope, { fileName: 'quality-control.csv' }));
}
