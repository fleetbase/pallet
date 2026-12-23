import PkComponent, { tracked } from '../../utils/pk-component';

/** Leads with what is wrong and its fix, then the place, how full it is, its numbers, hours and what is waiting. */
export default class WarehouseTabOverviewComponent extends PkComponent {
    @tracked days = 90;
    @tracked numbers = null;

    constructor() {
        super(...arguments);
        this.count();
        this.listen(['stock', 'warehouses'], () => this.count());
    }

    get doc() {
        return this.args.doc;
    }

    get record() {
        return this.doc.record;
    }

    get info() {
        return this.doc.info;
    }

    count() {
        return this.read('numbers', () => this.api.get(`warehouses/${this.doc.id}/performance`, { days: this.days }));
    }

    setDays = (days) => {
        this.days = days;
        this.count();
    };

    /* ── Needs attention ────────────────────────────────────────────────── */

    get gaps() {
        const { doc, record, info } = this;
        const { figures: f, sums } = info;
        const { place } = record;
        const missing = [
            !info.docks && this.intl.t('pallet.ui.warehousedoc.docks-2'),
            !record.has_hours && this.intl.t('pallet.ui.warehousedoc.operating-hours-2'),
            !record.manager && this.intl.t('pallet.ui.warehousedoc.manager-2'),
        ].filter(Boolean);
        const first = (value) => this.f.date(value);
        return [
            f.unbinned > 0 && {
                id: 'unbinned',
                tone: 'warn',
                title: this.intl.t('pallet.ui.warehousedoc.units-units-have-no-location', { units: this.f.num(f.unbinned) }),
                note: this.intl.t('pallet.ui.warehousedoc.count-stock-rows-received-from-to', { count: f.unbinned_rows, from: first(f.unbinned_first), to: first(f.unbinned_last) }),
                label: this.intl.t('pallet.ui.warehousedoc.put-away'),
                primary: true,
                run: () => doc.putAway(),
            },
            !record.point && {
                id: 'place',
                tone: 'warn',
                title: place ? this.intl.t('pallet.ui.warehousedoc.its-place-is-not-on-the') : this.intl.t('pallet.ui.warehousedoc.it-has-no-address'),
                note:
                    place && !place.city && !place.country
                        ? this.intl.t('pallet.ui.warehousedoc.no-street-city-or-country')
                        : this.intl.t('pallet.ui.warehousedoc.routing-and-the-map-leave-it'),
                label: this.intl.t('pallet.ui.warehousedoc.fix-address'),
                run: () => doc.edit('address'),
            },
            !f.capacity && {
                id: 'capacity',
                tone: 'warn',
                title: this.intl.t('pallet.ui.warehousedoc.no-capacity'),
                note: this.intl.t('pallet.ui.warehousedoc.utilisation-cant-be-worked-out'),
                label: sums.locations ? this.intl.t('pallet.ui.warehousedoc.sum-from-locations') : this.intl.t('pallet.ui.warehousedoc.set-capacity'),
                run: sums.locations ? this.sumLocations : this.editCapacity,
            },
            sums.warehouse > 0 &&
                record.capacity_from === 'set' &&
                sums.locations > sums.warehouse && {
                    id: 'sums',
                    tone: 'neu',
                    title: this.intl.t('pallet.ui.warehousedoc.its-locations-hold-more-than-its'),
                    note: this.intl.t('pallet.ui.warehousedoc.locations-against-warehouse', { locations: this.f.num(sums.locations), warehouse: this.f.num(sums.warehouse) }),
                    label: this.intl.t('pallet.ui.warehousedoc.edit-capacity'),
                    run: this.editCapacity,
                },
            f.blocked > 0 && {
                id: 'blocked',
                tone: 'warn',
                title: this.intl.t('pallet.ui.warehousedoc.count-locations-are-blocked', { count: f.blocked }),
                label: this.intl.t('pallet.ui.warehousedoc.show'),
                run: () => doc.goTab('structure'),
            },
            f.low_pick.length > 0 && {
                id: 'pick',
                tone: 'warn',
                title: this.intl.t('pallet.ui.warehousedoc.count-pick-locations-are-under-the', { count: f.low_pick.length }),
                note: f.low_pick.slice(0, 3).join(', '),
                label: this.intl.t('pallet.ui.warehousedoc.show'),
                run: () => doc.goTab('structure'),
            },
            missing.length > 0 && {
                id: 'setup',
                tone: 'neu',
                title: this.intl.t('pallet.ui.warehousedoc.still-missing-list', { list: new Intl.ListFormat('en', { type: 'unit' }).format(missing) }),
                label: this.intl.t('pallet.ui.warehousedoc.set-up'),
                run: () => (!record.has_hours ? doc.edit('hours') : !record.manager ? doc.edit('manager') : doc.goTab('docks')),
            },
            !info.default && {
                id: 'default',
                tone: 'neu',
                title: this.intl.t('pallet.ui.warehousedoc.no-warehouse-is-the-default'),
                note: doc.isActive ? this.intl.t('pallet.ui.warehousedoc.this-one-could-be') : null,
                label: this.intl.t('pallet.ui.warehousedoc.make-default'),
                run: doc.makeDefault,
                off: !doc.isActive,
            },
        ].filter(Boolean);
    }

