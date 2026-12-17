import PkComponent from '../../utils/pk-component';

const HOLDS = ['reserved', 'released'];

/**
 * Stock movements made for an order. `@isHolds` shows what was set aside and let go too, with what was available after;
 * without it only what left or came back, with what was on hand after.
 */
export default class SalesOrderLedgerComponent extends PkComponent {
    get rows() {
        const { isHolds, rows } = this.args;
        const { f } = this;
        return rows
            .filter((row) => isHolds || !HOLDS.includes(row.type))
            .map((row) => ({
                ...row,
                name:
                    {
                        reserved: this.intl.t('pallet.ui.selling.reserved'),
                        released: this.intl.t('pallet.ui.selling.released'),
                        fulfilled_reserved: this.intl.t('pallet.ui.selling.shipped-from-hold'),
                        fulfilled: this.intl.t('pallet.ui.selling.shipped'),
                    }[row.type] ?? f.label(row.type),
                tone: row.type === 'reserved' ? 'pk-info' : 'pk-neu',
                change: row.type === 'reserved' ? f.num(row.units) : f.signed(row.units),
                changeTone: row.type === 'reserved' ? '' : row.units < 0 ? 'pk-t-crit' : 'pk-t-ok',
                after: f.num(isHolds ? row.available : row.on_hand, '—'),
            }));
    }

    get isUnchanged() {
        return this.args.isHolds && this.args.rows.every((row) => HOLDS.includes(row.type));
    }

    open = () => this.openRoute('inventory.movements', { queryParams: { q: this.args.number } });
}
