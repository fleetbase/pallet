import PkComponent, { tracked } from '../../utils/pk-component';
import { addHours } from 'date-fns';
import Selling from '../../utils/selling';

/**
 * Keeps stock for a draft or a quote: a soft hold that runs out. More than the reserve limit needs the approval of
 * somebody who may approve sales orders. `@args`: `order`.
 */
export default class SalesOrderReserveComponent extends PkComponent {
    selling = new Selling(this);

    @tracked found = null;
    @tracked units = {};
    @tracked hours = 48;
    @tracked note = '';

    constructor() {
        super(...arguments);
        this.load();
    }

    load = async () => {
        this.loadError = null;
        const found = await this.read('found', () => this.api.get(`sales-orders/${this.args.args.order.uuid}/reservable`));
        if (found && !this.isDestroying) {
            this.hours = found.hours;
            this.units = Object.fromEntries(found.lines.map((line) => [line.uuid, Math.min(line.want, line.free)]));
        }
    };

    get isBlocked() {
        return Boolean(this.found?.refusal);
    }

    get lines() {
        return (this.found?.lines ?? []).map((line) => {
            const units = this.units[line.uuid] ?? 0;
            return {
                ...line,
                units,
                isOver: units > Math.min(line.want, line.free),
                says:
                    line.free < line.want
                        ? { text: this.intl.t('pallet.ui.selling.units-short', { units: this.f.num(line.want - line.free) }), tone: 'pk-crit' }
                        : { text: this.intl.t('pallet.ui.selling.ok'), tone: 'pk-ok' },
            };
        });
    }

    get total() {
        return this.lines.reduce((sum, line) => sum + line.units, 0);
    }

    get left() {
        const { limit, used } = this.found ?? {};
        return limit === null || limit === undefined ? null : Math.max(0, limit - used);
    }

    get isOverLimit() {
        return this.left !== null && this.total > this.left;
    }

    get until() {
        return addHours(new Date(), Number(this.hours) || 48);
    }

    get hourPicks() {
        return [...new Set([24, 48, 72, 168, 336, this.found?.hours])]
            .filter(Boolean)
            .sort((one, other) => one - other)
            .map((hours) => ({
                hours,
                name:
                    hours % 24 || hours === 24
                        ? this.intl.t('pallet.ui.selling.in-hours-hours', { hours })
                        : hours === 48
                          ? this.intl.t('pallet.ui.selling.in-hours-hours', { hours })
                          : this.intl.t('pallet.ui.selling.in-days-days', { days: hours / 24 }),
                isOn: hours === Number(this.hours),
            }));
    }

    get who() {
        return this.found?.approvers.length ? this.found.approvers.join(', ') : this.intl.t('pallet.ui.selling.nobody-has-it-yet');
    }

    get after() {
        return this.lines
            .filter((line) => line.units)
            .map((line) => `${this.f.num(line.units)} ${line.sku ?? line.name}`)
            .join(' + ');
    }

    get canGo() {
        return !this.busy && !this.isBlocked && this.total > 0 && !this.lines.some((line) => line.isOver);
    }

    setUnits = (line, event) => {
        this.units = { ...this.units, [line.uuid]: event.target.value === '' ? 0 : Math.max(0, parseInt(event.target.value, 10) || 0) };
        this.error = null;
    };

    setHours = (event) => {
        this.hours = Number(event.target.value);
    };

    /** As much as may be reserved without asking, first line first. */
    get within() {
        let { left } = this;
        return Object.fromEntries(
            this.lines.map((line) => {
                const units = Math.min(line.units, left);
                left -= units;
                return [line.uuid, units];
            })
        );
    }

    send = async (lines, ask) => {
        const answer = await this.act('save', () => this.api.post(`sales-orders/${this.args.args.order.uuid}/reserve`, { lines, hours: this.hours, note: this.note.trim() || null, ask }));
        if (!answer) {
            return;
        }
        this.selling.changed();
        this.flow.toast(
            answer.asked
                ? this.intl.t('pallet.ui.selling.asked-to-reserve-units-units-for', { units: this.f.num(answer.asked.units), number: this.found.order.number })
                : {
                      text: this.intl.t('pallet.ui.selling.units-units-reserved-for-number', { units: this.f.num(answer.units), number: this.found.order.number }),
                      action: this.selling.viewHolds(this.args.args.order),
                  }
        );
        this.args.close(answer);
    };

    reserve = () => this.send(this.isOverLimit ? this.within : this.units, false);
    ask = () => this.send(this.units, true);
}