    sumLocations = async () => {
        const save = (from) => this.act('capacity', () => this.api.put(`warehouses/${this.doc.id}/form`, { capacity_from: from }));
        if (!(await save('locations'))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
            return;
        }
        this.api.changed('warehouses');
        this.flow.toast({
            text: this.intl.t('pallet.ui.warehousedoc.capacity-now-follows-the-locations'),
            action: { label: this.intl.t('pallet.ui.warehousedoc.undo'), fn: async () => (await save('set')) && this.api.changed('warehouses') },
        });
    };

    editCapacity = () =>
        this.flow.dialog(
            'warehouse/capacity',
            { warehouse: this.record, sums: this.info.sums, unit: this.info.figures.unit },
            { width: 480, label: this.intl.t('pallet.ui.warehousedoc.edit-capacity') }
        );

    /* ── Cards ──────────────────────────────────────────────────────────── */

    get address() {
        const { place } = this.record;
        const value = (text) => this.f.text(text);
        return [
            { label: this.intl.t('pallet.ui.warehousedoc.street'), value: value([place?.street1, place?.street2].filter(Boolean).join(', ')) },
            { label: this.intl.t('pallet.ui.warehousedoc.building'), value: value(place?.building) },
            { label: this.intl.t('pallet.ui.warehousedoc.city'), value: value(place?.city) },
            { label: this.intl.t('pallet.ui.warehousedoc.postal-code'), value: value(place?.postal_code) },
            { label: this.intl.t('pallet.ui.warehousedoc.country'), value: value(place?.country) },
            { label: this.intl.t('pallet.ui.warehousedoc.coordinates'), value: this.record.point ? `${this.record.point.lat}, ${this.record.point.lng}` : place ? '0, 0' : '—' },
            { label: this.intl.t('pallet.ui.warehousedoc.time-zone'), value: value(this.record.timezone) },
            { label: this.intl.t('pallet.ui.warehousedoc.place'), value: value(place?.public_id), mono: true },
        ];
    }

    get zones() {
        const { zones, no_zone: loose, figures } = this.info;
        const row = (id, name, type, locations, capacity, used) => {
            const level = capacity > 0 ? (used / capacity) * 100 : null;
            return { id, name, type, locations, capacity, used, level, text: this.f.pct(level), tone: level > 100 ? 'pk-crit' : level > 90 ? 'pk-warn' : '' };
        };
        return [
            ...zones.map((zone) => ({ ...row(zone.uuid, zone.code || zone.name, zone.type, zone.locations, zone.capacity, zone.used), isZone: true })),
            ...(loose.locations ? [row('none', this.intl.t('pallet.ui.warehousedoc.no-zone'), null, loose.locations, loose.capacity, loose.used)] : []),
            ...(figures.unbinned ? [{ ...row('unbinned', this.intl.t('pallet.ui.warehousedoc.unbinned'), null, null, null, figures.unbinned), isLoose: true }] : []),
        ];
    }

