import PkComponent, { tracked } from '../../utils/pk-component';
import { addDays, dayIn, timeIn } from '../../utils/pk-zone';
import { editZone, generateLocations } from '../../utils/pk-open';

/** The docks, their day, and the lanes stock waits in: what is at each door, what comes next, and who waits longest. */
export default class WarehouseTabDocksComponent extends PkComponent {
    @tracked body = null;
    @tracked span = 'today';
    @tracked wait = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['docks', 'stock', 'locations'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    load = async () => {
        const today = dayIn(new Date(), this.doc.record.timezone);
        const body = await this.read('body', () =>
            this.api.get(`warehouses/${this.doc.id}/docks`, { day: this.span === 'tomorrow' ? addDays(today, 1) : today, span: this.span === 'week' ? 'week' : 'day' })
        );
        if (body && !this.isDestroying) {
            this.wait = body.rules.staged_wait_hours;
        }
    };

    setSpan = (span) => {
        this.span = span;
        this.load();
    };

    get spans() {
        return [
            { id: 'today', label: this.intl.t('pallet.ui.warehousedoc.today') },
            { id: 'tomorrow', label: this.intl.t('pallet.ui.warehousedoc.tomorrow') },
            { id: 'week', label: this.intl.t('pallet.ui.warehousedoc.week') },
        ];
    }

    time = (value) => timeIn(value, this.body.timezone);

    /* ── Docks ──────────────────────────────────────────────────────────── */

    typeName = (type) =>
        ({
            leveller: this.intl.t('pallet.ui.warehousedoc.dock-leveller'),
            ground: this.intl.t('pallet.ui.warehousedoc.ground-level'),
            ramp: this.intl.t('pallet.ui.warehousedoc.ramp'),
            container: this.intl.t('pallet.ui.warehousedoc.container-door'),
        })[type] ?? this.f.label(type);
    directionName = (direction) =>
        ({ inbound: this.intl.t('pallet.ui.warehousedoc.inbound'), outbound: this.intl.t('pallet.ui.warehousedoc.outbound'), both: this.intl.t('pallet.ui.warehousedoc.both') })[direction] ??
        this.f.label(direction);

    get docks() {
        const today = dayIn(this.body.now, this.body.timezone);
        return this.body.docks.map((dock) => {
            const isOut = ['maintenance', 'closed'].includes(dock.status);
            const day = dock.next ? dayIn(dock.next.from, this.body.timezone) : null;
            return {
                ...dock,
                isOut,
                doing: dock.now ? (dock.now.direction === 'inbound' ? this.intl.t('pallet.ui.warehousedoc.unloading') : this.intl.t('pallet.ui.warehousedoc.loading')) : null,
                what: dock.now?.number ?? dock.now?.party ?? null,
                after: dock.next
                    ? [day === today ? this.time(dock.next.from) : `${this.f.date(day)} ${this.time(dock.next.from)}`, dock.next.party ?? dock.next.number].filter(Boolean).join(' · ')
                    : '—',
                state: isOut
                    ? dock.status === 'closed'
                        ? this.intl.t('pallet.ui.warehousedoc.closed')
                        : this.intl.t('pallet.ui.warehousedoc.maintenance')
                    : dock.now || dock.status === 'occupied'
                      ? this.intl.t('pallet.ui.warehousedoc.occupied')
                      : this.intl.t('pallet.ui.warehousedoc.free'),
                tone: isOut ? 'pk-warn' : dock.now || dock.status === 'occupied' ? 'pk-info' : 'pk-ok',
            };
        });
    }

    get figures() {
        const { docks, body } = this;
        const of = (way) => docks.filter((dock) => dock.direction === way).length;
        const out = docks.filter((dock) => dock.isOut);
        const { figures } = body;
        const minutes = figures.waiting ? Math.max(0, Math.round((new Date(body.now) - new Date(figures.waiting.since)) / 60000)) : 0;
        const wait =
            minutes >= 2880
                ? this.intl.t('pallet.ui.warehousedoc.days-d', { days: Math.floor(minutes / 1440) })
                : this.intl.t('pallet.ui.warehousedoc.hours-h-minutes-m', { hours: Math.floor(minutes / 60), minutes: minutes % 60 });
        const isLate = figures.waiting && body.rules.staged_wait_hours && minutes > body.rules.staged_wait_hours * 60;
        return [
            {
                label: this.intl.t('pallet.ui.warehousedoc.docks'),
                value: docks.length,
                note: docks.length
                    ? this.intl.t('pallet.ui.warehousedoc.inbound-in-outbound-out-both-both', { inbound: of('inbound'), outbound: of('outbound'), both: of('both') })
                    : this.intl.t('pallet.ui.warehousedoc.none-yet'),
            },
            { label: this.intl.t('pallet.ui.warehousedoc.occupied'), value: docks.filter((dock) => dock.now).length, note: this.intl.t('pallet.ui.warehousedoc.now-2') },
            { label: this.intl.t('pallet.ui.warehousedoc.out-of-service'), value: out.length, note: out.map((dock) => dock.number).join(', ') || this.intl.t('pallet.ui.warehousedoc.none') },
            { label: this.intl.t('pallet.ui.warehousedoc.appointments-today'), value: figures.today, note: this.intl.t('pallet.ui.warehousedoc.count-done', { count: figures.done }) },
            {
                label: this.intl.t('pallet.ui.warehousedoc.staging'),
                value: this.f.num(figures.staged),
                note: this.intl.t('pallet.ui.warehousedoc.units-in-count-lanes', { count: figures.lanes }),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.longest-wait'),
                value: figures.waiting ? wait : '—',
                note: figures.waiting?.name ?? this.intl.t('pallet.ui.warehousedoc.nothing-staged'),
                tone: isLate ? 'pk-t-crit' : '',
            },
        ];
    }

    edit = (dock) => this.flow.dialog('warehouse/dock', { warehouse: this.doc.ref, dock }, { width: 520, label: this.intl.t('pallet.ui.warehousedoc.dock') });

    patch = async (dock, values) => {
        if (await this.act('dock', () => this.api.patch(`warehouses/${this.doc.id}/docks/${dock.uuid}`, values))) {
            this.api.changed('docks', 'warehouses');
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    remove = async (dock) => {
        if (
            !(await this.flow.confirm({
                title: this.intl.t('pallet.ui.warehousedoc.delete-dock', { dock: dock.number }),
                body: this.intl.t('pallet.ui.warehousedoc.its-past-appointments-stay-in-the'),
                accept: this.intl.t('pallet.ui.warehousedoc.delete-dock-2'),
                danger: true,
                icon: 'trash',
            }))
        ) {
            return;
        }
        if (await this.act('dock', () => this.api.delete(`warehouses/${this.doc.id}/docks/${dock.uuid}`))) {
            this.api.changed('docks', 'warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.dock-deleted', { dock: dock.number }));
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /* ── The schedule ───────────────────────────────────────────────────── */

    slot = (one) => {
        const done = one.status === 'done';
        return {
            id: one.id,
            label: one.number ?? one.party ?? this.directionName(one.direction),
            from: one.arrived_at && one.status !== 'booked' ? one.arrived_at : one.from,
            to: one.departed_at ?? one.to,
            icon: done ? 'check' : one.status === 'arrived' ? (one.direction === 'inbound' ? 'inbox' : 'logout') : 'truck',
            tone: done ? 'pk-ok' : one.status === 'arrived' ? 'pk-info' : one.direction === 'inbound' ? 'pk-vio' : 'pk-sky',
            run: () => this.openSlot(one),
        };
    };

    get lanes() {
        return this.docks.map((dock) => ({
            id: dock.uuid,
            label: dock.number,
            isMono: true,
            isOff: dock.isOut,
            items: this.body.appointments.filter((one) => one.dock === dock.uuid).map(this.slot),
            note: dock.isOut ? (dock.note ? this.intl.t('pallet.ui.warehousedoc.out-of-service-note', { note: dock.note }) : this.intl.t('pallet.ui.warehousedoc.out-of-service')) : null,
        }));
    }

    get day() {
        return dayIn(this.body.from, this.body.timezone);
    }

    get isWeek() {
        return this.span === 'week';
    }

    get week() {
        return Array.from({ length: 7 }, (_, index) => addDays(this.day, index)).map((day) => ({
            day,
            label: this.f.date(day),
            booked: this.body.appointments
                .filter((one) => dayIn(one.from, this.body.timezone) === day)
                .map((one) => ({ ...this.slot(one), text: `${this.time(one.from)} ${one.dock_number ?? ''} ${one.number ?? one.party ?? ''}`.trim() })),
        }));
    }

    book = () =>
        this.flow.sheet(
            'warehouse/appointment',
            { warehouse: this.doc.ref, day: this.span === 'tomorrow' ? this.day : null },
            { width: 560, label: this.intl.t('pallet.ui.warehousedoc.book-appointment') }
        );
    openSlot = (appointment) => this.flow.sheet('warehouse/appointment', { warehouse: this.doc.ref, appointment }, { width: 560, label: this.intl.t('pallet.ui.warehousedoc.appointment') });

    /* ── Staging ────────────────────────────────────────────────────────── */

    get staging() {
        return this.body.lanes.map((lane) => ({
            ...lane,
            holds:
                lane.holding.length > 2
                    ? this.intl.t('pallet.ui.warehousedoc.names-and-count-more', { names: lane.holding.slice(0, 2).join(', '), count: lane.holding.length - 2 })
                    : lane.holding.join(', ') || this.intl.t('pallet.ui.warehousedoc.empty'),
            text: {
                free: this.intl.t('pallet.ui.warehousedoc.free'),
                waiting: this.intl.t('pallet.ui.warehousedoc.waiting'),
                loading: this.intl.t('pallet.ui.warehousedoc.loading'),
                blocked: this.intl.t('pallet.ui.warehousedoc.blocked'),
            }[lane.state],
            tone: { free: 'pk-neu', waiting: 'pk-warn', loading: 'pk-info', blocked: 'pk-crit' }[lane.state],
        }));
    }

    setLane = async (lane, dock) => {
        if (await this.act('lane', () => this.api.patch(`warehouses/${this.doc.id}/lanes/${lane.uuid}`, { dock }))) {
            this.api.changed('docks');
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    newLanes = () => {
        const zone = this.doc.info.zones.find((candidate) => candidate.type === 'staging');
        return zone ? generateLocations(this.flow, { warehouse: this.doc.ref, zone }) : editZone(this.flow, { warehouse: this.doc.ref, type: 'staging' });
    };

    /* ── Rules ──────────────────────────────────────────────────────────── */

    get rules() {
        const { rules } = this.body;
        return [
            { id: 'next_free', label: this.intl.t('pallet.ui.warehousedoc.an-appointment-with-no-dock-takes'), isOn: rules.next_free },
            {
                id: 'hold_outside_hours',
                label: this.intl.t('pallet.ui.warehousedoc.refuse-appointments-outside-operating-hours'),
                isOn: rules.hold_outside_hours,
                note: this.body.has_hours ? null : this.intl.t('pallet.ui.warehousedoc.the-warehouse-has-no-hours-yet'),
            },
            { id: 'release_lane', label: this.intl.t('pallet.ui.warehousedoc.release-an-empty-lane-when-its'), isOn: rules.release_lane },
        ];
    }

    saveRule = async (values) => {
        if (await this.act('rules', () => this.api.put(`warehouses/${this.doc.id}/settings/docks`, values))) {
            this.load();
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    toggle = (rule) => this.saveRule({ [rule.id]: !rule.isOn });
    saveWait = (event) => this.saveRule({ staged_wait_hours: event.target.value === '' ? null : Number(event.target.value) });
}
