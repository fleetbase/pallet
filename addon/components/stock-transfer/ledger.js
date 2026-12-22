import PkComponent, { tracked } from '../../utils/pk-component';

/** What a transfer wrote, one table for each warehouse. Transit losses sit with the destination. */
export default class StockTransferLedgerComponent extends PkComponent {
    @tracked body = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['transfers'], () => this.load());
    }

    load() {
        return this.read('body', () => this.api.get(`transfers/${this.args.record.public_id}/ledger`));
    }

    kind(row) {
        const isOut = row.quantity < 0;
        const names = {
            transferred: { text: isOut ? this.intl.t('pallet.ui.transfers.transfer-out') : this.intl.t('pallet.ui.transfers.transfer-in'), tone: 'pk-vio' },
            reserved: { text: this.intl.t('pallet.ui.transfers.reserved'), tone: 'pk-info' },
            released: { text: this.intl.t('pallet.ui.transfers.released'), tone: 'pk-info' },
            transit_loss: { text: this.intl.t('pallet.ui.transfers.transit-loss'), tone: 'pk-crit' },
            adjusted: { text: this.f.label(row.sub) === '—' ? this.intl.t('pallet.ui.transfers.adjusted') : this.f.label(row.sub), tone: 'pk-neu' },
        };
        return names[row.type] ?? { text: this.f.label(row.type), tone: 'pk-neu' };
    }

    get sides() {
        const { from, to } = this.args.record;
        const rows = (this.body?.rows ?? []).map((row) => ({
            ...row,
            kind: this.kind(row),
            change: ['reserved', 'released'].includes(row.type) ? this.intl.t('pallet.ui.transfers.n-held', { n: this.f.num(Math.abs(row.quantity)) }) : this.f.signed(row.quantity),
            tone: ['reserved', 'released'].includes(row.type) ? 'pk-muted' : row.quantity < 0 ? 'pk-t-crit' : 'pk-t-ok',
            place: row.side === 'transit' ? this.intl.t('pallet.ui.transfers.in-transit') : (row.location ?? this.intl.t('pallet.ui.transfers.unbinned')),
            left: row.balance === null || row.balance === undefined ? '—' : this.f.num(row.balance),
        }));
        return [
            { id: 'from', warehouse: from, rows: rows.filter((row) => row.side === 'from') },
            { id: 'to', warehouse: to, rows: rows.filter((row) => row.side !== 'from') },
        ];
    }

    openLedger = (warehouse) =>
        this.openRoute('inventory.movements', { queryParams: { where: JSON.stringify([{ field: 'warehouse', op: 'is', value: warehouse.uuid, text: warehouse.name }]) } });
}
