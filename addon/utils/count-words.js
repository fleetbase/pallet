import f from './pk-format';

const STATES = { planned: 'pk-neu', assigned: 'pk-info', counting: 'pk-info', recount: 'pk-warn', review: 'pk-warn', posted: 'pk-ok', rejected: 'pk-crit' };

/** How a count's scope, state and history read on every screen that shows one. */
export default class CountWords {
    constructor(intl) {
        this.intl = intl;
    }

    /** Money that can be less than nothing, with its sign in front of the currency. */
    worth = (value, currency) => (value === null || value === undefined ? '—' : `${value < 0 ? '−' : ''}${f.money(Math.abs(value), currency)}`);

    state = (row) => {
        const names = {
            planned: this.intl.t('pallet.ui.counts.planned'),
            assigned: this.intl.t('pallet.ui.counts.assigned'),
            counting: this.intl.t('pallet.ui.counts.counting-done-of-all', { done: f.num(row.counted), all: f.num(row.lines) }),
            recount: row.stage === 'recount_pending' ? this.intl.t('pallet.ui.counts.recount-needed') : this.intl.t('pallet.ui.counts.recount'),
            review: this.intl.t('pallet.ui.counts.review'),
            posted: row.net === null || row.net === undefined ? this.intl.t('pallet.ui.counts.posted') : this.intl.t('pallet.ui.counts.posted-net', { net: f.signed(row.net) }),
            rejected: this.intl.t('pallet.ui.counts.rejected'),
        };
        return { text: names[row.state] ?? f.label(row.state), tone: STATES[row.state] ?? 'pk-neu', dot: true };
    };

    type = (row) => {
        const names = {
            zone: this.intl.t('pallet.ui.counts.zone'),
            spot: this.intl.t('pallet.ui.counts.spot'),
            standard: this.intl.t('pallet.ui.counts.standard'),
            abc: this.intl.t('pallet.ui.counts.abc'),
        };
        return { text: names[row.type] ?? f.label(row.type), tone: row.type === 'abc' ? 'pk-vio' : 'pk-neu' };
    };

    scope = ({ kind, names = [], days } = {}) => {
        const list = names.length > 2 ? this.intl.t('pallet.ui.counts.first-and-n-more', { first: names[0], n: names.length - 1 }) : names.join(', ');
        return (
            {
                zone: this.intl.t('pallet.ui.counts.zone-list', { list }),
                class: this.intl.t('pallet.ui.counts.class-list', { list: names.join(', ') }),
                locations: list,
                products: list,
                variance: this.intl.t('pallet.ui.counts.off-last-time'),
                stale: this.intl.t('pallet.ui.counts.not-counted-in-days-days', { days: days ?? 30 }),
                rows: this.intl.t('pallet.ui.counts.chosen-stock-rows'),
                all: this.intl.t('pallet.ui.counts.whole-warehouse'),
            }[kind] || this.intl.t('pallet.ui.counts.whole-warehouse')
        );
    };

    get steps() {
        return [
            this.intl.t('pallet.ui.counts.planned'),
            this.intl.t('pallet.ui.counts.assigned'),
            this.intl.t('pallet.ui.counts.counting'),
            this.intl.t('pallet.ui.counts.recount'),
            this.intl.t('pallet.ui.counts.review'),
            this.intl.t('pallet.ui.counts.posted'),
        ];
    }

    at = (row) => ({ planned: 0, assigned: 1, counting: 2, recount: 3, review: 4, rejected: 4, posted: 5 })[row?.state] ?? 0;

    trail = (record) => (record.trail ?? []).map((line) => ({ id: line.id, by: line.by, at: f.when(line.at), note: line.reason, ...this.event(line) }));

    event({ action, type, meta }) {
        const lines = meta?.lines ?? meta?.total_items;
        return (
            {
                planned: { title: meta?.source === 'programme' ? this.intl.t('pallet.ui.counts.planned-by-the-programme') : this.intl.t('pallet.ui.counts.planned'), icon: 'calendar' },
                assigned: {
                    title: meta?.people?.length
                        ? this.intl.t('pallet.ui.counts.assigned-to-people', { people: meta.people.join(', ') })
                        : this.intl.t('pallet.ui.counts.nobody-is-assigned-any-more'),
                    icon: 'users',
                },
                started: { title: this.intl.t('pallet.ui.counts.counting-started'), icon: 'play', tone: 'pk-t-info' },
                recount:
                    action === 'Recount Needed'
                        ? { title: this.intl.t('pallet.ui.counts.n-lines-off-by-too-much', { n: lines ?? 0 }), icon: 'warning', tone: 'pk-t-warn' }
                        : { title: this.intl.t('pallet.ui.counts.n-lines-sent-to-recount', { n: lines ?? 0 }), icon: 'refresh' },
                recount_skipped: { title: this.intl.t('pallet.ui.counts.went-on-without-a-recount'), icon: 'chevron-right', tone: 'pk-t-warn' },
                completed: { title: this.intl.t('pallet.ui.counts.counted-ready-for-review'), icon: 'check' },
                revealed: { title: this.intl.t('pallet.ui.counts.expected-quantities-revealed'), icon: 'eye', tone: 'pk-t-warn' },
                approved: { title: this.intl.t('pallet.ui.counts.approved-and-posted-n-adjustments', { n: meta?.discrepancies_count ?? 0 }), icon: 'check', tone: 'pk-t-ok' },
                rejected: { title: this.intl.t('pallet.ui.counts.rejected'), icon: 'x', tone: 'pk-t-crit' },
            }[type] ?? { title: f.label(String(action ?? type).toLowerCase()), icon: 'history' }
        );
    }
}
