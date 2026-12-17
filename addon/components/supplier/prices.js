import PkComponent, { tracked } from '../../utils/pk-component';
import Sourcing from '../../utils/supplier';

const MOMENT = 400;

/** A price list from a spreadsheet: upload it, say what its columns are, look at every change, apply. */
export default class SupplierPricesComponent extends PkComponent {
    @tracked review = null;
    @tracked step = 0;
    @tracked isOver = false;
    @tracked done = null;

    sourcing = new Sourcing(this);
    #timer = null;

    constructor() {
        super(...arguments);
        this.args.guard?.(() =>
            this.review && !this.done
                ? {
                      title: this.intl.t('pallet.ui.suppliers.leave-without-applying'),
                      body: this.intl.t('pallet.ui.suppliers.no-price-has-changed-yet-you'),
                      accept: this.intl.t('pallet.ui.suppliers.leave'),
                  }
                : null
        );
    }

    get supplier() {
        return this.args.args.supplier;
    }

    get path() {
        return `suppliers/${this.supplier.uuid}/price-lists`;
    }

    steps = [
        this.intl.t('pallet.ui.suppliers.upload'),
        this.intl.t('pallet.ui.suppliers.map-columns'),
        this.intl.t('pallet.ui.suppliers.preview-changes'),
        this.intl.t('pallet.ui.suppliers.apply'),
    ];

