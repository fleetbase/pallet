import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * A shipment that could not post: which units Pallet misses, why, and the ways out. `@args`: `shipment` as the server
 * shows it.
 */
export default class SalesOrderSettleComponent extends PkComponent {
    @tracked shipment = this.args.args.shipment;
    @tracked then = this.hasOther ? 'another' : 'anyway';
    @tracked note = '';

    get gaps() {
        return (this.shipment.problem?.gaps ?? []).map((gap) => ({
            ...gap,
            place: gap.location?.name ?? this.intl.t('pallet.ui.fulfil.no-location-2'),
            why: this.why(gap),
            other: gap.rows[0] ?? null,
        }));
    }

    why({ cause }) {
        if (!cause) {
            return '—';
        }
        const at = this.f.time(cause.at);
        return (
            {
                counted: this.intl.t('pallet.ui.fulfil.count-at-at', { at }),
                adjusted: this.intl.t('pallet.ui.fulfil.adjusted-at-at', { at }),
                moved: this.intl.t('pallet.ui.fulfil.moved-at-at', { at }),
                released: this.intl.t('pallet.ui.fulfil.hold-let-go-at-at', { at }),
                fulfilled: this.intl.t('pallet.ui.fulfil.shipped-at-at', { at }),
                fulfilled_reserved: this.intl.t('pallet.ui.fulfil.shipped-at-at', { at }),
            }[cause.type] ?? this.intl.t('pallet.ui.fulfil.type-at-at', { type: this.f.label(cause.type), at })
        );
    }

    get lead() {
        const [gap] = this.gaps;
        if (!gap) {
            return this.intl.t('pallet.ui.fulfil.something-changed-try-again');
        }
        const { cause } = gap;
        return [
            this.intl.t('pallet.ui.fulfil.n-sku-were-picked-from-place', { n: gap.packed, sku: gap.sku ?? gap.name, place: gap.place, carton: gap.carton, there: gap.there }),
            cause ? `: ${[this.why(gap), cause.reference, cause.by].filter(Boolean).join(', ')}. ` : '. ',
            this.intl.t('pallet.ui.fulfil.nothing-was-changed'),
        ].join('');
    }

    get hasOther() {
        const gaps = this.shipment.problem?.gaps ?? [];
        return gaps.length > 0 && gaps.every((gap) => gap.rows.length);
    }

    get units() {
        return this.gaps.reduce((sum, gap) => sum + gap.gap, 0);
    }

    get ways() {
        const [gap] = this.gaps;
        const isOne = this.gaps.length === 1;
        return [
            {
                id: 'anyway',
                name: this.intl.t('pallet.ui.fulfil.post-anyway-and-count-again'),
                note: isOne ? this.intl.t('pallet.ui.fulfil.place-is-put-right-by-n', { place: gap.place, n: gap.gap }) : this.intl.t('pallet.ui.fulfil.each-location-is-put-right-then'),
            },
            ...(this.hasOther
                ? [
                      {
                          id: 'another',
                          name: isOne
                              ? this.intl.t('pallet.ui.fulfil.post-the-n-from-place-instead', { n: gap.gap, place: gap.other.location ?? this.intl.t('pallet.ui.fulfil.no-location') })
                              : this.intl.t('pallet.ui.fulfil.post-them-from-other-locations-instead'),
                          note: isOne
                              ? [
                                    gap.other.is_same_lot
                                        ? gap.other.lot
                                            ? this.intl.t('pallet.ui.fulfil.same-lot-lot', { lot: gap.other.lot })
                                            : null
                                        : this.intl.t('pallet.ui.fulfil.lot-lot', { lot: gap.other.lot ?? '—' }),
                                    this.intl.t('pallet.ui.fulfil.n-free-there', { n: this.f.num(gap.other.free) }),
                                ]
                                    .filter(Boolean)
                                    .join(', ')
                              : this.gaps.map((one) => `${one.gap} × ${one.other.location ?? '—'}`).join(', '),
                      },
                  ]
                : []),
            {
                id: 'hold',
                name: this.intl.t('pallet.ui.fulfil.hold-the-shipment'),
                note: this.shipment.fleet ? this.intl.t('pallet.ui.fulfil.the-fleet-ops-order-stays-as') : this.intl.t('pallet.ui.fulfil.it-waits-on-the-order-nothing'),
            },
        ].map((way) => ({ ...way, isOn: way.id === this.then }));
    }

    get mustAsk() {
        return this.then === 'anyway' && Boolean(this.shipment.approve_refusal);
    }

    get people() {
        return (this.shipment.approvers ?? []).slice(0, 4).join(', ');
    }

    get yes() {
        return this.mustAsk
            ? this.intl.t('pallet.ui.fulfil.request-approval')
            : {
                  anyway: this.intl.t('pallet.ui.fulfil.post-and-count-again'),
                  another: this.intl.t('pallet.ui.fulfil.post-the-shipment'),
                  hold: this.intl.t('pallet.ui.fulfil.hold-shipment'),
              }[this.then];
    }

    get isAsked() {
        return this.shipment.approval?.status === 'asked';
    }

    hold = () => this.args.close(this.shipment);

    save = async (event) => {
        event.preventDefault();
        if (this.then === 'hold') {
            this.hold();
            return;
        }
        const from = Object.fromEntries(this.gaps.filter((gap) => gap.other).map((gap) => [gap.item, gap.other.inventory_uuid]));
        const then = this.mustAsk ? 'ask' : this.then;
        const shipment = await this.act('settle', () => this.api.post(`shipments/${this.shipment.id}/settle`, { then, from, note: this.note }));
        if (!shipment) {
            return;
        }
        this.api.changed('sales-orders', 'packing', 'stock', 'reservations', 'counts');
        if (shipment.posted_at || then === 'ask') {
            this.flow.toast({
                text:
                    then === 'ask'
                        ? this.intl.t('pallet.ui.fulfil.asked-the-shipment-waits-until-somebody')
                        : this.intl.t('pallet.ui.fulfil.shipped-number', { number: shipment.order.number }),
            });
            this.args.close(shipment);
            return;
        }
        this.shipment = shipment;
        this.error = this.intl.t('pallet.ui.fulfil.it-still-could-not-post-the');
    };
}
