import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';
import Selling from '../../utils/selling';

/**
 * Holds stock for an order. The server plans with the rule chosen and shows every row it would take and every one it
 * would not, with why; nothing is held until Allocate. By hand the units per row are typed, and what stands in the way
 * is said before it can be written.
 *
 * `@args`: `order`, `rule` to start with, `again` to let go of what is held and plan from the start, `andWave` to go on
 * to the wave.
 */
export default class SalesOrderAllocateComponent extends PkComponent {
    selling = new Selling(this);

    @tracked plan = null;
    @tracked choices = { rule: this.args.args.rule, min_shelf_days: undefined, respect_earlier: true, use_others: true };
    /** Units typed by hand: line → row → units. */
    @tracked takes = {};
    @tracked anyway = [];
    /** The row whose count question is open. */
    @tracked asking = null;
    @tracked byDefault = false;
    #timer = null;

    constructor() {
        super(...arguments);
        registerDestructor(this, () => clearTimeout(this.#timer));
        this.load();
        this.listen(['stock'], () => !this.busy && this.load());
    }

    get order() {
        return this.args.args.order;
    }

    get asked() {
        const { choices, takes, anyway } = this;
        return { ...choices, again: Boolean(this.args.args.again), ...(choices.rule === 'hand' ? { takes, anyway } : {}) };
    }

    load = async () => {
        this.loadError = null;
        const plan = await this.read('plan', () => this.api.post(`sales-orders/${this.order.uuid}/plan`, this.asked));
        if (plan && !this.isDestroying && !this.choices.rule) {
            this.choices = { ...this.choices, rule: plan.rule };
            // an order that says "by hand" starts from what the rule would take
            plan.rule === 'hand' && this.suggest();
        }
    };

    soon = () => {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.load(), 250);
    };

    choose = (key, value) => {
        this.choices = { ...this.choices, [key]: value };
        this.error = null;
        if (key !== 'rule' && this.isHand) {
            this.soon();
            return;
        }
        this.load();
    };

    pickRule = (rule) => {
        if (rule === 'hand') {
            this.suggest();
        } else {
            this.takes = {};
            this.anyway = [];
            this.choose('rule', rule);
        }
    };

    /** By hand starts with the rule's own answer, so only the exceptions are typed. */
    suggest = async () => {
        const from =
            this.plan?.rule && this.plan.rule !== 'hand' ? this.plan : await this.api.post(`sales-orders/${this.order.uuid}/plan`, { ...this.asked, rule: 'fefo' }).catch(() => null);
        if (!from || this.isDestroying) {
            return;
        }
        this.takes = Object.fromEntries(from.lines.map((line) => [line.uuid, this.takesOf(line)]));
        this.choose('rule', 'hand');
    };

    takesOf = (line) => Object.fromEntries(line.rows.filter((row) => row.take > 0).map((row) => [row.inventory_uuid, row.take]));

    reset = async (line) => {
        const plan = await this.act('reset', () => this.api.post(`sales-orders/${this.order.uuid}/plan`, { ...this.asked, rule: 'fefo' }));
        const again = plan?.lines?.find((one) => one.uuid === line.uuid);
        if (again) {
            this.takes = { ...this.takes, [line.uuid]: this.takesOf(again) };
            this.load();
        }
    };

    setDays = (event) => this.choose('min_shelf_days', event.target.value === '' ? undefined : Math.max(0, Number(event.target.value)));
    flip = (key) => this.choose(key, !this.choices[key]);

    setTake = (line, row, event) => {
        const units = event.target.value === '' ? 0 : Math.max(0, parseInt(event.target.value, 10) || 0);
        if (!this.isHand) {
            // a number typed over the rule's answer makes it a choice by hand, starting from that answer
            this.takes = Object.fromEntries(this.plan.lines.map((one) => [one.uuid, this.takesOf(one)]));
            this.choices = { ...this.choices, rule: 'hand' };
        }
        this.takes = { ...this.takes, [line.uuid]: { ...this.takes[line.uuid], [row.inventory_uuid]: units } };
        this.error = null;
        this.soon();
    };

    /* ── What is shown ──────────────────────────────────────────────────── */

    get isHand() {
        return this.choices.rule === 'hand';
    }

    get rules() {
        return ['fefo', 'fifo', 'hand'].map((id) => ({ id, name: this.selling.ruleName(id), isOn: id === this.choices.rule }));
    }

    get days() {
        return this.choices.min_shelf_days ?? this.plan?.min_shelf_days;
    }

    whyOf(row, line) {
        const { f } = this;
        const says = {
            first: [this.intl.t('pallet.ui.selling.expires-first'), 'pk-ok'],
            oldest: [this.intl.t('pallet.ui.selling.oldest'), 'pk-ok'],
            next: [this.intl.t('pallet.ui.selling.next'), 'pk-ok'],
            gives_way: [this.intl.t('pallet.ui.selling.takes-a-soft-hold'), 'pk-info'],
            transfer: [this.intl.t('pallet.ui.selling.transfer-in'), 'pk-warn'],
            second: [this.intl.t('pallet.ui.selling.second-shipment'), 'pk-warn'],
            held: [this.intl.t('pallet.ui.selling.all-held'), 'pk-neu'],
            earlier: [this.intl.t('pallet.ui.selling.kept-for-older-orders'), 'pk-neu'],
            not_needed: [this.intl.t('pallet.ui.selling.not-needed'), 'pk-neu'],
            skipped: [this.intl.t('pallet.ui.selling.skipped-under-days-d', { days: f.num(this.days) }), 'pk-neu'],
            counted: [this.intl.t('pallet.ui.selling.being-counted'), 'pk-warn'],
            quarantined: [this.intl.t('pallet.ui.selling.quarantined'), 'pk-crit'],
            expired: [this.intl.t('pallet.ui.selling.expired'), 'pk-crit'],
            blocked: [this.intl.t('pallet.ui.selling.blocked'), 'pk-crit'],
            stopped: [this.intl.t('pallet.ui.selling.not-for-picking'), 'pk-crit'],
        }[row.why];
        return says ? { text: says[0], tone: says[1] } : line.need ? { text: this.intl.t('pallet.ui.selling.next'), tone: 'pk-ok' } : { text: '—' };
    }

    get lines() {
        const { plan, f } = this;
        return (plan?.lines ?? [])
            .filter((line) => line.need > 0 || line.is_asked)
            .map((line) => {
                const issues = plan.issues.filter((issue) => issue.line === line.uuid);
                const basis = {
                    fefo: 'FEFO',
                    fifo: this.intl.t('pallet.ui.selling.fifo-by-received'),
                    fifo_no_expiry: this.intl.t('pallet.ui.selling.no-expiry-so-fifo-by-received'),
                    none: this.intl.t('pallet.ui.selling.nothing-free'),
                }[line.basis];
                return {
                    ...line,
                    line,
                    title: [line.name, line.variant, line.sku].filter(Boolean).join(' · '),
                    about: line.is_asked
                        ? this.intl.t('pallet.ui.selling.the-customer-was-asked-about-a')
                        : `${this.intl.t('pallet.ui.selling.need-units', { units: f.num(line.need) })} · ${basis}`,
                    isMet: line.take === line.need,
                    issues: issues.filter((issue) => issue.kind !== 'over'),
                    over: issues.find((issue) => issue.kind === 'over'),
                    rows: line.rows.map((row) => ({
                        ...row,
                        row,
                        where: row.is_elsewhere ? row.warehouse : (row.location ?? '—'),
                        isNear: row.why === 'skipped' || row.why === 'expired',
                        tint: row.is_elsewhere && row.take > 0 ? 'pk-warnrow' : issues.some((issue) => issue.row === row.inventory_uuid) ? 'pk-badrow' : '',
                        says: this.whyOf(row, line),
                        isCounted: row.why === 'counted' && row.count,
                        isOff: !row.usable && row.why !== 'counted' && row.why !== 'skipped',
                        typed: this.isHand ? (this.takes[line.uuid]?.[row.inventory_uuid] ?? 0) : row.take,
                    })),
                };
            });
    }

    get customerRule() {
        const { plan, f } = this;
        if (!plan?.customer_days || !this.isHand) {
            return null;
        }
        const rows = plan.lines.flatMap((line) =>
            line.rows
                .filter((row) => row.take > 0 && row.days_left !== null)
                .map((row) => ({
                    key: row.inventory_uuid,
                    lot: row.lot ?? row.location,
                    text: this.intl.t('pallet.ui.selling.date-days-days-after-ships', { date: f.fullDate(row.expires), days: f.num(row.days_left), ships: f.date(plan.ships_at) }),
                    isOk: row.days_left >= plan.customer_days,
                }))
        );
        return { text: this.intl.t('pallet.ui.selling.accepts-lots-with-at-least-days', { days: plan.customer_days }), rows };
    }

    get conflicts() {
        return this.plan?.issues ?? [];
    }

    get shortLines() {
        return (this.plan?.lines ?? []).filter((line) => line.short > 0).map((line) => ({ ...line, cover: line.cover[0], coming: line.cover.reduce((sum, po) => sum + po.quantity, 0) }));
    }

    /** One line per thing written: a hold for each product, with its lots together. */
    get writes() {
        const { f } = this;
        return (this.plan?.lines ?? []).flatMap((line) => {
            const taken = line.rows.filter((row) => row.take > 0);
            const here = taken.filter((row) => !row.is_elsewhere);
            const there = taken.filter((row) => row.is_elsewhere);
            const name = line.sku ?? line.name;
            return [
                ...(here.length
                    ? [
                          {
                              text: [
                                  `${here.map((row) => f.num(row.take)).join(' + ')} ${name}`,
                                  here
                                      .map((row) => row.lot)
                                      .filter(Boolean)
                                      .join(', '),
                                  here.length === 1 && here[0].location,
                              ]
                                  .filter(Boolean)
                                  .join(' · '),
                          },
                      ]
                    : []),
                ...there.map((row) => ({
                    text: [`${f.num(row.take)} ${name}`, row.lot, row.warehouse].filter(Boolean).join(' · '),
                    also: row.why === 'second' ? this.intl.t('pallet.ui.selling.second-shipment-2') : this.intl.t('pallet.ui.selling.transfer'),
                })),
            ];
        });
    }

    get title() {
        return this.intl.t('pallet.ui.selling.allocate-number', { number: this.order.number });
    }

    get sub() {
        return [
            this.order.customer?.name ?? this.intl.t('pallet.ui.selling.no-customer'),
            this.order.warehouse?.name,
            this.order.ship_by && this.intl.t('pallet.ui.selling.ship-by-date', { date: this.f.date(this.order.ship_by) }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get can() {
        const { plan } = this;
        return this.intl.t('pallet.ui.selling.can-of-need-can-be-held', { can: this.f.num(plan.to_hold), need: this.f.num(plan.need) });
    }

    get blocked() {
        return this.plan?.refusal ?? this.conflicts[0]?.message ?? null;
    }

    /* ── Doing it ───────────────────────────────────────────────────────── */

    ask = (line, row) => {
        this.asking = { line, row };
    };

    closeAsk = () => {
        this.asking = null;
    };

    get other() {
        const { line, row } = this.asking;
        return line.rows.find((one) => one.usable && one.inventory_uuid !== row.inventory_uuid && one.free - one.take > 0) ?? null;
    }

    /** The units of a frozen place from the next lot that is free. */
    takeOther = () => {
        const { line, row } = this.asking;
        const { other } = this;
        const units = this.takes[line.uuid]?.[row.inventory_uuid] ?? 0;
        const had = this.takes[line.uuid]?.[other.inventory_uuid] ?? 0;
        this.takes = { ...this.takes, [line.uuid]: { ...this.takes[line.uuid], [row.inventory_uuid]: 0, [other.inventory_uuid]: had + units } };
        this.asking = null;
        this.load();
    };

    takeAnyway = () => {
        this.anyway = [...this.anyway, this.asking.row.inventory_uuid];
        this.asking = null;
        this.load();
    };

    backorderByDefault = () => {
        this.byDefault = true;
    };

    allocate = () => this.write();

    /** Holds what can be held, then asks about the first line that is short. */
    decideNow = () => this.write(true);

    write = async (isDeciding = false) => {
        const { plan } = this;
        const first = this.shortLines[0];
        const answer = plan.to_hold
            ? await this.act('allocate', () =>
                  this.api.post(`sales-orders/${this.order.uuid}/allocate`, { ...this.asked, expected: plan.to_hold, ...(this.byDefault ? { short: 'backorder' } : {}) })
              )
            : { held: 0, short: plan.short };
        if (!answer) {
            this.load();
            return;
        }
        this.selling.changed();
        answer.held &&
            this.flow.toast({
                text: answer.short
                    ? this.intl.t('pallet.ui.selling.held-units-held-for-number-short', { held: this.f.num(answer.held), number: this.order.number, short: this.f.num(answer.short) })
                    : this.intl.t('pallet.ui.selling.held-units-held-for-number', { held: this.f.num(answer.held), number: this.order.number }),
                action: this.selling.viewHolds(this.order),
            });
        this.args.close(answer);
        if (isDeciding) {
            this.selling.decide(this.order, first.uuid);
        } else if (this.args.args.andWave && answer.held) {
            this.selling.wave(this.order);
        }
    };
}
