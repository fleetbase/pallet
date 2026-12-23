import f from './pk-format';

const WAVES = { pending: 'pk-neu', released: 'pk-info', in_progress: 'pk-info', done: 'pk-ok', empty: 'pk-warn', cancelled: 'pk-crit' };
const LISTS = { to_pick: 'pk-info', in_progress: 'pk-info', paused: 'pk-warn', asked: 'pk-warn', short: 'pk-warn', done: 'pk-ok', empty: 'pk-warn', cancelled: 'pk-crit' };
const STAGES = { picking: 'pk-info', to_pack: 'pk-info', packed: 'pk-info', handed: 'pk-info', stuck: 'pk-crit', shipped: 'pk-ok', delivered: 'pk-ok' };

/** How waves, pick lists, cartons and shipments read on every screen that shows one. */
export default class FulfilWords {
    constructor(intl) {
        this.intl = intl;
    }

    wave = ({ state }) => {
        const names = {
            pending: this.intl.t('pallet.ui.fulfil.pending'),
            released: this.intl.t('pallet.ui.fulfil.released'),
            in_progress: this.intl.t('pallet.ui.fulfil.in-progress'),
            done: this.intl.t('pallet.ui.fulfil.done'),
            empty: this.intl.t('pallet.ui.fulfil.empty'),
            cancelled: this.intl.t('pallet.ui.fulfil.cancelled'),
        };
        return { text: names[state] ?? f.label(state), tone: WAVES[state] ?? 'pk-neu', dot: true };
    };

    list = ({ state }) => {
        const names = {
            to_pick: this.intl.t('pallet.ui.fulfil.to-pick'),
            in_progress: this.intl.t('pallet.ui.fulfil.in-progress'),
            paused: this.intl.t('pallet.ui.fulfil.paused'),
            asked: this.intl.t('pallet.ui.fulfil.waiting-for-a-decision'),
            short: this.intl.t('pallet.ui.fulfil.short'),
            done: this.intl.t('pallet.ui.fulfil.done'),
            empty: this.intl.t('pallet.ui.fulfil.empty'),
            cancelled: this.intl.t('pallet.ui.fulfil.cancelled'),
        };
        return { text: names[state] ?? f.label(state), tone: LISTS[state] ?? 'pk-neu', dot: true };
    };

    /** Where an order is between its first stop and the customer. */
    stage = (stage) => {
        const names = {
            picking: this.intl.t('pallet.ui.fulfil.picking'),
            to_pack: this.intl.t('pallet.ui.fulfil.to-pack'),
            packed: this.intl.t('pallet.ui.fulfil.to-ship'),
            handed: this.intl.t('pallet.ui.fulfil.handed-over'),
            stuck: this.intl.t('pallet.ui.fulfil.could-not-post'),
            shipped: this.intl.t('pallet.ui.fulfil.shipped'),
            delivered: this.intl.t('pallet.ui.fulfil.delivered'),
        };
        return { text: names[stage] ?? this.intl.t('pallet.ui.fulfil.to-pick'), tone: STAGES[stage] ?? 'pk-neu', dot: true };
    };

    grouping = (grouping) =>
        ({ zone: this.intl.t('pallet.ui.fulfil.per-zone'), order: this.intl.t('pallet.ui.fulfil.per-order'), batch: this.intl.t('pallet.ui.fulfil.batch') })[grouping] ?? f.text(grouping);

    delivery = (method) =>
        ({ own_fleet: this.intl.t('pallet.ui.fulfil.own-fleet'), carrier: this.intl.t('pallet.ui.fulfil.carrier'), pickup: this.intl.t('pallet.ui.fulfil.pickup') })[method] ??
        (method ? f.label(method) : '—');

    reason = (reason) =>
        ({
            not_at_location: this.intl.t('pallet.ui.fulfil.not-at-location'),
            damaged: this.intl.t('pallet.ui.fulfil.damaged'),
            wrong_lot: this.intl.t('pallet.ui.fulfil.wrong-lot'),
            expired: this.intl.t('pallet.ui.fulfil.expired'),
            other: this.intl.t('pallet.ui.fulfil.other'),
        })[reason] ?? f.label(reason);

