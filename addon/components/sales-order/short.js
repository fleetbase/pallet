import { next } from '@ember/runloop';
import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * The card behind "66 free · 14 short" on a line that is being written: where the product is, who holds it, and what to do
 * about the rest. `@line` is the row of the form, `@onPick(choice)` gets `{ kind, … }`; nothing is held until the order is.
 */
export default class SalesOrderShortComponent extends PkComponent {
    @tracked found = null;
    @tracked choice = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    get line() {
        return this.args.line;
    }

    load = async () => {
        this.loadError = null;
        const { product_uuid: product, variant_uuid: variant, asked: units } = this.line;
        await this.read('found', () => this.api.get('sales-orders/short', { product, variant, units, warehouse: this.args.warehouse.uuid, price_list: this.args.priceList }));
        next(() => !this.isDestroying && this.args.place());
    };

    get title() {
        return this.intl.t('pallet.ui.selling.asked-asked-free-free-at-name', { asked: this.f.num(this.line.asked), free: this.f.num(this.line.have.free), name: this.args.warehouse.name });
    }

    get places() {
        return (this.found?.places ?? []).map((place) => ({
            ...place,
            note: place.holders.length
                ? this.intl.t('pallet.ui.selling.orders-holds-units', { orders: place.holders.join(', '), units: this.f.num(place.held) })
                : place.is_here
                  ? this.olderOf(place)
                  : this.intl.t('pallet.ui.selling.other-warehouse'),
        }));
    }

    /** Units nobody holds yet, but that orders placed before this one will take first. */
    olderOf({ on_hand: there, held, free }) {
        const units = there - held - free;
        return units > 0 ? this.intl.t('pallet.ui.selling.units-for-older-orders', { units: this.f.num(units) }) : '—';
    }

    get incoming() {
        const list = this.found?.incoming ?? [];
        return {
            units: list.reduce((sum, po) => sum + po.units, 0),
            note: list.length
                ? list.map((po) => `${po.order} · ${this.f.date(po.expected, this.intl.t('pallet.ui.selling.no-date'))}`).join(', ')
                : this.intl.t('pallet.ui.selling.no-open-po'),
        };
    }

    get options() {
        const { found, f } = this;
        const { short, asked, have } = this.line;
        const num = (value) => f.num(value);
        const elsewhere = (found?.places ?? []).filter((place) => !place.is_here && place.free > 0);
        const plan = this.line.plan ?? { kind: 'partial' };
        return [
            {
                id: 'partial',
                text: have.free
                    ? this.intl.t('pallet.ui.selling.allocate-free-backorder-short', { free: num(have.free), short: num(short) })
                    : this.intl.t('pallet.ui.selling.backorder-all-short', { short: num(short) }),
                note: this.args.rule === 'backorder' ? this.intl.t('pallet.ui.selling.order-default') : null,
                choice: { kind: 'partial' },
            },
            ...elsewhere.flatMap((place) => {
                const units = num(Math.min(short, place.free));
                return [
                    {
                        id: `transfer-${place.uuid}`,
                        text: this.intl.t('pallet.ui.selling.hold-units-at-name-transfer-in', { units, name: place.name }),
                        note: this.intl.t('pallet.ui.selling.one-delivery'),
                        choice: { kind: 'transfer', warehouse_uuid: place.uuid, name: place.name },
                    },
                    {
                        id: `second-${place.uuid}`,
                        text: this.intl.t('pallet.ui.selling.ship-units-from-name', { units, name: place.name }),
                        note: this.intl.t('pallet.ui.selling.second-shipment-2'),
                        choice: { kind: 'second', warehouse_uuid: place.uuid, name: place.name },
                    },
                ];
            }),
            ...(found?.substitutes ?? [])
                .filter((row) => row.is_enough)
                .slice(0, 2)
                .map((row) => ({
                    id: `${row.product_uuid}|${row.variant_uuid}`,
                    text: this.intl.t('pallet.ui.selling.substitute-name-for-short', { name: row.name, short: num(short) }),
                    note: this.intl.t('pallet.ui.selling.sku-free-free', { sku: row.sku ?? '—', free: num(row.free) }),
                    choice: { kind: 'substitute', units: short, row },
                })),
            ...(have.free && have.free < asked
                ? [
                      {
                          id: 'quantity',
                          text: this.intl.t('pallet.ui.selling.change-the-quantity-to-free', { free: num(have.free) }),
                          note: null,
                          choice: { kind: 'quantity', units: have.free },
                      },
                  ]
                : []),
        ].map((one) => ({ ...one, isOn: this.choice ? this.choice === one.id : one.choice.kind === plan.kind && (one.choice.warehouse_uuid ?? null) === (plan.warehouse_uuid ?? null) }));
    }

    pick = (one) => {
        this.choice = one.id;
    };

    apply = () => {
        const one = this.options.find((row) => row.isOn) ?? this.options[0];
        this.args.onClose();
        this.args.onPick(one.choice);
    };
}
