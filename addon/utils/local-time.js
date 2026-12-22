const two = (number) => String(number).padStart(2, '0');

/** A stored time as a `date` or `datetime-local` field takes it, in this computer's zone. */
export function toField(value, hasTime = true) {
    const at = value ? new Date(value) : null;
    if (!at || Number.isNaN(at.getTime())) {
        return '';
    }
    const day = `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}`;
    return hasTime ? `${day}T${two(at.getHours())}:${two(at.getMinutes())}` : day;
}

/** What such a field holds, as a moment the server can keep. A day with no time is its end. */
export function fromField(value) {
    if (!value) {
        return null;
    }
    const at = new Date(value.includes('T') ? value : `${value}T23:59:00`);
    return Number.isNaN(at.getTime()) ? null : at.toISOString();
}
