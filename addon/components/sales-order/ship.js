import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';
import { toField } from '../../utils/local-time';
import { settleShipment } from '../../utils/pk-open';

const LEADS = { own_fleet: 'truck', carrier: 'send', pickup: 'user' };

/**
 * Ships what is packed: with our own fleet through Fleet-Ops, a carrier, or the customer who collects. Says what it
 * writes first. `@args`: `order` { id, number }.
 */
export default class SalesOrderShipComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked sheet = null;
    @tracked method = null;
    /** The rate of a connected carrier that is chosen; none when the carrier is typed by hand. */
    @tracked chosen = null;
    /** What carriers' own forms asked, by carrier key. */
    @tracked options = {};
    @tracked picked = null;
    @tracked with = [];
    @tracked draft = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    async load() {
        await Promise.resolve();
        const sheet = await this.read('sheet', () => this.api.get(`shipments/order/${this.args.args.order.id}/sheet`));
        if (!sheet || this.isDestroying) {
            return;
        }
        const today = toField(new Date(), false);
        const wanted = sheet.order.delivery;
        this.method =
            sheet.methods.includes(wanted) && !(wanted === 'own_fleet' && sheet.fleet_refusal) ? wanted : (sheet.methods.find((one) => one !== 'own_fleet' || !sheet.fleet_refusal) ?? null);
        this.sheet = sheet;
        this.picked = sheet.packages.map((carton) => carton.uuid);
        this.draft = {
            carrier: '',
            service: '',
            price: null,
            tracking_number: '',
            tracking_url: '',
            expected_on: '',
            insured: null,
            ship_on: today,
            day: today,
            from: '',
            to: '',
            dock: sheet.docks[0] ?? '',
            pod: 'photo',
            post_at: sheet.stock_leaves === 'now' ? 'now' : 'collection',
        };
        this.args.guard?.(() => this.isDirty && this.intl.t('pallet.ui.kit.leave-without-saving'));
    }

    get isDirty() {
        return Boolean(this.draft?.carrier || this.draft?.tracking_number);
    }

    get order() {
        return this.sheet?.order;
    }

    get facts() {
        const { order } = this;
        return [
            order.ship_to.name ?? this.intl.t('pallet.ui.fulfil.no-customer'),
            order.ship_to.line,
            order.ship_by && this.intl.t('pallet.ui.fulfil.ship-by-date', { date: this.f.date(order.ship_by) }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get packages() {
        const { words } = this;
        return this.sheet.packages.map((carton) => ({
            ...carton,
            isPicked: this.picked.includes(carton.uuid),
            boxName: carton.box.name ?? this.intl.t('pallet.ui.fulfil.own-packaging'),
            size: words.size(carton.box) ?? '—',
            weightText: words.weight(carton.weight),
            paper: this.rate ? (this.rate.has_labels ? this.intl.t('pallet.ui.fulfil.on-buy') : '—') : carton.label_printed_at ? this.intl.t('pallet.ui.fulfil.printed') : '—',
        }));
    }

    get going() {
        return this.packages.filter((carton) => carton.isPicked);
    }

    get load_() {
        const { going, words } = this;
        const volume = going.some((carton) => !carton.box.volume) ? null : going.reduce((sum, carton) => sum + carton.box.volume, 0);
        return {
            units: going.reduce((sum, carton) => sum + carton.units, 0),
            count: this.intl.t('pallet.ui.fulfil.n-cartons', { n: going.length }),
            weight: words.weight(going.some((carton) => carton.weight === null) ? null : going.reduce((sum, carton) => sum + carton.weight, 0)),
            volume: volume ? this.intl.t('pallet.ui.fulfil.n-m', { n: volume.toFixed(2) }) : null,
        };
    }

    get loadText() {
        const { count, weight } = this.load_;
        return [count, weight === '—' ? null : weight].filter(Boolean).join(' · ');
    }

    get fleetLoad() {
        return [this.loadText, this.load_.volume].filter(Boolean).join(' · ');
    }

    toggle = (carton) => (this.picked = carton.isPicked ? this.picked.filter((uuid) => uuid !== carton.uuid) : [...this.picked, carton.uuid]);

    /* ── How it goes ────────────────────────────────────────────────────── */

    get methods() {
        const { sheet } = this;
        const about = {
            own_fleet: { text: this.intl.t('pallet.ui.fulfil.fleet-ops-creates-the-delivery-dispatch'), cost: sheet.fleet_refusal ?? this.intl.t('pallet.ui.fulfil.free') },
            carrier: {
                text: this.accounts.length ? this.intl.t('pallet.ui.carriers.get-rates-from-your-connected-carriers') : this.intl.t('pallet.ui.fulfil.a-carrier-takes-it-you-fill'),
                cost: this.intl.t('pallet.ui.fulfil.what-they-charge'),
            },
            pickup: {
                text: this.intl.t('pallet.ui.fulfil.customer-collects-at-place', { place: sheet.order.warehouse?.name ?? this.intl.t('pallet.ui.fulfil.the-warehouse') }),
                cost: this.intl.t('pallet.ui.fulfil.free'),
            },
        };
        return sheet.methods.map((id) => ({
            id,
            name: this.words.delivery(id) === this.intl.t('pallet.ui.fulfil.pickup') ? this.intl.t('pallet.ui.fulfil.customer-pickup') : this.words.delivery(id),
            icon: LEADS[id],
            isOn: this.method === id,
            isOff: id === 'own_fleet' && Boolean(sheet.fleet_refusal),
            ...about[id],
        }));
    }

    setMethod = (one) => {
        this.method = one.id;
        this.error = null;
    };

    /** The connected carrier accounts this warehouse can ship with. */
    get accounts() {
        return this.sheet.carriers?.accounts ?? [];
    }

    /** The carriers among them, for what their own extensions ask before rates are given. */
    get carrierKeys() {
        return [...new Set(this.accounts.map((account) => account.carrier_key))].map((key) => ({
            key,
            with: { options: this.options[key] ?? {}, set: (name, value) => this.setOption(key, name, value) },
        }));
    }

    get ratesPath() {
        return `shipments/order/${this.order.id}/rates`;
    }

    get ratesTitle() {
        return this.intl.t('pallet.ui.fulfil.rates-for-load', { load: this.loadText });
    }

    /** Changes when other rates would come back: they are dropped then. */
    get ratesStamp() {
        return JSON.stringify([this.picked, this.draft.ship_on, this.draft.insured ?? null, this.options]);
    }

    ratesBody = () => ({ packages: this.picked, ship_on: this.draft.ship_on, insured: this.draft.insured ?? null, options: this.options });

    choose = (rate) => {
        this.chosen = rate;
        this.error = null;
    };

    setOption = (carrier, name, value) => (this.options = { ...this.options, [carrier]: { ...(this.options[carrier] ?? {}), [name]: value } });

    get rate() {
        return this.method === 'carrier' ? (this.chosen ?? undefined) : undefined;
    }

    /** A courier's driver takes the stock when he has it, unless stock is set to leave at once. */
    get isLater() {
        return this.rate?.kind === 'courier' && this.sheet.stock_leaves !== 'now';
    }

    get isOwnCarrier() {
        return this.method === 'carrier' && !this.rate;
    }

    get isLate() {
        const { expected_on: at } = this.draft;
        return Boolean(this.isOwnCarrier && at && this.order.ship_by && at > this.order.ship_by);
    }

    /* ── Fleet-Ops ──────────────────────────────────────────────────────── */

    get ends() {
        const { order, fleet } = this.sheet;
        return [
            { id: 'from', name: order.warehouse?.name ?? this.intl.t('pallet.ui.fulfil.the-warehouse-2'), note: this.intl.t('pallet.ui.fulfil.pickup'), point: fleet?.from },
            { id: 'to', name: order.ship_to.name ?? this.intl.t('pallet.ui.fulfil.the-customer'), note: this.intl.t('pallet.ui.fulfil.drop-off'), point: fleet?.to },
        ];
    }

    get contactText() {
        const { ship_to: to, contact } = this.order;
        return [to.name ?? contact?.name, to.phone].filter(Boolean).join(' · ') || '—';
    }

    get window() {
        const { day, from, to } = this.draft;
        const at = (clock) => (day && clock ? new Date(`${day}T${clock}`) : null);
        return { start: at(from), end: at(to) };
    }

    get windowText() {
        const { day, from, to } = this.draft;
        return [this.f.date(day), [from, to].filter(Boolean).join('–')].filter(Boolean).join(' ');
    }

    get windowError() {
        const { start, end } = this.window;
        return start && end && end <= start ? this.intl.t('pallet.ui.fulfil.the-window-ends-before-it-starts') : null;
    }

    get near() {
        return this.sheet.near.map((order) => ({ ...order, isOn: this.with.includes(order.id), text: this.intl.t('pallet.ui.fulfil.n-cartons', { n: order.cartons }) }));
    }

    join = (order) => (this.with = order.isOn ? this.with.filter((id) => id !== order.id) : [...this.with, order.id]);

    /* ── What it writes ─────────────────────────────────────────────────── */

    get moves() {
        const sums = {};
        this.going.forEach((carton) => carton.items.forEach((item) => (sums[item.sku ?? item.name] = (sums[item.sku ?? item.name] ?? 0) + item.quantity)));
        return Object.entries(sums);
    }

    get writes() {
        const { sheet, method } = this;
        const place = sheet.order.warehouse?.name;
        const units = this.moves.map(([sku, n]) => `−${this.f.num(n)} ${sku}`).join(' · ');
        const holds = this.intl.t('pallet.ui.fulfil.n-holds-fulfilled', { n: sheet.holds });
        const isLast = sheet.left + sheet.units - this.load_.units < 1;
        const stock = [
            { name: this.intl.t('pallet.ui.fulfil.shipped-from-hold'), tone: 'pk-neu', text: [units, place].filter(Boolean).join(' · ') },
            ...(sheet.holds ? [{ name: this.intl.t('pallet.ui.fulfil.holds'), tone: 'pk-info', text: holds }] : []),
        ];
        const status = isLast ? this.intl.t('pallet.ui.fulfil.shipped') : this.intl.t('pallet.ui.fulfil.partly-shipped');
        const others = (sheet.writes ?? []).map((one) => ({ ...one, tone: 'pk-sky' }));
        if (this.isLater) {
            return [
                { name: this.rate.carrier, tone: 'pk-neu', text: this.intl.t('pallet.ui.carriers.a-driver-is-booked-for-n', { n: this.going.length }) },
                { plain: this.intl.t('pallet.ui.carriers.stock-leaves-when-the-driver-has', { units }) + (sheet.holds ? ` · ${this.intl.t('pallet.ui.fulfil.holds-fulfilled')}` : '') },
                ...others,
            ];
        }
        if (method !== 'own_fleet') {
            return [...stock, { name: this.intl.t('pallet.ui.fulfil.order'), tone: 'pk-neu', text: `→ ${status}` }, ...others];
        }
        const isLater = this.draft.post_at !== 'now';
        return [
            { name: this.intl.t('pallet.ui.fulfil.fleet-ops'), tone: 'pk-neu', text: this.intl.t('pallet.ui.fulfil.order-with-1-pickup-1-drop', { n: this.going.length }) },
            { name: this.intl.t('pallet.ui.fulfil.order'), tone: 'pk-neu', text: isLater ? this.intl.t('pallet.ui.fulfil.handed-to-fleet-ops-status-when', { status }) : `→ ${status}` },
            ...(isLater
                ? [{ plain: this.intl.t('pallet.ui.fulfil.stock-posts-at-collection-units', { units }) + (sheet.holds ? ` · ${this.intl.t('pallet.ui.fulfil.holds-fulfilled')}` : '') }]
                : stock),
            ...others,
        ];
    }

    get total() {
        const { rate, method, draft, f } = this;
        if (method === 'own_fleet') {
            return { name: this.intl.t('pallet.ui.fulfil.own-fleet'), price: this.intl.t('pallet.ui.fulfil.free-2'), more: this.windowText };
        }
        if (method === 'pickup') {
            return { name: this.intl.t('pallet.ui.fulfil.customer-pickup'), price: this.intl.t('pallet.ui.fulfil.free-2') };
        }
        return rate
            ? { name: `${rate.carrier} ${rate.service_name}`, price: rate.price === null ? this.intl.t('pallet.ui.carriers.charged-afterwards') : f.money(rate.price, rate.currency) }
            : {
                  name: draft.carrier || this.intl.t('pallet.ui.fulfil.carrier'),
                  price: draft.price === null || draft.price === undefined ? this.intl.t('pallet.ui.fulfil.no-price') : f.money(draft.price, this.order.currency),
              };
    }

    get yes() {
        return (
            {
                own_fleet: this.intl.t('pallet.ui.fulfil.hand-to-fleet-ops'),
                carrier: this.rate
                    ? this.rate.kind === 'courier'
                        ? this.intl.t('pallet.ui.carriers.book-the-driver')
                        : this.intl.t('pallet.ui.fulfil.buy-label-and-ship')
                    : this.intl.t('pallet.ui.fulfil.ship'),
                pickup: this.intl.t('pallet.ui.fulfil.customer-has-it'),
            }[this.method] ?? this.intl.t('pallet.ui.fulfil.ship')
        );
    }

    get yesIcon() {
        return this.method === 'own_fleet' ? 'truck' : 'check';
    }

    get needs() {
        const { sheet, draft } = this;
        return (
            sheet?.refusal ??
            (!this.method ? this.intl.t('pallet.ui.fulfil.choose-how-it-goes-out') : null) ??
            (!this.going.length ? this.intl.t('pallet.ui.fulfil.choose-at-least-one-carton') : null) ??
            (this.isOwnCarrier && !draft.carrier.trim() ? this.intl.t('pallet.ui.fulfil.say-which-carrier-takes-it') : null) ??
            (this.method === 'own_fleet' ? this.windowError : null)
        );
    }

    ship = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const { draft, method, rate, window: time } = this;
        const own = this.isOwnCarrier;
        const text = (value) => value.trim() || null;
        const shipment = await this.act('ship', () =>
            this.api.post(`shipments/order/${this.order.id}`, {
                method,
                packages: this.picked,
                ship_on: method === 'own_fleet' ? draft.day : draft.ship_on,
                ...(rate ? { rate: rate.id } : {}),
                ...(own
                    ? {
                          carrier: text(draft.carrier),
                          service: text(draft.service),
                          price: draft.price ?? null,
                          tracking_number: text(draft.tracking_number),
                          tracking_url: text(draft.tracking_url),
                          expected_at: draft.expected_on || null,
                      }
                    : {}),
                ...(method === 'carrier' ? { insured: draft.insured ?? null } : {}),
                ...(method === 'own_fleet'
                    ? {
                          window_start: time.start?.toISOString() ?? null,
                          window_end: time.end?.toISOString() ?? null,
                          dock: draft.dock || null,
                          pod: draft.pod || null,
                          post_at: draft.post_at,
                          with: this.with,
                      }
                    : {}),
            })
        );
        if (!shipment) {
            return;
        }
        this.api.changed('sales-orders', 'packing', 'stock', 'reservations', 'waves', 'picks');
        this.args.close(shipment);
        if (shipment.status === 'held') {
            settleShipment(this.flow, { shipment });
            return;
        }
        this.tell(shipment);
    };

    tell(shipment) {
        const { api, flow } = this;
        const { number } = shipment.order;
        const fleet = shipment.fleet?.tracking ?? shipment.fleet?.id;
        if (!shipment.posted_at && shipment.booking) {
            flow.toast({ text: this.intl.t('pallet.ui.carriers.number-is-booked-with-carrier-stock', { number, carrier: shipment.carrier }) });
            return;
        }
        if (!shipment.posted_at) {
            flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-handed-to-fleet-opsorder', { number, order: fleet ? ` · ${fleet}` : '' }) });
            return;
        }
        const id = flow.toast({
            text: [this.intl.t('pallet.ui.fulfil.shipped-number', { number }), shipment.fleet ? this.intl.t('pallet.ui.fulfil.fleet-ops-order', { order: fleet }) : shipment.carrier]
                .filter(Boolean)
                .join(' · '),
            sticky: true,
            action: shipment.undo_refusal
                ? null
                : {
                      label: this.intl.t('pallet.ui.fulfil.undo-for-10-s'),
                      fn: async () => {
                          try {
                              await api.post(`shipments/${shipment.id}/undo`);
                              api.changed('sales-orders', 'packing', 'stock', 'reservations');
                              flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-is-packed-again-nothing-left', { number }) });
                          } catch (error) {
                              flow.toast({ text: api.message(error), tone: 'crit' });
                          }
                      },
                  },
        });
        setTimeout(() => flow.dismiss(id), 10000);
    }
}
