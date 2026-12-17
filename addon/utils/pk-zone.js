/** Times as the clock on a warehouse's own wall shows them, wherever the screen is being read. */

const asDate = (value) => new Date(typeof value === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value) ? `${value.replace(' ', 'T')}Z` : value);

function parts(value, timeZone) {
    const made = new Intl.DateTimeFormat('en-CA', {
        timeZone: timeZone || 'UTC',
        hourCycle: 'h23',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).formatToParts(asDate(value));
    return Object.fromEntries(made.map((part) => [part.type, part.value]));
}

/** 2026-12-17 */
export function dayIn(value, zone) {
    const { year, month, day } = parts(value, zone);
    return `${year}-${month}-${day}`;
}

/** 14:05 */
export function timeIn(value, zone) {
    const { hour, minute } = parts(value, zone);
    return `${hour}:${minute}`;
}

/** 14.08: hours since midnight, for placing something along a day. */
export function hoursIn(value, zone) {
    const { hour, minute } = parts(value, zone);
    return Number(hour) + Number(minute) / 60;
}

/** The day `by` days after a 2026-12-17. */
export function addDays(day, by) {
    const date = new Date(`${day}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + by);
    return date.toISOString().slice(0, 10);
}