    get days7() {
        return this.record.hours.map((day) => ({
            ...day,
            name: this.f.label(day.day).slice(0, 3),
            receiving: day.receive_from && day.receive_to ? `${day.receive_from}–${day.receive_to}` : day.open ? this.intl.t('pallet.ui.warehousedoc.all-day') : null,
        }));
    }

    get queues() {
        const names = {
            purchases: this.intl.t('pallet.ui.warehousedoc.expected-in'),
            sales: this.intl.t('pallet.ui.warehousedoc.to-ship'),
            picking: this.intl.t('pallet.ui.warehousedoc.picking'),
            transfers: this.intl.t('pallet.ui.warehousedoc.transfers'),
        };
        const kinds = { purchases: 'purchase-order', sales: 'sales-order', picking: 'pick-list', transfers: 'transfer' };
        return this.info.queues.map((queue) => ({ ...queue, name: names[queue.kind], link: queue.next ? { kind: kinds[queue.kind], id: queue.next.id } : null }));
    }

    get tiles() {
        const n = this.numbers;
        const date = (value) => this.f.date(value);
        return [
            {
                label: this.intl.t('pallet.ui.warehousedoc.receipts'),
                value: n.receipts.count,
                note: n.receipts.last ? this.intl.t('pallet.ui.warehousedoc.last-date', { date: date(n.receipts.last) }) : this.intl.t('pallet.ui.warehousedoc.none'),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.transfers-out'),
                value: n.transfers.count,
                note:
                    n.transfers.to.length === 1
                        ? this.intl.t('pallet.ui.warehousedoc.all-to-name', { name: n.transfers.to[0] })
                        : this.intl.t('pallet.ui.warehousedoc.count-to-warehouses', { count: n.transfers.to.length }),
            },
            { label: this.intl.t('pallet.ui.warehousedoc.waves-released'), value: n.waves.count, note: this.intl.t('pallet.ui.warehousedoc.count-cancelled', { count: n.waves.cancelled }) },
            { label: this.intl.t('pallet.ui.warehousedoc.counts'), value: n.counts.count, note: this.intl.t('pallet.ui.warehousedoc.count-rejected', { count: n.counts.rejected }) },
            {
                label: this.intl.t('pallet.ui.warehousedoc.dock-to-stock'),
                value: n.dock_hours === null ? '—' : this.intl.t('pallet.ui.warehousedoc.hours-h', { hours: n.dock_hours }),
                note: n.dock_hours === null ? this.intl.t('pallet.ui.warehousedoc.nothing-put-away') : this.intl.t('pallet.ui.warehousedoc.average-receipt-to-put-away'),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.put-away-backlog'),
                value: this.f.num(n.backlog.units),
                note: n.backlog.days === null ? this.intl.t('pallet.ui.warehousedoc.nothing-waiting') : this.intl.t('pallet.ui.warehousedoc.oldest-days-d', { days: n.backlog.days }),
                tone: n.backlog.units ? 'pk-t-warn' : '',
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.pick-accuracy'),
                value: this.f.pct(n.accuracy),
                note: n.accuracy === null ? this.intl.t('pallet.ui.warehousedoc.nothing-picked') : this.intl.t('pallet.ui.warehousedoc.count-lines', { count: n.picked }),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.adjustments'),
                value: n.adjustments.count,
                note: n.adjustments.count
                    ? this.intl.t('pallet.ui.warehousedoc.net-units-last-date', { units: this.f.signed(n.adjustments.net), date: date(n.adjustments.last) })
                    : this.intl.t('pallet.ui.warehousedoc.none'),
            },
        ];
    }

    get ranges() {
        return [
            { id: 30, label: this.intl.t('pallet.ui.warehousedoc.n-30-d') },
            { id: 90, label: this.intl.t('pallet.ui.warehousedoc.n-90-d') },
            { id: 365, label: this.intl.t('pallet.ui.warehousedoc.year') },
        ];
    }
}
