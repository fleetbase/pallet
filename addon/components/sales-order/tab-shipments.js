import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';
import { settleShipment } from '../../utils/pk-open';

const STATES = { waiting: 'pk-info', held: 'pk-crit', shipped: 'pk-ok', delivered: 'pk-neu' };

/**
 * The Fulfilment tab: pick lists and packing while they go on, then every shipment with its cartons, what posting wrote,
 * who carries it, and the ledger. `@doc` is the sales order's document.
 */
export default class SalesOrderTabShipmentsComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked tab = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['sales-orders', 'packing', 'picks', 'stock'], this.load);
    }

    load = async () => {
        await Promise.resolve();
        await this.read('tab', () => this.api.get(`shipments/order/${this.args.doc.id}`));
    };

    get isBefore() {
        return Boolean(this.tab) && !this.tab.shipments.length;
    }

    get shipments() {
        const { f, words } = this;
        return (this.tab?.shipments ?? []).map((one) => {
            const { fleet } = one;
            const isOurs = one.method === 'own_fleet';
            const place = one.order.warehouse ?? null;
            const names = {
                waiting: this.intl.t('pallet.ui.fulfil.waiting-for-the-driver'),
                held: this.intl.t('pallet.ui.fulfil.could-not-post'),
                shipped: isOurs && fleet?.started_at ? this.intl.t('pallet.ui.fulfil.out-for-delivery') : this.intl.t('pallet.ui.fulfil.shipped'),
                delivered: this.intl.t('pallet.ui.fulfil.delivered'),
            };
            return {
                ...one,
                place,
                state: { text: names[one.status] ?? f.label(one.status), tone: STATES[one.status] ?? 'pk-neu', dot: true },
                rows: one.packages.flatMap((carton) =>
                    carton.items.map((item, index) => ({ ...item, id: `${carton.uuid}${item.key}`, carton: index ? '' : carton.name, weight: index ? '' : words.weight(carton.weight) }))
                ),
                fleetName: fleet?.tracking ?? fleet?.id ?? null,
                postedTitle: one.posted_at
                    ? isOurs && one.post_at === 'collection'
                        ? this.intl.t('pallet.ui.fulfil.posted-at-collection-at', { at: f.when(one.posted_at) })
                        : this.intl.t('pallet.ui.fulfil.posted-at', { at: f.when(one.posted_at) })
                    : null,
                wrote: one.posted ? this.wrote(one) : [],
                facts: this.factsOf(one),
                canUndo: !one.undo_refusal,
                canCollect: one.status === 'waiting',
                canDeliver: Boolean(one.posted_at) && !one.delivered_at,
                canCancel: !one.posted_at && one.status !== 'cancelled',
            };
        });
    }

    wrote({ posted, packages, order, fleet, delivered_at: delivered, carrier }) {
        const { f } = this;
        return [
            { name: this.intl.t('pallet.ui.fulfil.stock'), text: this.intl.t('pallet.ui.fulfil.n-units-left-in-m-movements', { n: posted.units, m: posted.movements }) },
            ...(posted.holds
                ? [{ name: this.intl.t('pallet.ui.fulfil.holds'), text: this.intl.t('pallet.ui.fulfil.n-holds-fulfilled-left-left-on', { n: posted.holds, left: f.num(posted.holds_left) }) }]
                : []),
            {
                name: this.intl.t('pallet.ui.fulfil.order'),
                text: [
                    delivered ? this.intl.t('pallet.ui.fulfil.delivered') : this.intl.t('pallet.ui.fulfil.shipped'),
                    this.intl.t('pallet.ui.fulfil.n-cartons', { n: packages.length }),
                    fleet?.driver ? this.intl.t('pallet.ui.fulfil.driver-name', { name: fleet.driver }) : carrier,
                ]
                    .filter(Boolean)
                    .join(' · '),
                id: order.id,
            },
            ...posted.writes,
        ];
    }

    factsOf(one) {
        const { f, words } = this;
        const { fleet } = one;
        const span = one.window[0] ? [f.when(one.window[0]), one.window[1] && f.time(one.window[1])].filter(Boolean).join('–') : null;
        return [
            { name: this.intl.t('pallet.ui.fulfil.shipment'), text: one.number, mono: true, copy: true },
            {
                name: this.intl.t('pallet.ui.fulfil.carrier'),
                text:
                    one.method === 'own_fleet'
                        ? this.intl.t('pallet.ui.fulfil.own-fleet')
                        : one.method === 'pickup'
                          ? this.intl.t('pallet.ui.fulfil.customer-pickup')
                          : [one.carrier, one.service].filter(Boolean).join(' · '),
                fleet: fleet,
            },
            ...(one.method === 'own_fleet'
                ? [
                      {
                          name: this.intl.t('pallet.ui.fulfil.driver'),
                          text: fleet
                              ? [fleet.driver ?? this.intl.t('pallet.ui.fulfil.not-assigned-yet'), fleet.vehicle].filter(Boolean).join(' · ')
                              : this.intl.t('pallet.ui.fulfil.the-fleet-ops-order-is-gone'),
                      },
                  ]
                : []),
            ...(span && !one.posted_at ? [{ name: this.intl.t('pallet.ui.fulfil.window'), text: span }] : []),
            ...(one.tracking_number ? [{ name: this.intl.t('pallet.ui.fulfil.tracking'), text: one.tracking_number, mono: true, href: one.tracking_url }] : []),
            ...(one.price !== null ? [{ name: this.intl.t('pallet.ui.fulfil.shipping-cost'), text: f.money(one.price, one.currency) }] : []),
            ...(one.insured ? [{ name: this.intl.t('pallet.ui.fulfil.insured-for'), text: f.money(one.insured, one.currency) }] : []),
            {
                name: this.intl.t('pallet.ui.fulfil.packages'),
                text: [this.intl.t('pallet.ui.fulfil.n-cartons', { n: one.packages.length }), one.weight === null ? null : words.weight(one.weight)].filter(Boolean).join(' · '),
            },
            ...(one.posted_at
                ? [
                      {
                          name: one.method === 'carrier' ? this.intl.t('pallet.ui.fulfil.shipped') : this.intl.t('pallet.ui.fulfil.collected'),
                          text: [f.when(one.posted_at), one.dock, one.posted_by].filter(Boolean).join(' · '),
                      },
                  ]
                : []),
            ...(one.delivered_at
                ? [{ name: this.intl.t('pallet.ui.fulfil.delivered'), text: f.when(one.delivered_at) }]
                : fleet?.eta || one.expected_at
                  ? [{ name: this.intl.t('pallet.ui.fulfil.expected'), text: fleet?.eta ? f.when(fleet.eta) : f.date(one.expected_at) }]
                  : []),
            ...(one.count ? [{ name: this.intl.t('pallet.ui.fulfil.count'), text: one.count.number ?? one.count, mono: true }] : []),
        ];
    }

    get events() {
        const { f } = this;
        return (this.tab?.shipments ?? [])
            .flatMap((one) => [
                one.delivered_at && { icon: 'check', tone: 'pk-ok', at: one.delivered_at, title: this.intl.t('pallet.ui.fulfil.number-delivered', { number: one.number }) },
                one.fleet?.started_at && {
                    icon: 'truck',
                    tone: 'pk-info',
                    at: one.fleet.started_at,
                    title: this.intl.t('pallet.ui.fulfil.out-for-delivery'),
                    by: one.fleet.driver ? this.intl.t('pallet.ui.fulfil.driver-name', { name: one.fleet.driver }) : 'Fleet-Ops',
                },
                one.posted_at && { icon: 'box', tone: 'pk-ok', at: one.posted_at, title: this.intl.t('pallet.ui.fulfil.number-shipped', { number: one.number }), by: one.posted_by },
                one.created_at &&
                    one.method === 'own_fleet' && {
                        icon: 'send',
                        tone: 'pk-neu',
                        at: one.created_at,
                        title: this.intl.t('pallet.ui.fulfil.handed-to-fleet-ops'),
                        by: one.fleet?.tracking ?? one.fleet?.id,
                    },
            ])
            .filter(Boolean)
            .sort((one, other) => String(other.at).localeCompare(String(one.at)))
            .map((event, index) => ({ ...event, id: index, note: [f.when(event.at), event.by].filter(Boolean).join(' · ') }));
    }

    get ledger() {
        const { f } = this;
        const names = {
            fulfilled_reserved: this.intl.t('pallet.ui.fulfil.shipped-from-hold'),
            fulfilled: this.intl.t('pallet.ui.fulfil.shipped'),
            adjusted: this.intl.t('pallet.ui.fulfil.adjusted'),
        };
        return (this.tab?.ledger ?? []).map((row) => ({ ...row, type: names[row.type] ?? f.label(row.type), sign: f.signed(row.units), tone: row.units < 0 ? 'pk-t-crit' : 'pk-t-ok' }));
    }

    settle = (one) => settleShipment(this.flow, { shipment: one });

    openFleet = (one) => this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', one.fleet.id);
    openLedger = () => this.openRoute('inventory.movements', { queryParams: { q: this.args.doc.title } });
    openPacking = () => this.openRoute('operations.pack', this.args.doc.id);

    step = async (one, path, question, done) => {
        if (question && !(await this.flow.confirm(question))) {
            return;
        }
        const shipment = await this.act(path, () => this.api.post(`shipments/${one.id}/${path}`));
        if (!shipment) {
            return;
        }
        this.api.changed('sales-orders', 'packing', 'stock', 'reservations');
        shipment.status === 'held' ? settleShipment(this.flow, { shipment }) : this.flow.toast({ text: done });
    };

    collected = (one) =>
        this.step(
            one,
            'collected',
            {
                title: this.intl.t('pallet.ui.fulfil.has-number-left', { number: one.number }),
                body: this.intl.t('pallet.ui.fulfil.this-takes-n-units-out-of', { n: one.units }),
                accept: this.intl.t('pallet.ui.fulfil.it-has-left'),
            },
            this.intl.t('pallet.ui.fulfil.number-shipped', { number: one.number })
        );
    delivered = (one) =>
        this.step(
            one,
            'delivered',
            {
                title: this.intl.t('pallet.ui.fulfil.was-number-delivered', { number: one.number }),
                body: this.intl.t('pallet.ui.fulfil.it-closes-the-shipment-returns-count'),
                accept: this.intl.t('pallet.ui.fulfil.it-was-delivered'),
            },
            this.intl.t('pallet.ui.fulfil.number-delivered', { number: one.number })
        );
    undo = (one) =>
        this.step(
            one,
            'undo',
            {
                title: this.intl.t('pallet.ui.fulfil.undo-number', { number: one.number }),
                body: this.intl.t('pallet.ui.fulfil.the-units-go-back-where-they'),
                accept: this.intl.t('pallet.ui.fulfil.undo-the-shipment'),
                danger: true,
            },
            this.intl.t('pallet.ui.fulfil.number-undone', { number: one.number })
        );
    cancel = (one) =>
        this.step(
            one,
            'cancel',
            {
                title: this.intl.t('pallet.ui.fulfil.cancel-number', { number: one.number }),
                body: one.fleet ? this.intl.t('pallet.ui.fulfil.its-fleet-ops-order-is-cancelled') : this.intl.t('pallet.ui.fulfil.the-cartons-stay-packed-ready-to'),
                accept: this.intl.t('pallet.ui.fulfil.cancel-shipment'),
                cancel: this.intl.t('pallet.ui.fulfil.keep-it'),
                danger: true,
            },
            this.intl.t('pallet.ui.fulfil.number-cancelled', { number: one.number })
        );
}
