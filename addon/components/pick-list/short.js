import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';
import { registerDestructor } from '@ember/destroyable';

const REASONS = ['not_at_location', 'damaged', 'wrong_lot', 'expired', 'other'];

/** Fewer units than a stop wants: how many, why, and where the rest come from. `args`: `{ list, stop, found }`. */
export default class PickListShortComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked found = this.args.args.found ?? null;
    @tracked reason = this.args.args.stop.asked?.reason ?? null;
    @tracked then = null;
    @tracked note = '';
    @tracked plan = null;

    #timer = null;

    constructor() {
        super(...arguments);
        registerDestructor(this, () => clearTimeout(this.#timer));
        if (this.found !== null) {
            this.look();
        }
    }

    get here() {
        return this.args.args.stop;
    }

    get list() {
        return this.args.args.list;
    }

    get place() {
        return this.here.location?.name ?? this.intl.t('pallet.ui.fulfil.no-location');
    }

    get wants() {
        return this.here.quantity;
    }

    get isCounted() {
        return this.found !== null && this.found >= 0 && this.found < this.wants;
    }

    get missing() {
        return this.isCounted ? this.wants - this.found : 0;
    }

    get reasons() {
        return REASONS.map((id) => ({ id, label: this.words.reason(id), isOn: id === this.reason }));
    }

    setFound = (event) => {
        this.found = event.target.value === '' ? null : Math.max(0, parseInt(event.target.value, 10) || 0);
        this.error = null;
        this.plan = null;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.look(), 200);
    };

    look = async () => {
        if (this.isCounted) {
            await this.read('plan', () => this.api.get(`picking/lists/${this.list.public_id}/short`, { stop: this.here.uuid, found: this.found }));
            if (!this.isDestroying && !this.ways.some((way) => way.id === this.then && !way.isOff)) {
                this.then = this.ways.find((way) => !way.isOff)?.id ?? 'leave';
            }
        }
    };

    get ways() {
        const { plan, missing } = this;
        if (!plan || !missing) {
            return [];
        }
        return [
            ...plan.rows.map((row) => ({
                id: row.inventory_uuid,
                row,
                isOff: row.take < 1,
                label: this.intl.t('pallet.ui.fulfil.pick-n-from-place', { n: Math.max(1, row.take), place: row.location ?? this.intl.t('pallet.ui.fulfil.no-location') }),
                note: [
                    row.is_same_lot ? this.intl.t('pallet.ui.fulfil.same-lot') : row.lot ? this.intl.t('pallet.ui.fulfil.lot-lot', { lot: row.lot }) : null,
                    row.is_near ? this.intl.t('pallet.ui.fulfil.same-aisle') : null,
                    row.take < 1 ? this.intl.t('pallet.ui.fulfil.wanted-by-earlier-orders') : this.intl.t('pallet.ui.fulfil.free-after-earlier-orders'),
                ]
                    .filter(Boolean)
                    .join(' · '),
            })),
            {
                id: 'leave',
                label: this.intl.t('pallet.ui.fulfil.leave-short'),
                note: plan.order ? this.intl.t('pallet.ui.fulfil.order-backorders-n', { order: plan.order, n: missing }) : this.intl.t('pallet.ui.fulfil.nothing-else-is-picked'),
            },
            ...(this.here.state !== 'asked' && plan.can_ask
                ? [{ id: 'ask', label: this.intl.t('pallet.ui.fulfil.ask-somebody-to-decide'), note: this.intl.t('pallet.ui.fulfil.pauses-this-stop') }]
                : []),
        ].map((way) => ({ ...way, isOn: way.id === this.then }));
    }

    get way() {
        return this.ways.find((one) => one.isOn);
    }

    get isAsking() {
        return this.then === 'ask';
    }

    get writes() {
        const { way, missing, plan, place, here: stop } = this;
        if (!way) {
            return [];
        }
        if (this.isAsking) {
            return [{ tone: 'pk-warn', name: this.intl.t('pallet.ui.fulfil.stop'), text: this.intl.t('pallet.ui.fulfil.place-waits-go-on-with-the', { place }) }];
        }
        const take = way.row?.take ?? 0;
        const order = plan.order;
        const from = way.row?.location ?? this.intl.t('pallet.ui.fulfil.no-location');
        const sku = stop.product.sku ?? stop.product.name;
        return [
            {
                tone: 'pk-neu',
                name: this.intl.t('pallet.ui.fulfil.picked'),
                text: take
                    ? this.intl.t('pallet.ui.fulfil.found-from-place-then-a-new', { found: this.found, place, take, from })
                    : this.intl.t('pallet.ui.fulfil.found-from-place', { found: this.found, place }),
            },
            {
                tone: 'pk-info',
                name: this.intl.t('pallet.ui.fulfil.hold'),
                text: take
                    ? order
                        ? this.intl.t('pallet.ui.fulfil.take-moved-from-place-to-from', { take, place, from, order })
                        : this.intl.t('pallet.ui.fulfil.take-moved-from-place-to-from-2', { take, place, from })
                    : this.intl.t('pallet.ui.fulfil.n-let-go-at-place', { n: missing, place }),
            },
            {
                tone: 'pk-warn',
                name: this.intl.t('pallet.ui.fulfil.count'),
                text: plan.count
                    ? this.intl.t('pallet.ui.fulfil.number-already-counts-place-sku-n', { number: plan.count, place, sku, n: missing })
                    : this.intl.t('pallet.ui.fulfil.a-count-of-place-sku-n', { place, sku, n: missing }),
            },
            ...(this.reason === 'damaged'
                ? [{ tone: 'pk-warn', name: this.intl.t('pallet.ui.fulfil.stock'), text: this.intl.t('pallet.ui.fulfil.n-into-quality-control', { n: missing }) }]
                : []),
        ];
    }

    get isReady() {
        return this.isCounted && Boolean(this.reason) && Boolean(this.way) && !this.way.isOff;
    }

    get yes() {
        const { found, way } = this;
        return this.isAsking
            ? this.intl.t('pallet.ui.fulfil.ask-and-go-on')
            : way?.row
              ? this.intl.t('pallet.ui.fulfil.confirm-n-and-add-stop', { n: found ?? 0 })
              : this.intl.t('pallet.ui.fulfil.confirm-n', { n: found ?? 0 });
    }

    save = async (event) => {
        event.preventDefault();
        const { way, then } = this;
        const record = await this.act('save', () =>
            this.api.post(`picking/lists/${this.list.public_id}/short`, {
                stop: this.here.uuid,
                found: this.found,
                reason: this.reason,
                then: way.row ? 'replace' : then,
                from: way.row?.inventory_uuid ?? null,
                note: this.note.trim(),
            })
        );
        if (record) {
            this.api.changed('picks', 'waves', 'counts', 'reservations', 'stock', 'sales-orders');
            if (this.isAsking) {
                this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.asked-this-stop-waits-for-an') });
            }
            this.args.close(record);
        } else {
            this.look();
        }
    };
}
