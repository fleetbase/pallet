import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';
import { fromField, toField } from '../../utils/local-time';

const MINUTE = 60000;

/** Keeps units for an order, a quote, a customer or nobody in particular. `@args`: `product`, `quantity`, `warehouse`, `row`. */
export default class InventoryHoldComponent extends PkComponent {
    @tracked draft = { product: null, variant: '', warehouse: null, lot: '', quantity: this.args.args.quantity || 1, type: 'hard', note: '' };
    @tracked against = 'order';
    @tracked subject = null;
    @tracked subjects = [];
    @tracked until = '1440';
    @tracked date = '';
    @tracked preview = null;
    @tracked isChanged = false;
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.isChanged && this.draft.product
                ? {
                      title: this.intl.t('pallet.ui.reservations.leave-without-holding-it'),
                      body: this.intl.t('pallet.ui.reservations.what-you-entered-is-not-kept'),
                      accept: this.intl.t('pallet.ui.reservations.leave'),
                      cancel: this.intl.t('pallet.ui.reservations.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
        registerDestructor(this, () => clearTimeout(this.#timer));
    }

    async start() {
        await Promise.resolve();
        const { product, warehouse, row } = this.args.args;
        this.draft = { ...this.draft, product: product ?? null, warehouse: warehouse ?? row?.warehouse ?? null };
        this.findSubjects();
        this.look();
    }

    didPut(field, key) {
        this.isChanged = true;
        if (key === 'product' || key === 'warehouse') {
            this.draft = { ...this.draft, lot: '', ...(key === 'product' ? { variant: '' } : {}) };
        }
        this.look();
    }

    /* ── For whom ───────────────────────────────────────────────────────── */

    get kinds() {
        return [
            { id: 'order', name: this.intl.t('pallet.ui.reservations.sales-order') },
            { id: 'quote', name: this.intl.t('pallet.ui.reservations.quote') },
            { id: 'customer', name: this.intl.t('pallet.ui.reservations.customer') },
            { id: 'none', name: this.intl.t('pallet.ui.reservations.nothing') },
        ];
    }

    setAgainst = (kind) => {
        this.against = kind;
        this.subject = null;
        this.isChanged = true;
        this.findSubjects();
    };

    findSubjects() {
        return this.against === 'none' ? null : this.read('subjects', () => this.api.get('holds/subjects', { kind: this.against }));
    }

    subOf = (one) => one.sub;

    setSubject = (subject) => {
        this.subject = subject;
        this.isChanged = true;
        const valid = this.against === 'quote' && subject?.valid_until;
        if (valid && Date.parse(valid) > Date.now()) {
            this.until = 'date';
            this.date = toField(valid);
        }
    };

    /* ── How long ───────────────────────────────────────────────────────── */

    get times() {
        return [
            { id: '30', name: this.intl.t('pallet.ui.reservations.n-30-min') },
            { id: '1440', name: this.intl.t('pallet.ui.reservations.n-24-h') },
            { id: '10080', name: this.intl.t('pallet.ui.reservations.n-7-days') },
            { id: 'date', name: this.intl.t('pallet.ui.reservations.date') },
            { id: 'never', name: this.intl.t('pallet.ui.reservations.never'), isOff: this.preview?.never_ok === false },
        ];
    }

    setUntil = (id) => {
        this.until = id;
        this.isChanged = true;
        if (id === 'date' && !this.date) {
            this.date = toField(new Date(Date.now() + 1440 * MINUTE));
        }
    };

    get expires() {
        return (
            { never: null, date: fromField(this.date) }[this.until] ??
            (this.until === 'never' || this.until === 'date' ? null : new Date(Date.now() + Number(this.until) * MINUTE).toISOString())
        );
    }

    /* ── What is free ───────────────────────────────────────────────────── */

    look() {
        clearTimeout(this.#timer);
        const { product, warehouse, variant, lot, quantity, type } = this.draft;
        if (!product || !warehouse) {
            this.preview = null;
            return;
        }
        this.#timer = setTimeout(() => {
            this.loadError = null;
            this.read('preview', () =>
                this.api.post('holds/preview', { product: product.uuid ?? product.public_id, warehouse: warehouse.uuid ?? warehouse.public_id, variant, lot, quantity, type })
            );
        }, 200);
    }

    get effects() {
        const { preview, draft, f } = this;
        const take = preview.fits ? Number(draft.quantity) : 0;
        const isSoft = draft.type === 'soft';
        const gives = preview.gives_way;
        return [
            { name: this.intl.t('pallet.ui.reservations.on-hand'), now: preview.on_hand, then: preview.on_hand },
            { name: this.intl.t('pallet.ui.reservations.reserved-hard'), now: preview.hard, then: preview.hard + (isSoft ? 0 : take) },
            { name: this.intl.t('pallet.ui.reservations.reserved-soft'), now: preview.soft, then: preview.soft + (isSoft ? take : 0) - (take ? gives : 0) },
            { name: this.intl.t('pallet.ui.reservations.in-quality-control'), now: preview.quarantined, then: preview.quarantined },
            { name: this.intl.t('pallet.ui.reservations.available-to-sell'), now: preview.available, then: preview.available - take + (take ? gives : 0), isLast: true },
        ].map((row) => ({ ...row, now: f.num(row.now), then: f.num(row.then), isMoved: row.now !== row.then }));
    }

    get needsVariant() {
        return Boolean(this.preview?.variants.length) && !this.draft.variant;
    }

    get isReady() {
        return Boolean(this.preview?.fits) && !this.needsVariant && (this.against === 'none' || Boolean(this.subject)) && (this.until !== 'date' || Boolean(this.date));
    }

    save = async () => {
        const { product, warehouse, ...draft } = this.draft;
        const body = await this.act('save', () =>
            this.api.post('holds', {
                ...draft,
                product: product.uuid ?? product.public_id,
                warehouse: warehouse.uuid ?? warehouse.public_id,
                expires_at: this.expires,
                against: this.against,
                subject: this.subject?.uuid ?? null,
            })
        );
        if (body) {
            this.isChanged = false;
            this.api.changed('holds', 'stock', 'locations', 'products');
            const [first] = body.holds;
            this.flow.toast({ text: this.intl.t('pallet.ui.reservations.n-held-as-number', { n: this.f.num(draft.quantity), number: first.number }) });
            this.args.close(body.holds);
        }
    };
}
