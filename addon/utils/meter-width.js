import { htmlSafe } from '@ember/template';

/**
 * A meter's fill as a safe inline style: `value` as a share of `max`, clamped to 0–100%.
 * A non-zero value never draws narrower than 2%, so a small figure still shows.
 *
 * @param {Number} value
 * @param {Number} max
 * @return {SafeString} `width: N%;`
 */
export default function meterWidth(value, max) {
    const amount = Number(value) || 0;
    const ceiling = Number(max) || 0;
    if (amount <= 0 || ceiling <= 0) {
        return htmlSafe('width: 0%;');
    }
    const percent = Math.max(2, Math.min(100, (amount / ceiling) * 100));
    return htmlSafe(`width: ${Math.round(percent * 10) / 10}%;`);
}
