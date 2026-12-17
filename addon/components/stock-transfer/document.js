import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import TransferWords from '../../utils/transfer-words';
import { transfer } from '../../utils/pk-open';

const CANCELS = ['draft', 'pending', 'approved', 'in_transit'];

/**
 * A transfer from draft to closed. What it asks for next (approve, pick and ship, receive, resolve) is the part drawn
 * in the middle; that part hands its buttons to the head through `stage`.
 */
export default class StockTransferDocumentComponent extends PkDocBase {
    icon = 'truck';
    topic = 'transfers';
    listRoute = 'operations.transfers';
    route = 'operations.transfers.details';
    words = new TransferWords(this.intl);

    @tracked stage = null;
    @tracked isReceiving = false;

    async load() {
        await this.read('record', async () => this.first() ?? this.api.get(`transfers/${this.id}`));
    }

    /** After a step the server answers with the whole document. */
    take(record) {
        this.record = record;
        this.api.changed('transfers', 'stock', 'reservations', 'adjustments');
    }

    get title() {
        return this.record?.number ?? '';
    }

    get mode() {
        const { state, open = [] } = this.record ?? {};
        if (state === 'draft' || state === 'pending') {
            return 'before';
        }
        if (state === 'approved') {
            return 'pick';
        }
        if (this.isReceiving && (state === 'in_transit' || state === 'discrepancy')) {
            return 'receive';
        }
        return state === 'in_transit' ? 'transit' : open.length ? 'resolve' : 'done';
    }

    get badges() {
        const { record } = this;
        if (!record) {
            return [];
        }
        const old = record.is_old && record.open.length > 0;
        const states = {
            old: () => ({ text: this.intl.t('pallet.ui.transfers.completed'), tone: 'pk-ok', dot: true }),
            receive: () => ({ text: this.intl.t('pallet.ui.transfers.receiving'), tone: 'pk-info', dot: true }),
            resolve: () => ({ text: this.intl.t('pallet.ui.transfers.received'), tone: 'pk-ok', dot: true }),
        };
        const state = (states[old ? 'old' : this.mode] ?? (() => this.words.state(record)))();
        return [
            state,
            ...(record.type === 'standard' ? [] : [this.words.type(record)]),
            ...(old
                ? [{ text: this.intl.t('pallet.ui.transfers.received-of-shipped-received', { received: this.f.num(record.received), shipped: this.f.num(record.shipped) }), tone: 'pk-crit' }]
                : []),
            ...(!old && record.open.length ? [{ text: this.intl.t('pallet.ui.transfers.n-to-resolve', { n: record.open.length }), tone: 'pk-crit' }] : []),
            ...(record.late ? [{ text: this.intl.t('pallet.ui.transfers.late'), tone: 'pk-crit' }] : []),
            ...(this.stage?.badges ?? []),
        ];
    }

    get facts() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        const who = (person, at) => [person?.name, at && f.when(at)].filter(Boolean).join(' · ');
        return [
            { text: `${record.from?.name ?? '—'} → ${record.to?.name ?? '—'}` },
            { text: this.intl.t('pallet.ui.transfers.n-lines', { n: record.lines }) },
            { text: this.intl.t('pallet.ui.transfers.n-units', { n: record.units }) },
            ...(record.state === 'approved' && record.approved_at
                ? [{ text: this.intl.t('pallet.ui.transfers.approved-by-who', { who: who(record.approved_by, record.approved_at) }) }]
                : []),
            ...(record.received_at ? [{ text: this.intl.t('pallet.ui.transfers.received-by-who', { who: who(record.received_by, record.received_at) }) }] : []),
            ...(record.reference ? [{ text: record.reference }] : []),
            ...(record.return_of ? [{ text: this.intl.t('pallet.ui.transfers.return-of-number', { number: record.return_of.transfer_number }) }] : []),
        ];
    }

    get actions() {
        const { record, stage } = this;
        if (!record) {
            return [];
        }
        return [...(['draft', 'pending'].includes(record.state) ? [{ label: this.intl.t('pallet.ui.transfers.edit'), icon: 'pencil', run: this.edit }] : []), ...(stage?.actions ?? [])];
    }

    get menu() {
        const { record } = this;
        if (!record) {
            return [];
        }
        return [
            { label: this.intl.t('pallet.ui.transfers.print-transfer-slip'), icon: 'printer', run: () => this.print('slip') },
            { label: this.intl.t('pallet.ui.transfers.print-pallet-labels'), icon: 'barcode', run: () => this.print('labels') },
            { label: this.intl.t('pallet.ui.transfers.copy-number'), icon: 'copy', run: () => this.copy(record.number) },
            ...(record.order ? [{ label: this.intl.t('pallet.ui.transfers.order-id', { id: record.order.id }), icon: 'truck', run: this.openOrder }] : []),
            ...(CANCELS.includes(record.state) ? [{ rule: true }, { label: this.intl.t('pallet.ui.transfers.cancel-transfer'), icon: 'ban', danger: true, run: this.cancel }] : []),
        ];
    }

    get figures() {
        const { record, f, mode } = this;
        if (mode === 'transit') {
            return [
                { label: this.intl.t('pallet.ui.transfers.shipped'), value: f.when(record.shipped_at), note: record.shipped_by?.name },
                {
                    label: this.intl.t('pallet.ui.transfers.eta'),
                    value: record.eta_at ? f.when(record.eta_at) : this.intl.t('pallet.ui.transfers.not-given'),
                    note: record.late ? this.intl.t('pallet.ui.transfers.late-2') : null,
                    tone: record.late ? 'pk-t-crit' : '',
                },
                { label: this.intl.t('pallet.ui.transfers.units'), value: f.num(record.shipped), note: record.packages ? `${record.packages} ${record.package_type ?? ''}` : null },
                { label: this.intl.t('pallet.ui.transfers.carrier'), value: f.text(record.carrier), note: record.tracking_number || record.order?.tracking },
            ];
        }
        if (mode === 'done' && record?.state === 'completed') {
            const good = record.received - record.damaged;
            return [
                { label: this.intl.t('pallet.ui.transfers.shipped'), value: f.num(record.shipped), note: f.when(record.shipped_at) },
                { label: this.intl.t('pallet.ui.transfers.received-good'), value: f.num(good), note: f.when(record.received_at) },
                { label: this.intl.t('pallet.ui.transfers.damaged'), value: f.num(record.damaged) },
                { label: this.intl.t('pallet.ui.transfers.written-off'), value: f.money(record.written_off, record.currency, '0'), note: record.resolution_note },
                { label: this.intl.t('pallet.ui.transfers.in-transit'), value: f.num(record.items.reduce((sum, item) => sum + item.outstanding, 0)) },
            ];
        }
        return [];
    }

    receive = () => {
        this.isReceiving = true;
    };

    stopReceiving = () => {
        this.isReceiving = false;
    };

    edit = () => transfer(this.flow, { id: this.record.public_id }, { onClose: (made) => made && this.load() });

    print = (kind) => this.flow.sheet('stock-transfer/print', { record: this.record, kind }, { width: 760, label: this.intl.t('pallet.ui.transfers.print') });

    openOrder = () => this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', this.record.order.id);

    cancel = () =>
        this.flow.dialog(
            'stock-transfer/stop',
            { record: this.record, kind: 'cancel' },
            { width: 480, label: this.intl.t('pallet.ui.transfers.cancel-transfer'), onClose: (record) => record && this.take(record) }
        );
}
