import PkListBase from '../../utils/pk-list';
import TransferWords from '../../utils/transfer-words';
import { tracked } from '@glimmer/tracking';
import { transfer } from '../../utils/pk-open';

const FILTERS = ['warehouse', 'type', 'unexplained'];

/** Every transfer between warehouses, by where it has got to. */
export default class StockTransferListComponent extends PkListBase {
    key = 'transfers';
    endpoint = 'transfers';
    topics = ['transfers', 'stock'];
    words = new TransferWords(this.intl);

    /** The warehouse picked in the toolbar. Its id is in the URL; its name is read once. */
    @tracked place = null;

    async loadCounts() {
        this.read('counts', () => this.api.get('transfers/counts', { warehouse: this.warehouse }));
        if (this.warehouse && !this.place) {
            this.read('place', async () => {
                const { data = [] } = await this.api.get('warehouses/table', { limit: 200 });
                return data.find((row) => row.uuid === this.warehouse) ?? null;
            });
        }
    }

    get warehouse() {
        return this.filters.find((filter) => filter.field === 'warehouse')?.value ?? null;
    }

    setWarehouse = (row) => {
        this.place = row;
        const rest = this.filters.filter((filter) => filter.field !== 'warehouse');
        this.setFilters(row ? [...rest, { field: 'warehouse', op: 'is', value: row.uuid, text: row.name }] : rest);
    };

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.transfers.all'), count: views.all },
            { id: 'draft', label: this.intl.t('pallet.ui.transfers.draft'), count: views.draft },
            { id: 'pending', label: this.intl.t('pallet.ui.transfers.awaiting-approval'), count: views.pending },
            { id: 'approved', label: this.intl.t('pallet.ui.transfers.to-pick'), count: views.approved },
            { id: 'in_transit', label: this.intl.t('pallet.ui.transfers.in-transit'), count: views.in_transit },
            { id: 'discrepancy', label: this.intl.t('pallet.ui.transfers.discrepancy'), count: views.discrepancy },
            { id: 'completed', label: this.intl.t('pallet.ui.transfers.completed'), count: views.completed },
            { id: 'cancelled', label: this.intl.t('pallet.ui.transfers.cancelled'), count: views.cancelled },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.transfers.is') }];
        return [
            { key: 'warehouse', label: this.intl.t('pallet.ui.transfers.warehouse'), type: 'pick', endpoint: 'warehouses', ops: is, params: (op, value) => ({ warehouse: value }) },
            {
                key: 'type',
                label: this.intl.t('pallet.ui.transfers.type'),
                type: 'select',
                options: this.words.types.map(({ id, name }) => ({ value: id, label: name })),
                ops: is,
                params: (op, value) => ({ type: value }),
            },
            {
                key: 'unexplained',
                label: this.intl.t('pallet.ui.transfers.ended-short'),
                type: 'select',
                options: [{ value: '1', label: this.intl.t('pallet.ui.transfers.nobody-said-why') }],
                ops: is,
                params: () => ({ unexplained: 1 }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        const day = (value) => ({ text: f.date(value), muted: !value });
        return [
            { id: 'number', label: this.intl.t('pallet.ui.transfers.transfer'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'from', label: this.intl.t('pallet.ui.transfers.from'), cell: (row) => ({ text: f.text(row.from?.name) }) },
            { id: 'to', label: this.intl.t('pallet.ui.transfers.to'), cell: (row) => ({ text: f.text(row.to?.name) }) },
            { id: 'type', label: this.intl.t('pallet.ui.transfers.type'), sort: 'type', cell: (row) => this.words.type(row) },
            { id: 'lines', label: this.intl.t('pallet.ui.transfers.lines'), align: 'r', sort: 'lines', cell: (row) => ({ text: f.num(row.lines) }) },
            { id: 'units', label: this.intl.t('pallet.ui.transfers.qty'), align: 'r', sort: 'units', cell: (row) => ({ text: f.num(row.units) }) },
            { id: 'shipped_at', label: this.intl.t('pallet.ui.transfers.shipped'), sort: 'shipped_at', cell: (row) => day(row.shipped_at) },
            { id: 'eta_at', label: this.intl.t('pallet.ui.transfers.eta'), sort: 'eta_at', cell: (row) => ({ ...day(row.eta_at), class: row.late ? 'pk-t-crit' : '' }) },
            { id: 'state', label: this.intl.t('pallet.ui.transfers.status'), cell: (row) => this.words.state(row) },
            { id: 'reference', label: this.intl.t('pallet.ui.transfers.reference'), hidden: true, cell: (row) => ({ text: f.text(row.reference), muted: !row.reference }) },
            { id: 'carrier', label: this.intl.t('pallet.ui.transfers.carrier'), hidden: true, cell: (row) => ({ text: f.text(row.carrier), muted: !row.carrier }) },
            { id: 'created_at', label: this.intl.t('pallet.ui.transfers.created'), sort: 'created_at', hidden: true, cell: (row) => day(row.created_at) },
        ];
    }

    get old() {
        const { unexplained } = this.counts;
        return unexplained?.count && !this.filters.some((filter) => FILTERS.slice(2).includes(filter.field)) ? unexplained : null;
    }

    open = (row) => this.openRoute('operations.transfers.details', row.public_id);

    /** One goes straight to its document; several become the list. */
    review = () =>
        this.old.count === 1
            ? this.open({ public_id: this.old.first })
            : this.go({ view: 'all', where: JSON.stringify([...this.filters, { field: 'unexplained', op: 'is', value: '1', text: this.intl.t('pallet.ui.transfers.nobody-said-why') }]) });

    create = () => transfer(this.flow, {}, { onClose: (made) => made?.public_id && this.open(made) });

    edit = (row) => transfer(this.flow, { id: row.public_id });

    copy = async (row) => {
        await navigator.clipboard.writeText(row.number);
        this.flow.toast({ text: this.intl.t('pallet.ui.transfers.number-copied', { number: row.number }) });
    };

    isOpen = (row) => ['draft', 'pending'].includes(row.state);

    export = () => this.act('export', () => this.api.download('transfers/export', this.scope, { fileName: 'transfers.csv' }));
}
