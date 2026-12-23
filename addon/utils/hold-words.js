import f from './pk-format';

const STATES = { active: 'pk-info', expiring: 'pk-warn', stale: 'pk-crit', allocated: 'pk-vio', released: 'pk-neu', fulfilled: 'pk-ok' };

/** How a hold's state, its kind and what it is for read on every screen that shows one. */
export default class HoldWords {
    constructor(intl) {
        this.intl = intl;
    }

    state = (row) => {
        const names = {
            active: this.intl.t('pallet.ui.reservations.active'),
            expiring: this.intl.t('pallet.ui.reservations.expiring'),
            stale: row.against?.status
                ? this.intl.t('pallet.ui.reservations.stale-order-status', { status: f.label(row.against.status).toLowerCase() })
                : this.intl.t('pallet.ui.reservations.stale-order-gone'),
            allocated: this.intl.t('pallet.ui.reservations.allocated'),
            released: this.intl.t('pallet.ui.reservations.released'),
            fulfilled: this.intl.t('pallet.ui.reservations.fulfilled'),
        };
        return { text: names[row.state] ?? f.label(row.state), tone: STATES[row.state] ?? 'pk-neu', dot: true };
    };

    type = (row) => (row.type === 'soft' ? { text: this.intl.t('pallet.ui.reservations.soft'), tone: 'pk-sky' } : { text: this.intl.t('pallet.ui.reservations.hard'), tone: 'pk-neu' });

    against = ({ kind, name }) =>
        ({
            quote: this.intl.t('pallet.ui.reservations.quote-name', { name: name ?? '—' }),
            manual: this.intl.t('pallet.ui.reservations.manual-hold'),
        })[kind] ??
        name ??
        '—';

    expires = (row) =>
        row.state === 'allocated'
            ? this.intl.t('pallet.ui.reservations.until-picked')
            : row.expires_at
              ? row.state === 'expiring'
                  ? f.ago(row.expires_at)
                  : f.when(row.expires_at)
              : this.intl.t('pallet.ui.reservations.never');

    get reasons() {
        return [
            { id: 'Order already fulfilled', name: this.intl.t('pallet.ui.reservations.order-already-fulfilled') },
            { id: 'Customer cancelled', name: this.intl.t('pallet.ui.reservations.customer-cancelled') },
            { id: 'Order changed', name: this.intl.t('pallet.ui.reservations.order-changed') },
            { id: 'Expired', name: this.intl.t('pallet.ui.reservations.no-longer-needed-in-time') },
            { id: 'Other', name: this.intl.t('pallet.ui.reservations.other') },
        ];
    }

    trail = (record) => (record.trail ?? []).map((line) => ({ id: line.id, by: line.by, at: f.when(line.at), note: line.reason, ...this.event(line) }));

    event({ action, type, meta }) {
        const n = meta?.units ?? 0;
        return (
            {
                created: { title: this.intl.t('pallet.ui.reservations.n-units-held', { n }), icon: 'lock' },
                allocated: { title: this.intl.t('pallet.ui.reservations.n-put-on-list', { n, list: meta?.pick_list ?? '—' }), icon: 'list', tone: 'pk-t-info' },
                released: {
                    title: meta?.left ? this.intl.t('pallet.ui.reservations.n-let-go-left-still-held', { n, left: meta.left }) : this.intl.t('pallet.ui.reservations.released'),
                    icon: 'check',
                    tone: 'pk-t-ok',
                },
            }[type] ?? { title: f.label(String(action ?? type).toLowerCase()), icon: 'history' }
        );
    }
}
