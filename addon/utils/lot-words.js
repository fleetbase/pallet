import f from './pk-format';

const STATES = { released: 'pk-ok', quarantine: 'pk-vio', hold: 'pk-warn', recalled: 'pk-crit' };
const SHELVES = { expired: 'pk-crit', short: 'pk-warn', soon: 'pk-warn', ok: 'pk-ok', none: 'pk-neu' };

/** How a lot's state, its shelf life and its history read on every screen that shows one. */
export default class LotWords {
    constructor(intl) {
        this.intl = intl;
    }

    get states() {
        return [
            { id: 'released', name: this.intl.t('pallet.ui.lots.released'), note: this.intl.t('pallet.ui.lots.can-be-picked-and-shipped') },
            { id: 'quarantine', name: this.intl.t('pallet.ui.lots.quarantine'), note: this.intl.t('pallet.ui.lots.waits-for-quality-control') },
            { id: 'hold', name: this.intl.t('pallet.ui.lots.on-hold'), note: this.intl.t('pallet.ui.lots.stopped-until-somebody-decides') },
            { id: 'recalled', name: this.intl.t('pallet.ui.lots.recalled'), note: this.intl.t('pallet.ui.lots.must-come-back-or-be-destroyed') },
        ];
    }

    state = (status) => ({ text: this.states.find((state) => state.id === status)?.name ?? f.label(status), tone: STATES[status] ?? 'pk-neu', dot: true });

    shelf = (shelf) => {
        const days = shelf?.days ?? 0;
        const names = {
            expired: this.intl.t('pallet.ui.lots.expired'),
            short: this.intl.t('pallet.ui.lots.days-days-left', { days }),
            soon: this.intl.t('pallet.ui.lots.days-days-left', { days }),
            ok: this.intl.t('pallet.ui.lots.days-days-left', { days }),
        };
        return { text: names[shelf?.state] ?? this.intl.t('pallet.ui.lots.no-expiry'), tone: SHELVES[shelf?.state] ?? 'pk-neu', dot: Boolean(names[shelf?.state]) };
    };

    trail = (record) => (record.trail ?? []).map((line) => ({ id: line.id, by: line.by, at: f.when(line.at), note: line.reason, ...this.event(line) }));

    event({ action, type, meta }) {
        const units = meta?.units ?? 0;
        return (
            {
                released: { title: this.intl.t('pallet.ui.lots.released'), icon: 'check', tone: 'pk-t-ok' },
                quarantine: { title: this.intl.t('pallet.ui.lots.put-in-quarantine'), icon: 'shield', tone: 'pk-t-warn' },
                held_units: { title: this.intl.t('pallet.ui.lots.n-put-in-quality-control', { n: units }), icon: 'shield', tone: 'pk-t-warn' },
                hold: { title: this.intl.t('pallet.ui.lots.put-on-hold'), icon: 'lock', tone: 'pk-t-warn' },
                recalled: { title: this.intl.t('pallet.ui.lots.recall-started'), icon: 'warning', tone: 'pk-t-crit' },
                retag: { title: this.intl.t('pallet.ui.lots.n-units-given-this-lot', { n: units }), icon: 'tag' },
                split: {
                    title: meta?.into
                        ? this.intl.t('pallet.ui.lots.n-split-off-into-lot', { n: units, lot: meta.into })
                        : this.intl.t('pallet.ui.lots.split-off-from-lot', { lot: meta?.from ?? '—' }),
                    icon: 'fork',
                },
                edit: { title: this.intl.t('pallet.ui.lots.details-changed'), icon: 'pencil' },
                certificate: { title: this.intl.t('pallet.ui.lots.certificate-added'), icon: 'inbox' },
                inspected: {
                    title: this.intl.t('pallet.ui.lots.inspected-released-released-rejected-rejected', { released: meta?.released ?? 0, rejected: meta?.rejected ?? 0 }),
                    icon: 'search',
                },
                created: { title: this.intl.t('pallet.ui.lots.lot-made'), icon: 'plus' },
                recall_notice: {
                    title: meta?.failed
                        ? this.intl.t('pallet.ui.lots.recall-notice-sent-to-sent-failed', { sent: meta?.sent ?? 0, failed: meta.failed })
                        : this.intl.t('pallet.ui.lots.recall-notice-sent-to-sent-customers', { sent: meta?.sent ?? 0 }),
                    icon: 'mail',
                    tone: meta?.failed ? 'pk-t-crit' : '',
                },
            }[type] ?? { title: f.label(String(action ?? type).toLowerCase()), icon: 'history' }
        );
    }
}
