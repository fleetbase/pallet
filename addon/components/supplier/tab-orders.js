import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

const ENDED = ['received', 'closed', 'closed_short', 'cancelled'];

/** The orders with a supplier, what each needs next, and the ones that forgot to name it. */
export default class SupplierTabOrdersComponent extends PkComponent {
    @tracked body = null;
    @tracked view = 'all';

    buying = new Purchasing(this);

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['suppliers', 'purchase-orders'], this.load);
    }

    get record() {
        return this.args.doc.record;
    }

    load = () => this.read('body', () => this.api.get(`suppliers/${this.record.uuid}/orders`, { view: this.view }));

    show = (view) => {
        this.view = view;
        this.load();
    };

    get views() {
        const { counts = {} } = this.body ?? {};
        return [
            { id: 'open', label: this.intl.t('pallet.ui.suppliers.open') },
            { id: 'to_close', label: this.intl.t('pallet.ui.suppliers.to-close') },
            { id: 'closed', label: this.intl.t('pallet.ui.suppliers.closed') },
            { id: 'cancelled', label: this.intl.t('pallet.ui.suppliers.cancelled') },
            ...(counts.drafts ? [{ id: 'drafts', label: this.intl.t('pallet.ui.suppliers.drafts') }] : []),
            { id: 'all', label: this.intl.t('pallet.ui.suppliers.all') },
        ].map((view) => ({ ...view, count: counts[view.id] ?? 0 }));
    }

    get rows() {
        return (this.body?.rows ?? []).map((row) => {
            const step = this.buying.nextStep(row);
            const hasBar = Boolean(row.received) || ENDED.includes(row.status);
            return {
                ...row,
                step,
                chips: this.buying.chips(row),
                isChase: step.icon === 'warning',
                bar: hasBar ? (row.ordered ? (row.received / row.ordered) * 100 : 0) : null,
                barTone: row.status === 'cancelled' ? '' : row.received >= row.ordered ? 'pk-ok' : 'pk-warn',
                receivedText: hasBar ? `${this.f.num(row.received)} / ${this.f.num(row.ordered)}` : '—',
            };
        });
    }

    open = (row) => this.openRoute('orders.purchase-orders.details', row.public_id);
    move = (row) => this.buying.act(row);

    /* ── Orders that name nobody ────────────────────────────────────────── */

    get orphans() {
        const { orders = [], skus = [] } = this.body?.unassigned ?? {};
        return orders.length
            ? this.intl.t('pallet.ui.suppliers.count-open-orders-name-no-supplier', {
                  count: orders.length,
                  orders: few(orders.map((order) => order.number)),
                  name: this.record.name,
                  skus: few(skus),
              })
            : null;
    }

    assign = async () => {
        const { orders } = this.body.unassigned;
        const done = await this.act('assign', () => this.api.post(`suppliers/${this.record.uuid}/orders/assign`, { ids: orders.map((order) => order.uuid) }));
        if (done) {
            this.api.changed('suppliers', 'purchase-orders');
            this.flow.toast(this.intl.t('pallet.ui.suppliers.count-orders-assigned-to-name', { count: orders.length, name: this.record.name }));
        }
    };
}

/** The first three, and how many more. */
function few(list) {
    return list.length > 4 ? `${list.slice(0, 3).join(', ')} +${list.length - 3}` : list.join(', ');
}
