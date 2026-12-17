import PkComponent, { tracked } from '../../utils/pk-component';
import { adjust } from '../../utils/pk-open';
import { withStock } from '../../utils/pk-stock';

/** Each stock row's on hand against what its movements add up to, and the movements whose stock row is gone. */
export default class InventoryReconcileComponent extends withStock(PkComponent) {
    @tracked look = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'adjustments'], () => this.load());
    }

    load = async () => {
        this.loadError = null;
        await this.read('look', () => this.api.get('stock-ledger/reconcile'));
    };

    again = () => this.act('run', () => this.load());

    /** Those that disagree first. */
    get rows() {
        return [...this.look.rows].sort((one, other) => Number(Boolean(other.off)) - Number(Boolean(one.off)));
    }

    get off() {
        return this.look.rows.filter((row) => row.off !== 0);
    }

    get figures() {
        const { look, off } = this;
        const orphaned = look.orphans.reduce((sum, row) => sum + row.rows, 0);
        return [
            { label: this.intl.t('pallet.ui.ledger.stock-rows'), value: this.f.num(look.rows.length) },
            { label: this.intl.t('pallet.ui.ledger.agree'), value: this.f.num(look.rows.length - off.length), tone: 'pk-t-ok' },
            { label: this.intl.t('pallet.ui.ledger.disagree'), value: this.f.num(off.length), tone: off.length ? 'pk-t-crit' : '' },
            { label: this.intl.t('pallet.ui.ledger.movements'), value: this.f.num(look.ledger) },
            {
                label: this.intl.t('pallet.ui.ledger.left-behind'),
                value: this.f.num(orphaned),
                tone: orphaned ? 'pk-t-warn' : '',
                note: this.intl.t('pallet.ui.ledger.count-removed-stock-rows', { count: look.orphans.length }),
            },
            { label: this.intl.t('pallet.ui.ledger.their-net'), value: this.f.signed(look.orphans.reduce((sum, row) => sum + row.net, 0)), note: this.intl.t('pallet.ui.ledger.units-2') },
        ];
    }

    movesOf = (row) => row.movements.map((one) => `${this.typeName({ type: one.type, quantity: one.quantity })} ${this.f.signed(one.quantity)}`).join(' · ');
    shortId = (id) => `${id.slice(0, 8)}…`;

    /** The shelf is right and the ledger is not, or the other way round: only a person can say, so this opens the count. */
    fix = (row) =>
        adjust(this.flow, {
            product: { uuid: row.product_uuid, public_id: row.product_id, name: row.product },
            row: { uuid: row.uuid },
            preset: { type: 'correction', quantity: String(row.on_hand), reason: '', note: this.intl.t('pallet.ui.ledger.ledger-reconciliation') },
        });

    putAside = async (row) => {
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.ledger.put-these-movements-aside'),
            body: this.intl.t('pallet.ui.ledger.count-movements-of-name-whose-stock', { count: row.rows, name: row.product ?? this.intl.t('pallet.ui.ledger.a-deleted-product') }),
            accept: this.intl.t('pallet.ui.ledger.put-aside'),
            icon: 'archive',
        });
        if (!sure || !(await this.act('archive', () => this.api.post('stock-ledger/reconcile/archive', { row: row.row })))) {
            return;
        }
        const { api, flow } = this;
        api.changed('stock');
        flow.toast({
            text: this.intl.t('pallet.ui.ledger.count-movements-put-aside', { count: row.rows }),
            action: {
                label: this.intl.t('pallet.ui.ledger.undo'),
                fn: () =>
                    api
                        .post('stock-ledger/reconcile/archive', { row: row.row, restore: true })
                        .then(() => api.changed('stock'))
                        .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' })),
            },
        });
    };
}
