import PkComponent, { tracked } from '../../utils/pk-component';

const TONES = { pending: 'pk-info', in_transit: 'pk-info', out_for_delivery: 'pk-info', delivered: 'pk-ok', exception: 'pk-crit', returned: 'pk-warn', cancelled: 'pk-neu' };
const ICONS = { pending: 'clock', in_transit: 'truck', out_for_delivery: 'truck', delivered: 'check', exception: 'warning', returned: 'return', cancelled: 'ban' };

/**
 * What a carrier has of a shipment: where it is, its driver, its labels and what the carrier said so far, with what can
 * be done about it. `@shipment` as the Fulfilment tab has it; `@accounts` how many carrier accounts are connected.
 * Draws nothing for a shipment that no connected carrier has and none could take.
 */
export default class SalesOrderCarrierBookingComponent extends PkComponent {
    @tracked isLong = false;
    @tracked printers = null;

    constructor() {
        super(...arguments);
        if (this.papers.some((paper) => paper.isZpl)) {
            this.loadPrinters();
        }
    }

    async loadPrinters() {
        await Promise.resolve();
        const list = await this.api.get('printers').catch(() => null);
        if (!this.isDestroying) {
            this.printers = (list?.printers ?? []).filter((printer) => printer.kind === 'network');
        }
    }

    get shipment() {
        return this.args.shipment;
    }

    get booking() {
        return this.shipment.booking;
    }

    get isBooked() {
        return this.booking?.state === 'booked';
    }

    /** A carrier shipment that is not booked (typed by hand, or its booking was called off) can be booked from here. */
    get canBook() {
        const { shipment } = this;
        return shipment.method === 'carrier' && !this.isBooked && !shipment.book_refusal && this.args.accounts > 0;
    }

    words(status) {
        return (
            {
                pending: this.booking.kind === 'courier' ? this.intl.t('pallet.ui.carriers.waiting-for-a-driver') : this.intl.t('pallet.ui.carriers.label-made'),
                in_transit: this.intl.t('pallet.ui.carriers.in-transit'),
                out_for_delivery: this.intl.t('pallet.ui.carriers.out-for-delivery'),
                delivered: this.intl.t('pallet.ui.carriers.delivered'),
                exception: this.intl.t('pallet.ui.carriers.problem'),
                returned: this.intl.t('pallet.ui.carriers.on-its-way-back'),
                cancelled: this.intl.t('pallet.ui.carriers.cancelled'),
            }[status] ?? this.f.label(status)
        );
    }

    get state() {
        const { booking } = this;
        if (booking.state === 'voided') {
            return { text: this.intl.t('pallet.ui.carriers.booking-voided'), tone: 'pk-neu', dot: true };
        }
        if (booking.is_unanswered) {
            return { text: this.intl.t('pallet.ui.carriers.no-answer-from-the-carrier'), tone: 'pk-warn', dot: true };
        }
        if (booking.state !== 'booked') {
            return { text: this.intl.t('pallet.ui.carriers.not-booked'), tone: 'pk-warn', dot: true };
        }
        return { text: this.words(booking.status), tone: TONES[booking.status] ?? 'pk-neu', dot: true };
    }

    get facts() {
        const { booking, f } = this;
        const { driver, proof, pickup } = booking;
        return [
            booking.account && booking.account !== booking.name && { name: this.intl.t('pallet.ui.carriers.account'), text: booking.account },
            booking.reference && { name: this.intl.t('pallet.ui.carriers.carrier-reference'), text: booking.reference, mono: true },
            booking.tracking_numbers.length > 1 && { name: this.intl.t('pallet.ui.carriers.parcels'), text: booking.tracking_numbers.join(', '), mono: true },
            driver && { name: this.intl.t('pallet.ui.carriers.driver'), text: [driver.name, driver.phone, driver.vehicle, driver.plate].filter(Boolean).join(' · ') },
            pickup && { name: this.intl.t('pallet.ui.carriers.pickup'), text: [f.when(pickup.from), f.time(pickup.until), pickup.reference].filter(Boolean).join(' – ') },
            proof && {
                name: this.intl.t('pallet.ui.carriers.proof-of-delivery-2'),
                text: [proof.signed_by, proof.note].filter(Boolean).join(' · ') || this.intl.t('pallet.ui.carriers.received'),
                href: proof.photo_url ?? proof.signature_url ?? proof.url,
            },
            booking.incoterm && {
                name: this.intl.t('pallet.ui.carriers.duties-and-taxes'),
                text: { DAP: this.intl.t('pallet.ui.carriers.the-receiver-pays-them-dap'), DDP: this.intl.t('pallet.ui.carriers.you-pay-them-ddp') }[booking.incoterm] ?? booking.incoterm,
            },
            booking.tracked_at && this.isBooked && { name: this.intl.t('pallet.ui.carriers.asked'), text: f.when(booking.tracked_at) },
            !booking.is_installed && { name: this.intl.t('pallet.ui.carriers.extension'), text: this.intl.t('pallet.ui.carriers.not-installed-any-more-it-cannot') },
        ]
            .filter(Boolean)
            .map((fact, id) => ({ ...fact, id }));
    }

