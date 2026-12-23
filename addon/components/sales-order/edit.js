import { tracked } from '@glimmer/tracking';
import { registerDestructor } from '@ember/destroyable';
import SellingForm from '../../utils/selling-form';

/** Edits an order that was placed: what may still change, what is locked and why, and what saving lets go. `@args`: `order`. */
export default class SalesOrderEditComponent extends SellingForm {
    flowName = 'sales-order/edit';

    @tracked review = null;
    @tracked tell = false;
    @tracked isAdding = false;
    #reviewTimer = null;

    constructor() {
        super(...arguments);
        registerDestructor(this, () => clearTimeout(this.#reviewTimer));
    }

    /** After each change: what a save would do, from the server. */
    check() {
        super.check();
        clearTimeout(this.#reviewTimer);
        this.#reviewTimer = setTimeout(() => !this.isDestroying && this.readReview(), 300);
    }

    readReview = () => (this.isDirty ? this.read('review', () => this.api.post(`sales-orders/${this.order.uuid}/review`, { order: this.payload })) : (this.review = null));

    edit = (key) => (value) => {
        this.touched.add(key);
        this.draft = { ...this.draft, [key]: value?.target ? value.target.value : value };
        this.error = null;
        this.check();
    };

    whyLocked(field) {
        return this.order?.locked?.find?.((lock) => lock.field === field)?.why ?? null;
    }

    get houseLock() {
        return this.whyLocked('warehouse_uuid');
    }

    get customerLock() {
        return this.whyLocked('customer_uuid');
    }

    get addressLock() {
        return this.whyLocked('ship_to');
    }

    get lineLock() {
        return this.whyLocked('lines');
    }

    get lockText() {
        return [...new Set((this.order?.locked ?? []).map((lock) => lock.why))].join(' ');
    }

    get rows() {
        const { sent, f } = this;
        const was = new Map((this.order?.lines ?? []).map((line) => [line.uuid, line]));
        const gone = new Map();
        (this.review?.released ?? []).forEach((hold) => gone.set(hold.line, (gone.get(hold.line) ?? 0) + hold.units));
        return this.lines.map((line, index) => {
            const old = was.get(line.uuid);
            const held = old ? old.allocated + old.reserved : 0;
            const least = old ? old.shipped + old.picked : 0;
            const units = Number(line.quantity) || 0;
            const released = old ? Math.max(0, held - Math.max(0, units - old.shipped)) : 0;
            return {
                ...line,
                line,
                was: old ? f.num(old.quantity) : '—',
                isNew: !old,
                isChanged: !old || units !== old.quantity || sent[index].unit_price !== old.unit_price || sent[index].discount !== Number(old.discount),
                isLess: units < least,
                holds: released ? this.intl.t('pallet.ui.selling.releases-units', { units: f.num(released) }) : null,
                held: held ? this.intl.t('pallet.ui.selling.units-held', { units: f.num(held) }) : '—',
                least: least ? this.intl.t('pallet.ui.selling.units-are-already-picked-or-shipped', { units: f.num(least) }) : null,
                noPrice: sent[index].unit_price === null,
                total: this.netOf(sent[index]),
            };
        });
    }

    get changeNames() {
        const name = {
            customer: this.intl.t('pallet.ui.selling.customer'),
            contact: this.intl.t('pallet.ui.selling.contact-2'),
            ship_to: this.intl.t('pallet.ui.selling.ship-to'),
            bill_to: this.intl.t('pallet.ui.selling.bill-to'),
            ship_from: this.intl.t('pallet.ui.selling.ship-from'),
            ship_by: this.intl.t('pallet.ui.selling.ship-by'),
            customer_po: this.intl.t('pallet.ui.selling.customer-po'),
            price_list: this.intl.t('pallet.ui.selling.price-list'),
            delivery_method: this.intl.t('pallet.ui.selling.delivery'),
            priority: this.intl.t('pallet.ui.selling.priority'),
            allocation_rule: this.intl.t('pallet.ui.selling.allocation'),
            min_shelf_days: this.intl.t('pallet.ui.selling.shelf-life'),
            allow_partial: this.intl.t('pallet.ui.selling.partial-shipments'),
            short_rule: this.intl.t('pallet.ui.selling.short-lines'),
            shipping: this.intl.t('pallet.ui.selling.shipping'),
            customer_note: this.intl.t('pallet.ui.selling.note-to-customer'),
            internal_note: this.intl.t('pallet.ui.selling.internal-note'),
            quantity: this.intl.t('pallet.ui.selling.quantity'),
            unit_price: this.intl.t('pallet.ui.selling.price-2'),
            discount: this.intl.t('pallet.ui.selling.discount'),
            tax_name: this.intl.t('pallet.ui.selling.tax'),
            added: this.intl.t('pallet.ui.selling.added'),
            removed: this.intl.t('pallet.ui.selling.removed'),
        };
        return (this.review?.changes ?? []).map((change) => (change.line ? `${change.line} ${name[change.field]}` : name[change.field]));
    }

    get writes() {
        const { review, f } = this;
        if (!review) {
            return [];
        }
        const by = review.changes.find((change) => change.field === 'ship_by');
        return [
            ...review.released.map((hold) => ({
                badge: this.intl.t('pallet.ui.selling.released-2'),
                tone: 'pk-neu',
                text: this.intl.t('pallet.ui.selling.units-product-back-to-free-stock', {
                    units: f.num(hold.units),
                    product: hold.sku ?? hold.product,
                    place: [hold.warehouse, hold.lot].filter(Boolean).join(' · '),
                }),
            })),
            {
                badge: this.intl.t('pallet.ui.selling.change-2'),
                tone: 'pk-neu',
                text: [
                    by && this.intl.t('pallet.ui.selling.ship-by-from-to', { from: f.date(by.from), to: f.date(by.to) }),
                    review.before !== review.after
                        ? this.intl.t('pallet.ui.selling.total-from-to', { from: this.money(review.before), to: this.money(review.after) })
                        : this.intl.t('pallet.ui.selling.total-stays-amount', { amount: this.money(review.after) }),
                ]
                    .filter(Boolean)
                    .join(' · '),
            },
        ];
    }

    get email() {
        return this.draft.contact?.email ?? this.customer?.email ?? null;
    }

    get problem() {
        return this.review?.error ?? null;
    }

    startAdding = () => {
        this.isAdding = true;
    };

    save = async () => {
        if (this.busy || !this.isDirty) {
            return;
        }
        const released = this.review?.units ?? 0;
        const answer = await this.store({ tell: this.tell });
        if (!answer) {
            return;
        }
        this.saved = this.shape;
        this.selling.changed();
        this.flow.toast(
            released
                ? this.intl.t('pallet.ui.selling.number-saved-units-released', { number: answer.number, units: this.f.num(released) })
                : this.intl.t('pallet.ui.selling.number-saved', { number: answer.number })
        );
        this.args.close(answer);
    };
}
