import PkComponent, { tracked } from '../../utils/pk-component';
import { dayIn, timeIn } from '../../utils/pk-zone';

/** Books a truck at a dock, or works one that is booked: it arrives, it leaves, it is moved or called off. */
export default class WarehouseAppointmentComponent extends PkComponent {
    @tracked info = null;
    @tracked draft = this.begin();

    constructor() {
        super(...arguments);
        this.read('info', () => this.api.get(`warehouses/${this.args.args.warehouse.uuid}/docks`));
    }

    get appointment() {
        return this.args.args.appointment ?? null;
    }

    begin() {
        const { warehouse, appointment: one, direction, subject, day } = this.args.args;
        const zone = warehouse.timezone;
        return one
            ? {
                  direction: one.direction,
                  dock: one.dock,
                  day: dayIn(one.from, zone),
                  from: timeIn(one.from, zone),
                  to: timeIn(one.to, zone),
                  pallets: one.pallets,
                  party: one.party ?? '',
                  notes: one.notes ?? '',
                  subject: one.subject ? { ...one.subject, name: one.number } : null,
              }
            : {
                  direction: direction ?? 'inbound',
                  dock: null,
                  day: day ?? dayIn(new Date(), zone),
                  from: '09:00',
                  to: '10:00',
                  pallets: null,
                  party: subject?.party ?? '',
                  notes: '',
                  subject: subject ?? null,
              };
    }

    get directions() {
        return [
            { id: 'inbound', label: this.intl.t('pallet.ui.warehousedoc.inbound') },
            { id: 'outbound', label: this.intl.t('pallet.ui.warehousedoc.outbound') },
        ];
    }

    setDirection = (direction) => {
        this.draft = { ...this.draft, direction, subject: null, dock: null };
        this.error = null;
    };

    get docks() {
        return (this.info?.docks ?? []).filter((dock) => !['maintenance', 'closed'].includes(dock.status) && ['both', this.draft.direction].includes(dock.direction));
    }

    get subjectPath() {
        return `warehouses/${this.args.args.warehouse.uuid}/appointment-subjects`;
    }

    partyOf = (subject) => subject.party;

    setSubject = (subject) => {
        this.draft = { ...this.draft, subject, party: subject?.party ?? this.draft.party };
    };

    get isOpen() {
        return !this.appointment || this.appointment.status === 'booked';
    }

    get state() {
        return { booked: this.intl.t('pallet.ui.warehousedoc.booked'), arrived: this.intl.t('pallet.ui.warehousedoc.at-the-dock'), done: this.intl.t('pallet.ui.warehousedoc.done') }[
            this.appointment?.status
        ];
    }

    get isReady() {
        return Boolean(this.draft.day && this.draft.from && this.draft.to && (this.draft.dock || this.info?.rules.next_free));
    }

    changed() {
        this.args.close(true);
        this.api.changed('docks', 'warehouses');
    }

    save = async () => {
        const { warehouse } = this.args.args;
        const { day, from, to, subject, ...rest } = this.draft;
        const path = `warehouses/${warehouse.uuid}/appointments`;
        const values = { ...rest, subject, from: `${day} ${from}`, to: `${day} ${to}` };
        const body = await this.act('save', () => (this.appointment ? this.api.patch(`${path}/${this.appointment.id}`, values) : this.api.post(path, values)));
        if (body) {
            this.changed();
            this.flow.toast({
                text: body.warning
                    ? this.intl.t('pallet.ui.warehousedoc.booked-at-dock-warning', { dock: body.appointment.dock_number, warning: body.warning })
                    : this.intl.t('pallet.ui.warehousedoc.booked-at-dock-time', { dock: body.appointment.dock_number, time: from }),
            });
        }
    };

    step = async (step) => {
        if (await this.act(step, () => this.api.post(`warehouses/${this.args.args.warehouse.uuid}/appointments/${this.appointment.id}/${step}`))) {
            this.changed();
        }
    };

    openSubject = () => {
        const routes = { 'purchase-order': 'orders.purchase-orders.details', 'sales-order': 'orders.sales-orders.details', transfer: 'operations.transfers.details' };
        this.args.close();
        this.openRoute(routes[this.appointment.subject.type], this.appointment.subject.uuid);
    };
}