    /* ── Upload ─────────────────────────────────────────────────────────── */

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    out = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.start(event.dataTransfer.files[0]);
    };

    choose = (event) => {
        this.start(event.target.files[0]);
        event.target.value = '';
    };

    start = async (file) => {
        if (!file) {
            return;
        }
        const review = await this.act('upload', () => this.api.upload(this.path, file));
        if (review) {
            this.review = review;
            this.step = review.missing.length ? 1 : 2;
        }
    };

    /* ── Map ────────────────────────────────────────────────────────────── */

    get fieldNames() {
        return [
            { id: '', name: this.intl.t('pallet.ui.suppliers.ignore') },
            { id: 'supplier_sku', name: this.intl.t('pallet.ui.suppliers.supplier-sku') },
            { id: 'sku', name: this.intl.t('pallet.ui.suppliers.our-sku') },
            { id: 'pack', name: this.intl.t('pallet.ui.suppliers.pack') },
            { id: 'price', name: this.intl.t('pallet.ui.suppliers.price') },
            { id: 'break', name: this.intl.t('pallet.ui.suppliers.price-break') },
            { id: 'moq', name: this.intl.t('pallet.ui.suppliers.moq') },
            { id: 'lead_time', name: this.intl.t('pallet.ui.suppliers.lead-time') },
        ];
    }

    adjust = async (change) => {
        const review = await this.act('adjust', () => this.api.put(`${this.path}/${this.review.id}`, change));
        if (review) {
            this.review = review;
        }
    };

    map = (index, event) => {
        const { value } = event.target;
        const isOnce = value && value !== 'break';
        this.adjust({ mapping: this.review.columns.map((column, at) => (at === index ? value || 'ignore' : isOnce && column.field === value ? 'ignore' : column.field)) });
    };

    setHead = (key) => (event) => {
        const { value } = event.target;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.adjust({ [key]: value || null }), MOMENT);
    };

    setCurrency = (row) => row && this.adjust({ currency: row.id });

    get currencies() {
        return [...new Set([this.supplier.currency, this.f.homeCurrency(), ...(typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('currency') : [])])].map((id) => ({
            id,
            name: id,
        }));
    }

    get currency() {
        return { id: this.review.currency, name: this.review.currency };
    }

    get missing() {
        const names = { price: this.intl.t('pallet.ui.suppliers.price-2'), supplier_sku: this.intl.t('pallet.ui.suppliers.supplier-sku-or-your-sku') };
        return this.review?.missing.length
            ? this.intl.t('pallet.ui.suppliers.say-which-column-is-the-fields', {
                  fields: this.review.missing.map((key) => names[key]).join(this.intl.t('pallet.ui.suppliers.and-which-the')),
              })
            : null;
    }

    /* ── Look through ───────────────────────────────────────────────────── */

    get rows() {
        return (this.review?.changes ?? []).map((row) => ({
            ...row,
            ...this.word(row),
            key: `${row.row}-${row.field}`,
            isUnmatched: row.result === 'unmatched',
            isSkipped: row.result === 'skipped',
        }));
    }

    word(row) {
        const { f, review } = this;
        const money = (value, currency) => f.money(value, currency);
        const days = (value) => (value === null ? '—' : this.intl.t('pallet.ui.suppliers.days-d', { days: f.num(value) }));
        const pack = (value) => this.sourcing.packName(value?.size, value?.name) ?? '—';
        const [field, now, fresh] = {
            price: () => [this.intl.t('pallet.ui.suppliers.price'), money(row.now, row.now_currency), money(row.new, review.currency)],
            new: () => [this.intl.t('pallet.ui.suppliers.new'), '—', money(row.new, review.currency)],
            breaks: () => [this.intl.t('pallet.ui.suppliers.breaks'), f.num(row.now), f.num(row.new)],
            moq: () => [this.intl.t('pallet.ui.suppliers.moq'), row.now === null ? '—' : f.num(row.now), typeof row.new === 'number' ? f.num(row.new) : row.new],
            lead_time: () => [this.intl.t('pallet.ui.suppliers.lead-time'), days(row.now), typeof row.new === 'number' ? days(row.new) : row.new],
            pack: () => [this.intl.t('pallet.ui.suppliers.pack'), pack(row.now), pack(row.new)],
            supplier_sku: () => [this.intl.t('pallet.ui.suppliers.supplier-sku'), row.now ?? '—', row.new],
        }[row.field]?.() ?? [f.label(row.field), '—', String(row.new)];
        const percent = row.percent === null ? null : `${f.signed(row.percent)}%`;
        const [text, tone] = {
            changed: () => [percent ? this.intl.t('pallet.ui.suppliers.changed-percent', { percent }) : this.intl.t('pallet.ui.suppliers.changed'), row.percent > 0 ? 'pk-warn' : 'pk-info'],
            new: () => [row.by === 'sku' ? this.intl.t('pallet.ui.suppliers.new-matched-by-sku') : this.intl.t('pallet.ui.suppliers.new'), 'pk-ok'],
            unmatched: () => [this.intl.t('pallet.ui.suppliers.no-match'), 'pk-crit'],
            skipped: () => [this.intl.t('pallet.ui.suppliers.skipped'), 'pk-neu'],
            wrong: () => [this.intl.t('pallet.ui.suppliers.not-a-number'), 'pk-crit'],
        }[row.result]();
        return { fieldName: field, nowText: now, newText: fresh, resultText: text, tone };
    }

    get counts() {
        return this.review?.counts ?? {};
    }

    get open() {
        return (this.counts.unmatched ?? 0) + (this.counts.wrong ?? 0);
    }

    get ready() {
        return (this.counts.changed ?? 0) + (this.counts.new ?? 0);
    }

    get canApply() {
        return Boolean(this.review && !this.missing && (this.ready || this.counts.same));
    }

    get isLater() {
        return this.review.valid_from > new Date().toISOString().slice(0, 10);
    }

    get keeps() {
        return this.isLater
            ? this.intl.t('pallet.ui.suppliers.open-pos-keep-their-costs-new', { date: this.f.date(this.review.valid_from) })
            : this.intl.t('pallet.ui.suppliers.open-pos-keep-their-costs-new-2');
    }

    match = (row, product) => this.adjust({ choices: { [row.row]: product?.product_uuid ?? null } });
    skip = (row) => this.adjust({ choices: { [row.row]: 'skip' } });
    unskip = (row) => this.adjust({ choices: { [row.row]: null } });
    metaOf = (product) => product.sku;

    /* ── Apply ──────────────────────────────────────────────────────────── */

    go = (step) => {
        this.step = step;
    };

    back = () => {
        this.error = null;
        if (this.step === 1) {
            this.review = null;
        }
        this.step -= 1;
    };

    apply = async () => {
        const done = await this.act('apply', () => this.api.post(`${this.path}/${this.review.id}/apply`, { skip: this.open > 0 }));
        if (done) {
            this.done = done;
            this.step = 3;
            this.api.changed('suppliers', 'products');
        }
    };

    finish = () => this.args.close(this.done);

    show = () => {
        const { supplier } = this;
        this.args.close(this.done);
        this.hostRouter.transitionTo('console.pallet.catalog.suppliers.index.details', supplier.public_id, { queryParams: { tab: 'products' } });
    };
}
