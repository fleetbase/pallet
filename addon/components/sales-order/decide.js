import PkComponent, { tracked } from '../../utils/pk-component';
import Selling from '../../utils/selling';

/**
 * Decides what happens to the units of a line nobody can hold: ship the rest first, wait, send something else, take them
 * from another warehouse, or cancel them. `@args`: `order` and the `item` (a line's uuid).
 */
export default class SalesOrderDecideComponent extends PkComponent {
    selling = new Selling(this);

    @tracked found = null;
    @tracked kind = null;
    @tracked substitute = null;
    @tracked warehouse = null;
    @tracked shipBy = null;
    @tracked ask = true;
    @tracked query = '';
    #timer = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    load = async () => {
        this.loadError = null;
        const { order, item } = this.args.args;
        const isFirst = !this.found;
        const found = await this.read('found', () => this.api.get(`sales-orders/${order.uuid}/decision`, { item, query: this.query }));
        if (found && isFirst && !this.isDestroying) {
            const { decision } = found;
            this.kind = decision?.kind ?? null;
            this.warehouse = decision?.warehouse_uuid ?? this.elsewhere[0]?.uuid ?? null;
            this.substitute = found.substitutes.find((row) => row.is_enough) ?? null;
            this.ask = Boolean(this.email);
            this.shipBy = found.moves_to ?? found.order.ship_by ?? '';
        }
    };

    search = (event) => {
        this.query = event.target.value.trim();
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.load(), 250);
    };

    get order() {
        return this.found?.order;
    }

    get line() {
        return this.found?.line;
    }

    get units() {
        return this.f.num(this.line.short);
    }

    get email() {
        return this.found?.order.contact?.email ?? null;
    }

    get refusal() {
        return this.kind === 'cancel' ? (this.found?.cancel_refusal ?? null) : (this.found?.refusal ?? null);
    }

    get elsewhere() {
        return (this.found?.free ?? []).filter((place) => place.name !== this.order.warehouse && place.free > 0);
    }

    get cover() {
        return this.found?.cover[0] ?? null;
    }

    get headline() {
        return this.intl.t('pallet.ui.selling.units-name-are-short', { units: this.units, name: this.line.name });
    }

    get where() {
        const { found, f } = this;
        const here = found.free.find((place) => place.name === found.order.warehouse);
        return [
            this.line.sku,
            this.intl.t('pallet.ui.selling.units-free-at-name', { units: f.num(here?.free ?? 0), name: found.order.warehouse ?? '—' }),
            ...this.elsewhere.map((place) => this.intl.t('pallet.ui.selling.units-at-name', { units: f.num(place.free), name: place.name })),
            this.cover
                ? this.intl.t('pallet.ui.selling.units-arriving-date-on-order', {
                      units: f.num(this.cover.units),
                      date: f.date(this.cover.expected, this.intl.t('pallet.ui.selling.with-no-date')),
                      order: this.cover.order,
                  })
                : this.intl.t('pallet.ui.selling.nothing-incoming'),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    money = (amount) => this.f.money(amount, this.order.currency);

    get choices() {
        const { found, f, cover, units, line } = this;
        const { order } = found;
        const held = f.num(order.held);
        const date = cover?.expected ? f.date(cover.expected) : null;
        const ships = order.ship_by ? f.date(order.ship_by) : null;
        const tax = found.cancel.tax ? ` + ${line.tax_name ?? this.intl.t('pallet.ui.selling.tax')}` : '';
        return [
            {
                id: 'partial',
                icon: 'split',
                name: this.intl.t('pallet.ui.selling.ship-part-now-the-rest-later'),
                text: !order.held
                    ? this.intl.t('pallet.ui.selling.nothing-is-held-yet-the-units', { units })
                    : ships && date
                      ? this.intl.t('pallet.ui.selling.ships-held-on-ships-and-units', { held, ships, units, date })
                      : this.intl.t('pallet.ui.selling.ships-held-first-and-units-once', { held, units }),
                also: cover
                    ? this.intl.t('pallet.ui.selling.the-line-keeps-a-backorder-of', { units, order: cover.order })
                    : this.intl.t('pallet.ui.selling.the-line-keeps-a-backorder-of-2', { units }),
            },
            {
                id: 'complete',
                icon: 'clock',
                name: this.intl.t('pallet.ui.selling.wait-and-ship-complete'),
                text: date
                    ? this.intl.t('pallet.ui.selling.holds-held-until-date-then-ships', { held, date, all: f.num(order.units) })
                    : this.intl.t('pallet.ui.selling.holds-held-until-the-rest-arrives', { held, all: f.num(order.units) }),
                warn: found.misses ? this.intl.t('pallet.ui.selling.misses-the-customers-date', { date: ships }) : null,
            },
            ...(this.elsewhere.length
                ? [
                      {
                          id: 'transfer',
                          icon: 'truck',
                          name: this.intl.t('pallet.ui.selling.hold-them-elsewhere-and-transfer-in'),
                          text: this.intl.t('pallet.ui.selling.one-delivery-later-a-transfer-brings', { name: order.warehouse }),
                      },
                      {
                          id: 'second',
                          icon: 'warehouse',
                          name: this.intl.t('pallet.ui.selling.ship-them-from-another-warehouse'),
                          text: this.intl.t('pallet.ui.selling.a-second-shipment-straight-from-where'),
                      },
                  ]
                : []),
            { id: 'substitute', icon: 'swap', name: this.intl.t('pallet.ui.selling.substitute'), text: this.intl.t('pallet.ui.selling.ship-a-free-product-instead-at') },
            {
                id: 'cancel',
                icon: 'ban',
                name: this.intl.t('pallet.ui.selling.cancel-the-units', { units }),
                text: this.intl.t('pallet.ui.selling.close-the-line-short-the-total', { amount: this.money(found.cancel.net), tax }),
            },
        ].map((one) => ({ ...one, isOn: one.id === this.kind }));
    }

    get places() {
        return this.elsewhere.map((place) => ({ ...place, isOn: place.uuid === this.warehouse, isEnough: place.free >= this.line.short }));
    }

    get substitutes() {
        const { f } = this;
        return (this.found?.substitutes ?? []).map((row) => ({
            ...row,
            row,
            key: `${row.product_uuid}|${row.variant_uuid}`,
            isOn: this.substitute?.product_uuid === row.product_uuid && (this.substitute?.variant_uuid ?? null) === (row.variant_uuid ?? null),
            says: !row.is_enough
                ? { text: this.intl.t('pallet.ui.selling.only-free-free', { free: f.num(row.free) }), tone: 'pk-warn' }
                : row.difference === null || row.difference === 0
                  ? { text: row.price === null ? this.intl.t('pallet.ui.selling.no-price') : this.intl.t('pallet.ui.selling.same-price'), muted: true }
                  : {
                        text:
                            row.difference > 0
                                ? this.intl.t('pallet.ui.selling.absorb-amount', { amount: this.money(row.difference) })
                                : this.intl.t('pallet.ui.selling.amount-cheaper', { amount: this.money(-row.difference) }),
                    },
        }));
    }

    get asksFirst() {
        return this.kind === 'substitute' && this.ask && Boolean(this.email);
    }

    /** What the answer writes, in one line each. */
    get writes() {
        const { kind, f, units, line, order, cover } = this;
        const name = line.sku ?? line.name;
        const row = (badge, tone, text) => ({ badge, tone, text });
        const place = this.elsewhere.find((one) => one.uuid === this.warehouse);
        return (
            {
                partial: () => [
                    row(this.intl.t('pallet.ui.selling.line'), 'pk-neu', this.intl.t('pallet.ui.selling.units-name-backorderedpo', { units, name, po: cover ? ` · ${cover.order}` : '' })),
                    row(this.intl.t('pallet.ui.selling.hold'), 'pk-info', this.intl.t('pallet.ui.selling.units-name-when-the-stock-arrives', { units, name })),
                ],
                complete: () => [
                    row(
                        this.intl.t('pallet.ui.selling.order'),
                        'pk-neu',
                        this.shipBy
                            ? this.intl.t('pallet.ui.selling.ship-by-from-to-ships-complete', { from: f.date(order.ship_by), to: f.date(this.shipBy) })
                            : this.intl.t('pallet.ui.selling.ships-complete')
                    ),
                    row(this.intl.t('pallet.ui.selling.hold'), 'pk-info', this.intl.t('pallet.ui.selling.held-stay-held-units-name-when', { held: f.num(order.held), units, name })),
                ],
                transfer: () => [
                    row(
                        this.intl.t('pallet.ui.selling.hold'),
                        'pk-info',
                        this.intl.t('pallet.ui.selling.units-name-place', { units: f.num(Math.min(line.short, place?.free ?? 0)), name, place: place?.name ?? '—' })
                    ),
                    row(this.intl.t('pallet.ui.selling.next'), 'pk-neu', this.intl.t('pallet.ui.selling.plan-the-transfer-on-the-order')),
                ],
                second: () => [
                    row(
                        this.intl.t('pallet.ui.selling.hold'),
                        'pk-info',
                        this.intl.t('pallet.ui.selling.units-name-place-second-shipment', { units: f.num(Math.min(line.short, place?.free ?? 0)), name, place: place?.name ?? '—' })
                    ),
                ],
                substitute: () => {
                    const other = this.substitute?.sku ?? this.substitute?.name;
                    return other
                        ? [
                              row(
                                  this.intl.t('pallet.ui.selling.line'),
                                  'pk-neu',
                                  this.intl.t('pallet.ui.selling.name-units-other-units-price-kept', { name, units, other, price: this.money(line.unit_price) })
                              ),
                              row(
                                  this.intl.t('pallet.ui.selling.hold'),
                                  'pk-info',
                                  `${units} × ${other} · ${order.warehouse}${this.asksFirst ? ` · ${this.intl.t('pallet.ui.selling.after-approval-2')}` : ''}`
                              ),
                              ...(this.asksFirst
                                  ? [row(this.intl.t('pallet.ui.selling.email'), 'pk-neu', this.intl.t('pallet.ui.selling.substitute-request-to-email', { email: this.email }))]
                                  : []),
                          ]
                        : [];
                },
                cancel: () => [
                    row(
                        this.intl.t('pallet.ui.selling.line'),
                        'pk-neu',
                        this.intl.t('pallet.ui.selling.name-from-to', { name, from: f.num(line.quantity), to: f.num(line.quantity - line.short) })
                    ),
                    row(
                        this.intl.t('pallet.ui.selling.money'),
                        'pk-neu',
                        this.intl.t('pallet.ui.selling.total-down-amount', { amount: this.money(this.found.cancel.net + this.found.cancel.tax) })
                    ),
                ],
            }[kind]?.() ?? []
        );
    }

    get label() {
        return (
            {
                substitute: this.asksFirst ? this.intl.t('pallet.ui.selling.send-substitute-request') : this.intl.t('pallet.ui.selling.substitute'),
                cancel: this.intl.t('pallet.ui.selling.cancel-units', { units: this.units }),
                partial: this.intl.t('pallet.ui.selling.ship-part-now'),
                complete: this.intl.t('pallet.ui.selling.wait-and-ship-complete'),
                transfer: this.intl.t('pallet.ui.selling.hold-and-transfer-in'),
                second: this.intl.t('pallet.ui.selling.hold-for-a-second-shipment'),
            }[this.kind] ?? this.intl.t('pallet.ui.selling.choose-one')
        );
    }

    get canGo() {
        return (
            Boolean(this.kind) &&
            !this.refusal &&
            !this.busy &&
            (this.kind !== 'substitute' || Boolean(this.substitute)) &&
            (!['transfer', 'second'].includes(this.kind) || Boolean(this.warehouse))
        );
    }

    pick = (id) => {
        this.kind = id;
        this.error = null;
    };

    pickSubstitute = (row) => {
        this.kind = 'substitute';
        this.substitute = row;
    };

    pickPlace = (place) => {
        this.warehouse = place.uuid;
    };

    save = async () => {
        const { kind, substitute } = this;
        const data = {
            item: this.args.args.item,
            kind,
            ...(kind === 'complete' ? { ship_by: this.shipBy || null } : {}),
            ...(kind === 'substitute' ? { product_uuid: substitute.product_uuid, variant_uuid: substitute.variant_uuid, ask: this.asksFirst } : {}),
            ...(['transfer', 'second'].includes(kind) ? { warehouse_uuid: this.warehouse } : {}),
        };
        const answer = await this.act('save', () => this.api.post(`sales-orders/${this.args.args.order.uuid}/decide`, data));
        if (!answer) {
            return;
        }
        this.selling.changed();
        this.flow.toast(
            {
                partial: this.intl.t('pallet.ui.selling.units-are-backordered', { units: this.units }),
                complete: this.intl.t('pallet.ui.selling.number-waits-and-ships-complete', { number: this.order.number }),
                transfer: this.intl.t('pallet.ui.selling.units-held-plan-the-transfer-next', { units: this.f.num(answer.held) }),
                second: this.intl.t('pallet.ui.selling.units-held-for-a-second-shipment', { units: this.f.num(answer.held) }),
                substitute: answer.asked
                    ? this.intl.t('pallet.ui.selling.substitute-request-sent-to-email', { email: this.email })
                    : this.intl.t('pallet.ui.selling.substituted-units-held', { units: this.f.num(answer.held) }),
                cancel: this.intl.t('pallet.ui.selling.units-cancelled', { units: this.units }),
            }[kind]
        );
        this.args.close(answer);
    };
}
