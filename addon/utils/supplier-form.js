import { tracked } from '@glimmer/tracking';
import { currencies } from '@fleetbase/ember-ui/utils/get-currency';
import Sourcing, { STATUSES, TYPES, countryName, fromPrice, toPrice } from './supplier';

const MOMENT = 350;
const ADDRESS = ['street1', 'street2', 'building', 'district', 'city', 'province', 'postal_code', 'country'];
const PLACE = [...ADDRESS, 'lat', 'lng'];
const TERMS = ['currency', 'payment_terms', 'incoterms', 'lead_time_days', 'min_order', 'free_freight', 'tax', 'over_receipt', 'qc_first', 'must_confirm'];
const AMOUNTS = ['min_order', 'free_freight'];
const INCOTERMS = ['EXW', 'FCA', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP', 'FAS', 'FOB', 'CFR', 'CIF'];

/**
 * What is typed about a supplier, for the sheet that makes one and for the document while it is edited. It keeps what
 * was saved beside what is typed, so a field can say what it was, and looks for suppliers that are already there.
 */
export default class SupplierForm {
    @tracked draft;
    @tracked choices = null;
    @tracked countries = [];
    @tracked alike = [];
    @tracked refused = {};
    @tracked hasTried = false;
    @tracked query = '';
    @tracked found = null;
    @tracked products = null;

    #timers = {};

    constructor(host, record = null) {
        this.host = host;
        this.record = record;
        this.sourcing = new Sourcing(host);
        this.saved = this.read(record);
        this.draft = this.saved;
        this.begin();
    }

    get intl() {
        return this.host.intl;
    }

    get f() {
        return this.host.f;
    }

    get api() {
        return this.host.api;
    }

    get isNew() {
        return !this.record;
    }

    async begin() {
        this.host.fetch
            .get('lookup/countries', { columns: ['name', 'cca2'] })
            .then(
                (rows) =>
                    !this.host.isDestroying &&
                    (this.countries = rows
                        .map(({ name, cca2 }) => ({ id: cca2, name: typeof name === 'string' ? name : name?.common }))
                        .sort((one, other) => one.name.localeCompare(other.name)))
            )
            .catch(() => null);
        const [choices, body] = await Promise.all([
            this.api.get('suppliers/form').catch(() => null),
            this.record ? this.api.get(`suppliers/${this.record.uuid}/products`).catch(() => null) : null,
        ]);
        if (!this.host.isDestroying) {
            this.choices = choices;
            this.products = body?.rows ?? null;
        }
    }

    read(record) {
        const terms = record?.terms ?? {};
        const currency = record?.currency ?? this.f.homeCurrency();
        const place = record?.address ?? {};
        return {
            name: record?.name ?? '',
            code: record?.code ?? '',
            type: record?.type ?? '',
            status: record?.status ?? 'active',
            hold_reason: record?.hold_reason ?? '',
            tax_number: record?.tax_number ?? '',
            contact_name: '',
            email: record?.email ?? '',
            phone: record?.phone ?? '',
            website_url: record?.website_url ?? '',
            notes: record?.notes ?? '',
            currency,
            payment_terms: terms.payment_terms ?? '',
            incoterms: terms.incoterms ?? '',
            lead_time_days: terms.lead_time_days ?? '',
            min_order: fromPrice(terms.min_order, currency),
            free_freight: fromPrice(terms.free_freight, currency),
            tax: terms.tax ?? '',
            over_receipt: terms.over_receipt ?? '',
            qc_first: Boolean(terms.qc_first),
            must_confirm: Boolean(terms.must_confirm),
            preferred: [...(record?.preferred_products ?? [])].sort(),
            ...Object.fromEntries(ADDRESS.map((key) => [key, place[key] ?? ''])),
            country: place.country ?? record?.country ?? '',
            lat: place.lat ?? null,
            lng: place.lng ?? null,
        };
    }

    /* ── Typing ─────────────────────────────────────────────────────────── */

    put(key, value) {
        this.draft = { ...this.draft, [key]: value };
        this.host.error = null;
        if (this.refused[key]) {
            this.refused = { ...this.refused, [key]: null };
        }
        if (this.isNew && ['name', 'code', 'tax_number', 'email'].includes(key)) {
            this.later('alike', this.lookAlike);
        }
    }

    /** An amount as `<PkMoney>` takes it (the stored amount) and gives it back; the draft keeps it as text. */
    amountOf = (key) => toPrice(this.draft[key], this.draft.currency);
    setAmount = (key) => (amount) => this.put(key, amount === null ? '' : fromPrice(amount, this.draft.currency));

    type = (key) => (event) => this.put(key, event.target.type === 'checkbox' ? event.target.checked : event.target.value);
    pick = (key) => (row) => this.put(key, row?.id ?? row?.name ?? '');
    flip = (key) => this.put(key, !this.draft[key]);

    later(name, run) {
        clearTimeout(this.#timers[name]);
        this.#timers[name] = setTimeout(() => !this.host.isDestroying && run(), MOMENT);
    }

    lookAlike = async () => {
        const { name, code, tax_number, email } = this.draft;
        const asked = JSON.stringify([name, code, tax_number, email]);
        this.asked = asked;
        const body = name.trim().length > 2 || code || tax_number || email ? await this.api.get('suppliers/alike', { name, code, tax_number, email }).catch(() => null) : null;
        if (this.asked === asked && !this.host.isDestroying) {
            this.alike = body?.suppliers ?? [];
        }
    };

    /** The one it may be a second time, with what says so. */
    get twin() {
        const [one] = this.alike;
        return one && { ...one, label: one.code ? `${one.name} (${one.code})` : one.name };
    }

    openTwin = () => {
        const { twin } = this;
        this.host.args.close?.({ went: true });
        this.host.openRoute('catalog.suppliers.index.details', twin.id);
    };

    /* ── What the fields offer ──────────────────────────────────────────── */

    get types() {
        return TYPES.map((id) => ({ id, name: this.sourcing.typeName(id) }));
    }

    /** One that exists is archived from the danger zone, with what stops it. */
    get statuses() {
        return STATUSES.filter((id) => id !== 'archived' || this.draft.status === 'archived').map((id) => ({ id, name: this.sourcing.statusName(id) }));
    }

    currencies = [...new Map(currencies.filter((one) => !one.hidden).map((one) => [one.code, { id: one.code, name: one.code, title: one.title }])).values()].sort((one, other) =>
        one.id.localeCompare(other.id)
    );

    titleOf = (row) => row.title;

    get currency() {
        return { id: this.draft.currency, name: this.draft.currency };
    }

    pickCurrency = (row) => this.put('currency', row?.id ?? this.f.homeCurrency());

    get payments() {
        return [
            ...new Set(
                [
                    this.saved.payment_terms,
                    this.intl.t('pallet.ui.suppliers.due-on-receipt'),
                    'Net 7',
                    'Net 15',
                    'Net 30',
                    'Net 45',
                    'Net 60',
                    'Net 90',
                    this.intl.t('pallet.ui.suppliers.cash-on-delivery'),
                    this.intl.t('pallet.ui.suppliers.n-50-deposit'),
                    this.intl.t('pallet.ui.suppliers.prepaid'),
                ].filter(Boolean)
            ),
        ].map((name) => ({ name }));
    }

    get payment() {
        return this.draft.payment_terms ? { name: this.draft.payment_terms } : null;
    }

    pickPayment = (row) => this.put('payment_terms', row?.name ?? '');
    writePayment = (text) => this.put('payment_terms', text);

    incoterms = INCOTERMS.map((id) => ({ id, name: id }));

    get incoterm() {
        return this.draft.incoterms ? { id: this.draft.incoterms, name: this.draft.incoterms } : null;
    }

    get taxes() {
        const names = (this.choices?.taxes ?? []).map((tax) => tax.name);
        return [...new Set([this.saved.tax, ...names].filter(Boolean))];
    }

    get companyOver() {
        return this.choices?.over_receipt ?? this.record?.company_over_receipt ?? null;
    }

    get unit() {
        return this.f.symbol(this.draft.currency);
    }

    get country() {
        const { country } = this.draft;
        return country ? { id: country, name: countryName(country) } : null;
    }

    codeOf = (row) => row.id;

    /* ── An address, by searching ───────────────────────────────────────── */

    search = (event) => {
        this.query = event.target.value;
        const query = this.query.trim();
        if (query.length < 3) {
            clearTimeout(this.#timers.place);
            this.found = null;
            return;
        }
        this.later('place', async () => {
            const places = await this.host.fetch.get('geocoder/query', { query }).catch(() => []);
            if (this.query.trim() === query && !this.host.isDestroying) {
                this.found = (Array.isArray(places) ? places : []).slice(0, 5).map((place) => ({ place, text: lineOf(place) }));
            }
        });
    };

    onSearchKey = (event) => {
        if (event.key === 'Escape' && this.found) {
            event.stopPropagation();
            event.preventDefault();
            this.found = null;
        } else if (event.key === 'Enter') {
            event.preventDefault();
            this.found?.length && this.choose(this.found[0]);
        }
    };

    choose = ({ place }) => {
        const [lng, lat] = place.location?.coordinates ?? [];
        this.draft = { ...this.draft, ...Object.fromEntries(ADDRESS.map((key) => [key, place[key] ?? ''])), lat: lat ?? null, lng: lng ?? null };
        this.query = '';
        this.found = null;
    };

    /** Takes what was typed as the street, for a place the search does not know. */
    useTyped = () => {
        this.draft = { ...this.draft, ...Object.fromEntries(ADDRESS.filter((key) => key !== 'country').map((key) => [key, ''])), street1: this.query.trim(), lat: null, lng: null };
        this.query = '';
        this.found = null;
    };

    /** An address that was typed and not picked is kept as it was typed. */
    settle() {
        if (this.query.trim()) {
            this.useTyped();
        }
    }

    clearPlace = () => {
        this.draft = { ...this.draft, ...Object.fromEntries(ADDRESS.filter((key) => key !== 'country').map((key) => [key, ''])), lat: null, lng: null };
    };

    get address() {
        return lineOf({ ...this.draft, country: null });
    }

    /* ── Preferred for ──────────────────────────────────────────────────── */

    get preferredRows() {
        return (this.products ?? []).map((row) => ({ ...row, isOn: this.draft.preferred.includes(row.product_uuid) }));
    }

    flipPreferred = (row) => {
        const list = this.draft.preferred;
        this.put('preferred', (list.includes(row.product_uuid) ? list.filter((id) => id !== row.product_uuid) : [...list, row.product_uuid]).sort());
    };

    /* ── What changed ───────────────────────────────────────────────────── */

    get changed() {
        return Object.keys(this.draft).filter((key) => String(this.draft[key] ?? '') !== String(this.saved[key] ?? ''));
    }

    /** Changes as a person counts them: an address is one, whatever is in it. */
    get count() {
        const keys = this.changed;
        return keys.filter((key) => !PLACE.includes(key) || key === 'country').length + (keys.some((key) => PLACE.includes(key) && key !== 'country') ? 1 : 0);
    }

    /** "was Net 30" under a changed field of a supplier that exists. */
    was = (key) => {
        if (this.isNew || !this.changed.includes(key)) {
            return null;
        }
        const value = this.saved[key];
        const actual = key === 'lead_time_days' ? this.record.figures?.lead?.average : null;
        const was =
            value === '' || value === null
                ? this.intl.t('pallet.ui.suppliers.was-not-set')
                : this.intl.t('pallet.ui.suppliers.was-value', { value: AMOUNTS.includes(key) ? `${this.unit}${value}` : value });
        return actual ? this.intl.t('pallet.ui.suppliers.was-actual-days', { was, days: this.f.num(actual) }) : was;
    };

    /** What a change of the terms means for orders, before it is saved. */
    get effects() {
        const { changed, draft, saved, record } = this;
        if (this.isNew) {
            return [];
        }
        const open = record.figures?.open_orders ?? 0;
        const has = (key) => changed.includes(key);
        const list = [];
        if (open && (has('payment_terms') || has('lead_time_days') || has('incoterms') || has('currency') || has('tax'))) {
            const kept = has('payment_terms') && saved.payment_terms ? saved.payment_terms : null;
            list.push({
                icon: 'inbox',
                text: kept
                    ? this.intl.t('pallet.ui.suppliers.count-open-pos-keep-terms-and', { count: open, terms: kept })
                    : this.intl.t('pallet.ui.suppliers.count-open-pos-keep-their-terms', { count: open }),
            });
        }
        if (has('lead_time_days') && draft.lead_time_days !== '') {
            list.push({ icon: 'calendar', text: this.intl.t('pallet.ui.suppliers.new-pos-expect-delivery-days-days', { days: Number(draft.lead_time_days) }) });
            list.push({ icon: 'chart', text: this.intl.t('pallet.ui.suppliers.on-time-is-still-measured-against') });
        }
        if (has('currency')) {
            list.push({ icon: 'calculator', text: this.intl.t('pallet.ui.suppliers.new-pos-are-written-in-currency', { currency: draft.currency }) });
        }
        if (has('over_receipt')) {
            const percent = draft.over_receipt === '' ? this.companyOver : draft.over_receipt;
            list.push({ icon: 'plus', text: this.intl.t('pallet.ui.suppliers.receiving-accepts-up-to-percent-over', { percent: this.f.num(percent) }) });
        }
        if (has('status')) {
            const text = {
                on_hold: this.intl.t('pallet.ui.suppliers.new-pos-are-blocked-the-ones'),
                prospective: this.intl.t('pallet.ui.suppliers.nothing-can-be-ordered-until-it'),
                active: this.intl.t('pallet.ui.suppliers.new-pos-can-be-sent-again'),
            }[draft.status];
            text && list.push({ icon: 'shield', text });
        }
        if (has('preferred')) {
            list.push({ icon: 'star', text: this.intl.t('pallet.ui.suppliers.low-stock-suggestions-use-it-for', { count: draft.preferred.length }) });
        }
        if (has('qc_first') && draft.qc_first) {
            list.push({ icon: 'scan', text: this.intl.t('pallet.ui.suppliers.its-first-3-deliveries-go-to') });
        }
        return list;
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get issues() {
        const { draft } = this;
        const issues = {};
        if (!draft.name.trim()) {
            issues.name = this.intl.t('pallet.ui.suppliers.give-the-supplier-a-name');
        }
        if (this.isNew && draft.status !== 'prospective' && !draft.email.trim()) {
            issues.email = this.intl.t('pallet.ui.suppliers.pos-need-an-address-to-go');
        } else if (draft.email.trim() && !/^\S+@\S+\.\S+$/.test(draft.email.trim())) {
            issues.email = this.intl.t('pallet.ui.suppliers.that-is-not-an-email-address');
        }
        for (const key of ['lead_time_days', 'min_order', 'free_freight', 'over_receipt']) {
            if (draft[key] !== '' && !(Number(String(draft[key]).replace(/,/g, '')) >= 0)) {
                issues[key] = this.intl.t('pallet.ui.suppliers.type-a-number');
            }
        }
        return issues;
    }

    get shown() {
        return { ...(this.hasTried ? this.issues : {}), ...Object.fromEntries(Object.entries(this.refused).filter(([, text]) => text)) };
    }

    get payload() {
        const { draft } = this;
        const keys = this.isNew ? Object.keys(draft) : this.changed;
        const body = {};
        const terms = {};
        keys.forEach((key) => {
            if (TERMS.includes(key)) {
                terms[key] = AMOUNTS.includes(key) ? toPrice(draft[key], draft.currency) : draft[key] === '' ? null : draft[key];
            } else if (!PLACE.includes(key)) {
                body[key] = draft[key];
            }
        });
        if (!this.isNew && keys.includes('currency')) {
            AMOUNTS.forEach((key) => (terms[key] = toPrice(draft[key], draft.currency)));
        }
        if (Object.keys(terms).length) {
            body.terms = terms;
        }
        if (keys.some((key) => PLACE.includes(key))) {
            body.address = Object.fromEntries(PLACE.map((key) => [key, draft[key]]));
            body.country = draft.country;
        }
        if (this.isNew) {
            delete body.preferred;
            delete body.hold_reason;
            body.type = draft.type || null;
            body.billing_same = true;
        }
        return body;
    }

    /** @return {Promise<object | undefined>} the supplier, or nothing when something stopped it, which the form then shows */
    save = async () => {
        this.hasTried = true;
        this.settle();
        if (Object.keys(this.issues).length) {
            return undefined;
        }
        const body = await this.host.act('save', () =>
            this.isNew ? this.api.post('suppliers/form', { supplier: this.payload }) : this.api.put(`suppliers/${this.record.uuid}/document`, { supplier: this.payload })
        );
        if (!body) {
            this.refused = this.host.refusal?.issues ?? {};
            return undefined;
        }
        this.api.changed('suppliers', 'products');
        return body;
    };

    discard = () => {
        this.draft = this.saved;
        this.refused = {};
        this.hasTried = false;
    };
}

/** One line of an address, whichever parts it has. */
export function lineOf(place) {
    return [place?.street1, place?.street2, place?.building, place?.district, [place?.city, place?.postal_code].filter(Boolean).join(' '), place?.country && countryName(place.country)]
        .filter(Boolean)
        .join(', ');
}
