import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * What creating an order writes, before it does: the server makes it and takes it back. `@args`: `order` as the form
 * sends it, `uuid` of a draft, `allocate`. Closes with `{ isSure, tell }`; the form saves.
 */
export default class SalesOrderReviewComponent extends PkComponent {
    @tracked plan = null;
    @tracked tell = false;

    constructor() {
        super(...arguments);
        this.load();
    }

    get about() {
        return this.args.args;
    }

    load = async () => {
        this.loadError = null;
        const { order, uuid } = this.about;
        await this.read('plan', () => this.api.post('sales-orders/preview', { order, uuid }));
    };

    get problems() {
        return this.plan?.problems ?? [];
    }

    get canGo() {
        return Boolean(this.plan) && !this.problems.length;
    }

    get email() {
        return this.plan?.contact?.email ?? null;
    }

    /** One row per thing written: a badge, what it is about, and a second badge. */
    get writes() {
        const { plan, f, about } = this;
        const { lines, holds } = plan.plan;
        const made = {
            name: this.intl.t('pallet.ui.selling.new'),
            tone: 'pk-ok',
            strong: plan.number,
            text: `${about.customer}, ${this.intl.t('pallet.ui.selling.count-lines', { count: about.order.lines.length })}, ${f.money(plan.total, plan.currency)}`,
        };
        if (!about.allocate) {
            return [made];
        }
        const held = lines.flatMap((line) =>
            line.rows
                .filter((row) => row.take > 0)
                .map((row) => ({
                    name: this.intl.t('pallet.ui.selling.hold'),
                    tone: 'pk-info',
                    text: [
                        `${f.num(row.take)} × ${line.sku ?? line.name}`,
                        row.lot && this.intl.t('pallet.ui.selling.lot-lot', { lot: row.lot }),
                        row.is_elsewhere ? row.warehouse : (row.location ?? plan.warehouse),
                    ]
                        .filter(Boolean)
                        .join(' · '),
                    also: row.why === 'second' ? this.intl.t('pallet.ui.selling.second-shipment-2') : row.is_elsewhere ? this.intl.t('pallet.ui.selling.transfer-in-2') : null,
                }))
        );
        const short = lines
            .filter((line) => line.short > 0)
            .map((line) => {
                const [cover] = line.cover;
                const what = `${f.num(line.short)} × ${line.sku ?? line.name}`;
                return {
                    name:
                        { backorder: this.intl.t('pallet.ui.selling.backorder'), cancel: this.intl.t('pallet.ui.selling.cancel') }[plan.short_rule] ?? this.intl.t('pallet.ui.selling.short'),
                    tone: 'pk-crit',
                    text: [
                        what,
                        plan.short_rule === 'cancel'
                            ? this.intl.t('pallet.ui.selling.taken-off-the-order')
                            : cover
                              ? this.intl.t('pallet.ui.selling.covered-by-order-date', { order: cover.order, date: f.date(cover.expected, this.intl.t('pallet.ui.selling.no-date')) })
                              : this.intl.t('pallet.ui.selling.nothing-incoming'),
                        plan.short_rule === 'ask' && this.intl.t('pallet.ui.selling.waits-for-your-decision'),
                    ]
                        .filter(Boolean)
                        .join(' · '),
                };
            });
        return [
            made,
            ...held,
            ...short,
            ...(holds ? [{ name: this.intl.t('pallet.ui.selling.ledger'), tone: 'pk-neu', text: this.intl.t('pallet.ui.selling.count-reserved-rows-on-hand-does', { count: holds }) }] : []),
        ];
    }

    accept = () => this.args.close({ isSure: true, tell: this.tell });
}
