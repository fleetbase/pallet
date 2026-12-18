import { format, formatDistanceToNowStrict, isValid, isSameDay, isSameYear, subDays } from 'date-fns';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';

/**
 * How Pallet's screens write a value. Every function takes the raw value and gives plain text, so a template can
 * call it straight from a component (`{{this.f.money row.unit_price row.currency}}`).
 */

const NONE = '—';

/** What an amount without a currency of its own is in: the organization's, or the one set for Pallet. */
let home = 'USD';

export function setHomeCurrency(currency) {
    home = currency || home;
}

export function homeCurrency() {
    return home;
}

function asDate(value) {
    if (!value) {
        return null;
    }

    // "2026-12-17 10:42:00" is how the server writes a UTC time without a zone.
    const text = typeof value === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value) ? `${value.replace(' ', 'T')}Z` : value;
    // A date with no time is that day here, not midnight in Greenwich.
    const date = typeof text === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(text) ? new Date(`${text}T00:00:00`) : new Date(text);
    return isValid(date) ? date : null;
}

/** An amount in minor units (4500 → S$45.00), or the fallback when there is none. */
export function money(amount, currency = home, fallback = NONE) {
    if (amount === null || amount === undefined || amount === '') {
        return fallback;
    }

    return formatCurrency(Number(amount), currency || home);
}

/** 1234.5 → 1,234.5 */
export function num(value, fallback = '0') {
    if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
        return fallback;
    }

    return Number(value).toLocaleString('en-US', { maximumFractionDigits: 2 });
}

/** A change with its sign: +6, −6, 0. */
export function signed(value) {
    const amount = Number(value ?? 0);
    return amount > 0 ? `+${num(amount)}` : amount < 0 ? `−${num(Math.abs(amount))}` : '0';
}

export function pct(value, fallback = NONE) {
    return value === null || value === undefined || Number.isNaN(Number(value)) ? fallback : `${Number(Number(value).toFixed(1))}%`;
}

/** Aug 21, or Aug 21, 2025 in another year. */
export function date(value, fallback = NONE) {
    const day = asDate(value);
    if (!day) {
        return fallback;
    }

    return format(day, isSameYear(day, new Date()) ? 'MMM d' : 'MMM d, yyyy');
}

export function fullDate(value, fallback = NONE) {
    const day = asDate(value);
    return day ? format(day, 'MMM d, yyyy') : fallback;
}

export function time(value, fallback = NONE) {
    const day = asDate(value);
    return day ? format(day, 'HH:mm') : fallback;
}

/** Today, 10:42 · Yesterday, 10:42 · Aug 21, 10:42 */
export function when(value, fallback = NONE) {
    const day = asDate(value);
    if (!day) {
        return fallback;
    }

    const now = new Date();
    if (isSameDay(day, now)) {
        return `Today, ${format(day, 'HH:mm')}`;
    }

    if (isSameDay(day, subDays(now, 1))) {
        return `Yesterday, ${format(day, 'HH:mm')}`;
    }

    return `${date(day)}, ${format(day, 'HH:mm')}`;
}

export function ago(value, fallback = NONE) {
    const day = asDate(value);
    return day ? formatDistanceToNowStrict(day, { addSuffix: true }) : fallback;
}

/** The value, or a dash when it is blank. */
export function text(value, fallback = NONE) {
    return value === null || value === undefined || value === '' ? fallback : value;
}

/** in_transit → In transit */
export function label(value, fallback = NONE) {
    if (!value) {
        return fallback;
    }

    const words = String(value)
        .replace(/_uuid$/, '')
        .replace(/[_-]+/g, ' ');
    return words.charAt(0).toUpperCase() + words.slice(1);
}

const TONES = {
    ok: ['active', 'in_stock', 'available', 'completed', 'received', 'approved', 'posted', 'fulfilled', 'shipped', 'delivered', 'released', 'linked', 'done', 'closed', 'packed', 'picked'],
    warn: [
        'low_stock',
        'pending',
        'pending_approval',
        'partially_received',
        'partial',
        'on_hold',
        'quarantined',
        'expiring',
        'short',
        'in_progress',
        'backordered',
        'unbinned',
        'awaiting_approval',
    ],
    crit: ['out_of_stock', 'expired', 'rejected', 'failed', 'cancelled', 'canceled', 'recalled', 'damaged', 'lost', 'blocked'],
    info: ['in_transit', 'ordered', 'sent', 'allocated', 'reserved', 'processing', 'picking', 'packing', 'confirmed', 'open'],
};

/** The badge tone a status is drawn in: `pk-ok`, `pk-warn`, `pk-crit`, `pk-info` or `pk-neu`. */
export function tone(status) {
    const key = String(status ?? '')
        .toLowerCase()
        .replace(/[\s-]+/g, '_');
    const name = Object.keys(TONES).find((candidate) => TONES[candidate].includes(key));
    return `pk-${name ?? 'neu'}`;
}

/**
 * How many stored units make one of a currency: 100, or 1 for a currency without decimals (JPY, KRW, VND…),
 * which is kept whole. The same rule as `<MoneyInput>`, `format-currency` and the server.
 */
export function minorPer(currency) {
    const known = getCurrency(currency || home);
    return known && !known.decimalSeparator ? 1 : 100;
}

/**
 * Major units as text (45.5) ↔ the stored amount (4550), in the record's currency or the organization's. Money is
 * typed in `<PkMoney>`, which needs neither; these are for a sheet cell, a filter and plain text.
 */
export function toMinor(value, currency) {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const amount = Number(String(value).replace(/,/g, ''));
    return Number.isNaN(amount) ? null : Math.round(amount * minorPer(currency));
}

export function toMajor(value, currency) {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    return minorPer(currency) === 1 ? String(Math.round(Number(value))) : (Number(value) / 100).toFixed(2);
}

/** "S$", "$", "€": what a money field shows before its amount. */
export function symbol(currency) {
    return formatCurrency(0, currency || home).replace(/[\d.,\s]/g, '');
}

export default { money, num, signed, pct, date, fullDate, time, when, ago, text, label, tone, toMinor, toMajor, minorPer, symbol, homeCurrency };
