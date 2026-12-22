import PkListBase from '../../utils/pk-list';
import HoldWords from '../../utils/hold-words';
import { allocateHold, hold, openDocument, releaseHold } from '../../utils/pk-open';

/** Units kept for somebody, by state: for whom, until when, and which of them outlived what they were for. */
export default class InventoryHoldListComponent extends PkListBase {
    key = 'holds';
    endpoint = 'holds';
    topics = ['holds', 'stock'];
    words = new HoldWords(this.intl);

    constructor() {
        super(...arguments);
        const { open } = this.state;
        if (open) {
            Promise.resolve().then(() => !this.isDestroying && this.openId(open));
        }
    }

    async loadCounts() {
        this.read('counts', () => this.api.get('holds/counts', { warehouse: this.valueOf('warehouse'), product: this.valueOf('product') }));
    }

    valueOf(key) {
        return this.filters.find((filter) => filter.field === key)?.value;
    }

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.reservations.all'), count: views.all },
            { id: 'active', label: this.intl.t('pallet.ui.reservations.active'), count: views.active },
            { id: 'expiring', label: this.intl.t('pallet.ui.reservations.expiring-in-24-h'), count: views.expiring },
            { id: 'stale', label: this.intl.t('pallet.ui.reservations.stale'), count: views.stale },
            { id: 'allocated', label: this.intl.t('pallet.ui.reservations.allocated'), count: views.allocated },
            { id: 'released', label: this.intl.t('pallet.ui.reservations.released'), count: views.released },
            { id: 'fulfilled', label: this.intl.t('pallet.ui.reservations.fulfilled'), count: views.fulfilled },
        ];
    }

    get fields() {
        const ops = [{ id: 'is', label: this.intl.t('pallet.ui.reservations.is') }];
        return [
            { key: 'warehouse', label: this.intl.t('pallet.ui.reservations.warehouse'), type: 'pick', endpoint: 'warehouses', ops, params: (op, value) => ({ warehouse: value }) },
            { key: 'product', label: this.intl.t('pallet.ui.reservations.product'), type: 'pick', endpoint: 'products', ops, params: (op, value) => ({ product: value }) },
            {
                key: 'type',
                label: this.intl.t('pallet.ui.reservations.type'),
                type: 'select',
                options: ['hard', 'soft'].map((type) => ({ value: type, label: this.words.type({ type }).text })),
                ops,
                params: (op, value) => ({ type: value }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        return [
            { id: 'number', label: this.intl.t('pallet.ui.reservations.reservation'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'product', label: this.intl.t('pallet.ui.reservations.product'), cell: (row) => ({ text: f.text(row.product?.name), icon: 'box', photo: row.product?.photo }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.reservations.warehouse'), cell: (row) => ({ text: f.text(row.warehouse?.name) }) },
            {
                id: 'lot',
                label: this.intl.t('pallet.ui.reservations.lot'),
                cell: (row) =>
                    row.lot
                        ? { text: row.lot.number, mono: true }
                        : { text: row.any_lot && ['active', 'expiring'].includes(row.state) ? this.intl.t('pallet.ui.reservations.any') : '—', muted: true },
            },
            { id: 'quantity', label: this.intl.t('pallet.ui.reservations.qty'), align: 'r', sort: 'quantity', cell: (row) => ({ text: f.num(row.quantity) }) },
            {
                id: 'against',
                label: this.intl.t('pallet.ui.reservations.against'),
                cell: (row) => ({ text: this.words.against(row.against), mono: ['sales-order', 'transfer'].includes(row.against.kind), muted: row.against.kind === 'manual' }),
            },
            { id: 'type', label: this.intl.t('pallet.ui.reservations.type'), cell: (row) => this.words.type(row) },
            {
                id: 'expires_at',
                label: this.intl.t('pallet.ui.reservations.expires'),
                sort: 'expires_at',
                cell: (row) => ({ text: this.words.expires(row), strong: row.state === 'expiring', muted: !row.expires_at || row.state === 'allocated' }),
            },
            { id: 'state', label: this.intl.t('pallet.ui.reservations.status'), cell: (row) => this.words.state(row) },
            { id: 'location', label: this.intl.t('pallet.ui.reservations.location'), hidden: true, cell: (row) => ({ text: row.location ?? '—', mono: Boolean(row.location) }) },
            { id: 'note', label: this.intl.t('pallet.ui.reservations.note'), hidden: true, cell: (row) => ({ text: f.text(row.note) }) },
            { id: 'created_at', label: this.intl.t('pallet.ui.reservations.reserved'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.when(row.created_at) }) },
        ];
    }

    get reserved() {
        return this.counts.reserved ?? [];
    }

    isLive = (row) => ['active', 'expiring', 'stale', 'allocated'].includes(row.state);

    canAllocate = (row) => ['active', 'expiring'].includes(row.state);

    /** Opening a hold shows it with its trail; one that is still on can be let go from there. */
    open = (row) => this.openId(row.public_id);

    openId(id) {
        this.state.open = id;
        releaseHold(this.flow, { id }, { onClose: () => !this.isDestroying && (this.state.open = '') });
    }

    allocate = (row) => allocateHold(this.flow, { id: row.public_id });

    create = () => hold(this.flow, {});

    openAgainst = (row) => openDocument(this, row.against);

    openList = (row) => openDocument(this, { kind: 'pick-list', id: row.pick_list.id });

    releasePicked = () =>
        this.flow.dialog('inventory/hold-release-many', { rows: this.pickedRows.filter(this.isLive) }, { width: 520, label: this.intl.t('pallet.ui.reservations.release-reservations') });

    get livePicked() {
        return this.pickedRows.filter(this.isLive).length;
    }

    copy = async (row) => {
        await navigator.clipboard.writeText(row.number);
        this.flow.toast({ text: this.intl.t('pallet.ui.reservations.number-copied', { number: row.number }) });
    };

    export = () => this.act('export', () => this.api.download('holds/export', this.scope, { fileName: 'reservations.csv' }));
}