    get papers() {
        return (this.booking?.documents ?? []).map((paper) => ({
            ...paper,
            isZpl: paper.format === 'zpl',
            name: [
                paper.kind === 'label'
                    ? this.intl.t('pallet.ui.carriers.label')
                    : paper.kind === 'customs'
                      ? this.intl.t('pallet.ui.carriers.customs-papers')
                      : paper.kind === 'proof'
                        ? this.intl.t('pallet.ui.carriers.proof-of-delivery-2')
                        : paper.kind === 'waybill'
                          ? this.intl.t('pallet.ui.carriers.waybill')
                          : this.f.label(paper.kind),
                paper.parcel,
            ]
                .filter(Boolean)
                .join(' '),
        }));
    }

    get hasZpl() {
        return this.papers.some((paper) => paper.isZpl) && this.printers?.length;
    }

    get events() {
        const all = (this.booking?.events ?? []).map((event) => ({
            ...event,
            icon: ICONS[event.status] ?? 'clock',
            tone: TONES[event.status] ?? 'pk-neu',
            note: [this.f.when(event.at), event.location].filter(Boolean).join(' · '),
        }));
        return this.isLong ? all : all.slice(0, 4);
    }

    get more() {
        return Math.max(0, (this.booking?.events ?? []).length - 4);
    }

    showAll = () => (this.isLong = true);

    changed() {
        this.api.changed('sales-orders', 'packing', 'stock', 'reservations');
    }

    open = (paper) =>
        paper.url
            ? window.open(paper.url, '_blank', 'noopener')
            : this.act('file', () =>
                  this.api.download(`shipments/${this.shipment.id}/labels/${paper.id}`, {}, { fileName: `${this.shipment.number}-${paper.parcel ?? paper.kind}.${paper.format}` })
              );

    print = async (printer) => {
        let sent = 0;
        for (const paper of this.papers.filter((one) => one.isZpl)) {
            if (!(await this.act('print', () => this.api.post(`shipments/${this.shipment.id}/labels/${paper.id}/print`, { printer: printer.id })))) {
                return;
            }
            sent += 1;
        }
        this.flow.toast({ text: this.intl.t('pallet.ui.carriers.n-labels-went-to-name', { n: sent, name: printer.name }) });
    };

    track = async () => {
        if (await this.act('track', () => this.api.post(`shipments/${this.shipment.id}/track`))) {
            this.changed();
        }
    };

    book = () => this.flow.dialog('sales-order/carrier-book', { shipment: this.shipment }, { width: 820 });
    pickup = () => this.flow.dialog('sales-order/carrier-pickup', { shipment: this.shipment }, { width: 560 });

    cancelPickup = async () => {
        const { shipment, booking } = this;
        const names = { carrier: booking.name, reference: booking.pickup?.reference };
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.carriers.cancel-the-pickup-with-carrier', names),
            body: this.intl.t('pallet.ui.carriers.carrier-is-told-not-to-come', names),
            accept: this.intl.t('pallet.ui.carriers.cancel-the-pickup'),
            cancel: this.intl.t('pallet.ui.carriers.keep-it'),
            danger: true,
        });
        if (sure && (await this.act('pickup', () => this.api.delete(`shipments/${shipment.id}/pickup`)))) {
            this.changed();
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.the-pickup-is-cancelled') });
        }
    };

    void = async (isDone) => {
        const { shipment, booking } = this;
        const names = { number: shipment.number, carrier: booking.name };
        const after = shipment.posted_at
            ? this.intl.t('pallet.ui.carriers.if-number-can-still-be-undone', names)
            : this.intl.t('pallet.ui.carriers.number-is-cancelled-too-its-cartons', names);
        const sure = await this.flow.confirm({
            title: isDone ? this.intl.t('pallet.ui.carriers.was-the-booking-cancelled-with-carrier', names) : this.intl.t('pallet.ui.carriers.void-the-booking-with-carrier', names),
            body: `${isDone ? this.intl.t('pallet.ui.carriers.pallet-only-writes-it-down-nothing', names) : this.intl.t('pallet.ui.carriers.carrier-is-told-to-cancel-it', names)} ${after}`,
            accept: isDone ? this.intl.t('pallet.ui.carriers.it-was-cancelled') : this.intl.t('pallet.ui.carriers.void-the-booking'),
            cancel: this.intl.t('pallet.ui.carriers.keep-it'),
            danger: true,
        });
        if (!sure) {
            return;
        }
        const done = await this.act('void', () => this.api.post(`shipments/${shipment.id}/void`, { done: Boolean(isDone) }));
        if (done) {
            this.changed();
            this.flow.toast({
                text: done.pickup_left
                    ? this.intl.t('pallet.ui.carriers.booking-voided-the-collection-reference-is', { ...names, reference: done.pickup_left })
                    : ({
                          cancelled: this.intl.t('pallet.ui.carriers.booking-voided-number-cancelled', names),
                          undone: this.intl.t('pallet.ui.carriers.booking-voided-number-is-packed-again', names),
                          kept: this.intl.t('pallet.ui.carriers.booking-voided-number-stays-shipped', names),
                      }[done.then] ?? this.intl.t('pallet.ui.carriers.booking-voided')),
            });
        }
    };
}
