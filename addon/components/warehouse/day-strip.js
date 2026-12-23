import PkComponent from '../../utils/pk-component';
import { htmlSafe } from '@ember/template';
import { dayIn, hoursIn, timeIn } from '../../utils/pk-zone';

/**
 * One day drawn along its hours, a lane each: what happens at a dock, or what comes in, goes out and is picked.
 * `@lanes` `[{ id, label, note, items: [{ id, label, from, to, tone, icon, run }] }]`, `@day` (2026-12-17), `@timezone`,
 * `@now` draws the line of the present. The day runs 06:00 to 20:00, and longer when something falls outside.
 */
export default class WarehouseDayStripComponent extends PkComponent {
    get day() {
        return this.args.day ?? dayIn(this.args.now, this.args.timezone);
    }

    get items() {
        const { timezone } = this.args;
        return (this.args.lanes ?? []).flatMap((lane) =>
            lane.items
                .filter((item) => item.from)
                .map((item) => ({
                    from: dayIn(item.from, timezone) < this.day ? 0 : hoursIn(item.from, timezone),
                    to: dayIn(item.to, timezone) > this.day ? 24 : hoursIn(item.to, timezone),
                }))
        );
    }

    get start() {
        return Math.floor(Math.min(6, ...this.items.map((item) => item.from)));
    }

    get end() {
        return Math.ceil(Math.max(20, ...this.items.map((item) => item.to)));
    }

    at(hours) {
        return ((hours - this.start) / (this.end - this.start)) * 100;
    }

    get hours() {
        const [start, end] = [this.start, this.end];
        return Array.from({ length: Math.floor((end - start) / 2) + 1 }, (_, index) => start + index * 2).map((hour) => ({
            hour,
            label: `${String(hour).padStart(2, '0')}:00`,
            style: htmlSafe(`left: ${this.at(hour)}%`),
        }));
    }

    get lanes() {
        const { timezone } = this.args;
        return (this.args.lanes ?? []).map((lane) => ({
            ...lane,
            items: lane.items
                .filter((item) => item.from)
                .map((item) => {
                    const from = dayIn(item.from, timezone) < this.day ? 0 : hoursIn(item.from, timezone);
                    const to = dayIn(item.to, timezone) > this.day ? 24 : hoursIn(item.to, timezone);
                    return {
                        ...item,
                        tip: `${timeIn(item.from, timezone)}–${timeIn(item.to, timezone)} ${item.label}`,
                        style: htmlSafe(`left: ${this.at(from)}%; width: ${Math.max(2, this.at(to) - this.at(from))}%`),
                    };
                }),
        }));
    }

    get now() {
        const { now, timezone } = this.args;
        if (!now || dayIn(now, timezone) !== this.day) {
            return null;
        }
        const hours = hoursIn(now, timezone);
        return hours < this.start || hours > this.end ? null : { label: timeIn(now, timezone) + (timezone === 'UTC' ? ' UTC' : ''), style: htmlSafe(`left: ${this.at(hours)}%`) };
    }
}