    priority = (value) => {
        const level = Number(value) || 5;
        return level > 6 ? this.intl.t('pallet.ui.fulfil.high') : level < 4 ? this.intl.t('pallet.ui.fulfil.low') : this.intl.t('pallet.ui.fulfil.normal');
    };

    /** Why the rules left an order out, for its badge. */
    why = ({ kind, text } = {}) => {
        const names = {
            on_hold: text ? this.intl.t('pallet.ui.fulfil.on-hold-text', { text }) : this.intl.t('pallet.ui.fulfil.on-hold'),
            on_a_list: this.intl.t('pallet.ui.fulfil.on-a-pick-list'),
            undecided: this.intl.t('pallet.ui.fulfil.backordered-undecided'),
            no_stock: this.intl.t('pallet.ui.fulfil.no-stock-to-pick'),
            ready: this.intl.t('pallet.ui.fulfil.ready-not-in-rule'),
            part: this.intl.t('pallet.ui.fulfil.only-part-can-be-picked'),
            ship_by: this.intl.t('pallet.ui.fulfil.ship-by-not-in-rule'),
            delivery: this.intl.t('pallet.ui.fulfil.delivery-not-in-rule'),
            channel: this.intl.t('pallet.ui.fulfil.channel-not-in-rule'),
            customer: this.intl.t('pallet.ui.fulfil.customer-not-in-rule'),
            priority: this.intl.t('pallet.ui.fulfil.priority-not-in-rule'),
            zones: this.intl.t('pallet.ui.fulfil.zone-not-in-rule'),
            too_many: this.intl.t('pallet.ui.fulfil.over-the-most-orders'),
            ended: this.intl.t('pallet.ui.fulfil.no-longer-open'),
        };
        const tones = { on_hold: 'pk-warn', undecided: 'pk-crit', no_stock: 'pk-crit' };
        return { text: names[kind] ?? f.label(kind), tone: tones[kind] ?? 'pk-neu' };
    };

    weight = (kg) =>
        kg === null || kg === undefined ? '—' : this.intl.t('pallet.ui.fulfil.n-kg', { n: Number(kg).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 2 }) });

    /** `40 × 30 × 30 cm`, or null for a carton nobody measured. */
    size = (box) =>
        box?.length && box?.width
            ? this.intl.t('pallet.ui.fulfil.size-cm', {
                  size: [box.length, box.width, box.height]
                      .filter(Boolean)
                      .map((side) => f.num(side))
                      .join(' × '),
              })
            : null;

    /** A zone the way a picker knows it: its code, then its name when that says more. */
    zone = (zone) => (zone ? (zone.name && zone.name !== zone.code ? `${zone.code} · ${zone.name}` : zone.code) : '—');

    /** One thing that went wrong at a stop, as a line of a feed. */
    exception = (row) => {
        const thing = row.sku ?? row.product ?? '—';
        const reason = row.reason ? this.reason(row.reason).toLowerCase() : null;
        const found = (row.replaced ?? []).map((one) =>
            this.intl.t('pallet.ui.fulfil.took-n-from-place', { n: one.units, place: one.location ?? this.intl.t('pallet.ui.fulfil.no-location') })
        );
        return {
            id: row.uuid,
            icon: row.kind === 'asked' ? 'clock' : 'warning',
            tone: 'pk-warn',
            title: [
                row.kind === 'asked'
                    ? this.intl.t('pallet.ui.fulfil.waiting-for-a-decision-n-thing', { n: row.units, thing, place: row.location ?? this.intl.t('pallet.ui.fulfil.no-location') })
                    : this.intl.t('pallet.ui.fulfil.short-n-thing-at-place', { n: row.units, thing, place: row.location ?? this.intl.t('pallet.ui.fulfil.no-location') }),
                reason,
            ]
                .filter(Boolean)
                .join(' · '),
            note: [f.time(row.at), row.by, ...found, row.count ? this.intl.t('pallet.ui.fulfil.count-number-opened', { number: row.count.number }) : null].filter(Boolean).join(' · '),
            row,
        };
    };
}
