import f from './pk-format';

const STATES = { draft: 'pk-neu', pending: 'pk-warn', approved: 'pk-info', in_transit: 'pk-info', discrepancy: 'pk-crit', completed: 'pk-ok', cancelled: 'pk-neu' };
const TYPES = { standard: 'pk-neu', replenishment: 'pk-sky', emergency: 'pk-crit' };

/** How a transfer's type, state and history read on every screen that shows one. */
export default class TransferWords {
    constructor(intl) {
        this.intl = intl;
    }

    get types() {
        return [
            { id: 'standard', name: this.intl.t('pallet.ui.transfers.standard') },
            { id: 'replenishment', name: this.intl.t('pallet.ui.transfers.replenishment') },
            { id: 'emergency', name: this.intl.t('pallet.ui.transfers.emergency') },
        ];
    }

    type = (row) => {
        return { text: this.types.find((type) => type.id === row.type)?.name ?? f.label(row.type), tone: TYPES[row.type] ?? 'pk-neu' };
    };

    state = (row) => {
        const names = {
            draft: this.intl.t('pallet.ui.transfers.draft'),
            pending: this.intl.t('pallet.ui.transfers.awaiting-approval'),
            approved: row.picking ? this.intl.t('pallet.ui.transfers.picking') : this.intl.t('pallet.ui.transfers.to-pick'),
            in_transit: this.intl.t('pallet.ui.transfers.in-transit'),
            discrepancy:
                row.received < row.shipped
                    ? this.intl.t('pallet.ui.transfers.discrepancy-received-of-shipped', { received: f.num(row.received), shipped: f.num(row.shipped) })
                    : this.intl.t('pallet.ui.transfers.discrepancy-n-units', { n: row.differences }),
            completed: row.resolution ? this.intl.t('pallet.ui.transfers.completed-with-discrepancies') : this.intl.t('pallet.ui.transfers.completed'),
            cancelled: this.intl.t('pallet.ui.transfers.cancelled'),
        };
        return { text: names[row.state] ?? f.label(row.state), tone: STATES[row.state] ?? 'pk-neu', dot: true };
    };

    get steps() {
        return [
            this.intl.t('pallet.ui.transfers.draft'),
            this.intl.t('pallet.ui.transfers.approved'),
            this.intl.t('pallet.ui.transfers.picked'),
            this.intl.t('pallet.ui.transfers.in-transit'),
            this.intl.t('pallet.ui.transfers.received'),
            this.intl.t('pallet.ui.transfers.closed'),
        ];
    }

    at = (record) => {
        return { draft: 0, pending: 1, approved: 2, in_transit: 3, discrepancy: 5, completed: 5 }[record?.state] ?? 0;
    };

    /** One line of the audit, in words. */
    trail = (record) => (record.trail ?? []).map((line) => ({ id: line.id, by: line.by, at: f.when(line.at), note: line.reason, ...this.#event(line) }));

    #event({ action, type, meta }) {
        const units = f.num(meta?.units);
        switch (type) {
            case 'draft':
                return { title: this.intl.t('pallet.ui.transfers.draft-created'), icon: 'pencil' };
            case 'line':
                return { title: this.intl.t('pallet.ui.transfers.product-from-to', { product: meta?.product, from: f.num(meta?.from), to: f.num(meta?.to) }), icon: 'pencil' };
            case 'submitted':
                return { title: this.intl.t('pallet.ui.transfers.submitted-for-approval'), icon: 'send' };
            case 'approved':
                return {
                    title: action === 'Approved Automatically' ? this.intl.t('pallet.ui.transfers.approved-on-submitting-under-the-limit') : this.intl.t('pallet.ui.transfers.approved'),
                    icon: 'check',
                    tone: 'pk-t-ok',
                };
            case 'rejected':
                return { title: this.intl.t('pallet.ui.transfers.rejected'), icon: 'x', tone: 'pk-t-warn' };
            case 'picking':
                return { title: this.intl.t('pallet.ui.transfers.picking-started'), icon: 'box' };
            case 'shipped':
                return {
                    title: meta?.units === undefined ? this.intl.t('pallet.ui.transfers.shipped') : this.intl.t('pallet.ui.transfers.shipped-units', { units }),
                    icon: 'truck',
                    tone: 'pk-t-info',
                };
            case 'dispatched':
                return { title: this.intl.t('pallet.ui.transfers.order-order-created', { order: meta?.order }), icon: 'truck' };
            case 'received':
                return {
                    title: meta?.differences
                        ? this.intl.t('pallet.ui.transfers.received-units-with-n-differences', { units, n: meta.differences })
                        : this.intl.t('pallet.ui.transfers.received-units', { units: f.num(meta?.units) }),
                    icon: 'inbox',
                    tone: meta?.differences ? 'pk-t-warn' : 'pk-t-ok',
                };
            case 'resolved':
                return {
                    title:
                        this.intl.t('pallet.ui.transfers.n-differences-resolved', { n: meta?.resolved ?? 0 }) +
                        (meta?.results?.length ? ` · ${meta.results.filter(Boolean).join(', ')}` : ''),
                    icon: 'check',
                    tone: 'pk-t-ok',
                };
            case 'cancelled':
                return { title: this.intl.t('pallet.ui.transfers.cancelled'), icon: 'ban' };
            default:
                return { title: f.label(String(action ?? type).toLowerCase()), icon: 'history' };
        }
    }
}
