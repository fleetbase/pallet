import { minorPer } from './pk-format';
import { createPurchaseOrder } from './pk-open';

/** Currencies without cents: their amounts are kept whole. */
/** 100, or 1 for a currency kept whole: the same rule as every other amount in Pallet. */
const perUnit = (currency) => minorPer(currency);

/** A typed price as it is kept, with the parts of a cent some parts are priced in. */
export function toPrice(value, currency) {
    const amount = value === null || value === undefined || value === '' ? NaN : Number(String(value).replace(/,/g, ''));
    return Number.isNaN(amount) ? null : Math.round(amount * perUnit(currency) * 1e4) / 1e4;
}

/** A kept price as a field shows it: 215 → 2.15. */
export function fromPrice(value, currency) {
    if (value === null || value === undefined || value === '') {
        return '';
    }
    const amount = Number(value) / perUnit(currency);
    return perUnit(currency) === 1 || !Number.isInteger(Number(value)) ? String(amount) : amount.toFixed(2);
}

export const STATUSES = ['active', 'prospective', 'on_hold', 'archived'];
export const TYPES = ['manufacturer', 'distributor', 'wholesaler', 'service'];

const COUNTRIES = new Map();

/** "Singapore" for SG; a name somebody typed stays. */
export function countryName(code) {
    if (!/^[A-Za-z]{2}$/.test(code ?? '')) {
        return code ?? null;
    }
    const key = code.toUpperCase();
    if (!COUNTRIES.has(key)) {
        let name = key;
        try {
            name = new Intl.DisplayNames(['en'], { type: 'region' }).of(key) ?? key;
        } catch {
            // a code nobody knows is shown as it is
        }
        COUNTRIES.set(key, name);
    }
    return COUNTRIES.get(key);
}

/**
 * Suppliers as the list and the document both speak of them: how a status is worded, and what each action opens.
 * Made with the component it works for: `sourcing = new Sourcing(this)`.
 */
export default class Sourcing {
    constructor(host) {
        this.host = host;
        this.intl = host.intl;
        this.f = host.f;
    }

    get api() {
        return this.host.api;
    }

    get flow() {
        return this.host.flow;
    }

    /* ── Wording ────────────────────────────────────────────────────────── */

    statusName = (status) =>
        ({
            active: this.intl.t('pallet.ui.suppliers.active'),
            on_hold: this.intl.t('pallet.ui.suppliers.on-hold'),
            prospective: this.intl.t('pallet.ui.suppliers.prospective'),
            archived: this.intl.t('pallet.ui.suppliers.archived'),
        })[status] ?? this.f.label(status);

    statusTone = (status) => ({ active: 'pk-ok', on_hold: 'pk-warn', prospective: 'pk-info' })[status] ?? 'pk-neu';

    typeName = (type) =>
        ({
            manufacturer: this.intl.t('pallet.ui.suppliers.manufacturer'),
            distributor: this.intl.t('pallet.ui.suppliers.distributor'),
            wholesaler: this.intl.t('pallet.ui.suppliers.wholesaler'),
            service: this.intl.t('pallet.ui.suppliers.service'),
        })[type] ?? this.f.label(type);

    /** Below 80 is bad, below 90 could be better. */
    onTimeTone = (percent) => (percent === null || percent === undefined ? '' : percent < 80 ? 'pk-t-crit' : percent < 90 ? 'pk-t-warn' : 'pk-t-ok');

    /** Amounts of several currencies, side by side: nothing says what one is worth in another. */
    amounts = (list, fallback = '—') => (list?.length ? list.map((row) => this.f.money(row.value, row.currency)).join(' + ') : fallback);

    /** "Case 50", or "Each" for single units. */
    packName = (size, name) =>
        !size && !name
            ? null
            : !size || size === 1
              ? (name ?? this.intl.t('pallet.ui.suppliers.each'))
              : `${name && name !== 'Each' ? name : this.intl.t('pallet.ui.suppliers.pack')} ${this.f.num(size)}`;

    /* ── Actions ────────────────────────────────────────────────────────── */

    open = (row) => this.host.openRoute('catalog.suppliers.index.details', row.public_id ?? row.id);

    canOrder = (row) => row.status === 'active';

    newOrder = (row, more = {}) => createPurchaseOrder(this.flow, { supplier: { uuid: row.uuid, name: row.name }, ...more }, { width: 1180 });

    importPrices = (row) =>
        this.flow.sheet(
            'supplier/prices',
            { supplier: { uuid: row.uuid, public_id: row.public_id, name: row.name, currency: row.currency } },
            { width: 1180, label: this.intl.t('pallet.ui.suppliers.import-price-list') }
        );

    hold = (row) => this.flow.dialog('supplier/hold', { supplier: row }, { width: 520 });

    status = async (row, status, told) => {
        if (await this.host.act('status', () => this.api.post(`suppliers/${row.uuid}/status`, { status }))) {
            this.api.changed('suppliers');
            this.flow.toast(told);
        } else {
            this.flow.toast({ text: this.host.error, tone: 'crit' });
        }
    };

    activate = (row) => this.status(row, 'active', this.intl.t('pallet.ui.suppliers.name-can-be-ordered-from-again', { name: row.name }));

    archive = async (row) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.suppliers.archive-name', { name: row.name }),
            body: this.intl.t('pallet.ui.suppliers.it-leaves-the-lists-you-pick'),
            accept: this.intl.t('pallet.ui.suppliers.archive'),
            icon: 'archive',
        });
        if (isSure) {
            await this.status(row, 'archived', this.intl.t('pallet.ui.suppliers.name-archived', { name: row.name }));
        }
    };
}
