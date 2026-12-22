import PkComponent from '../../utils/pk-component';
import { openDocument } from '../../utils/pk-open';

/** The lines of an order with where their stock is held, a substitute that was offered, what went back and the ledger. */
export default class SalesOrderTabLinesComponent extends PkComponent {
    get doc() {
        return this.args.doc;
    }

    get order() {
        return this.doc.order;
    }

    get selling() {
        return this.doc.selling;
    }

    get hasCancelled() {
        return this.order.units.cancelled > 0;
    }

    get rows() {
        const { order, f, selling } = this;
        return order.lines.map((line, index) => {
            const held = order.holds
                .filter((hold) => hold.line === line.uuid)
                .map((hold) => `${f.num(hold.units)} ${hold.is_elsewhere ? hold.warehouse : (hold.location ?? hold.lot ?? hold.warehouse)}`);
            const original = line.decision?.substitute?.original;
            const where = held.length
                ? held.join(' · ')
                : original
                  ? this.intl.t('pallet.ui.selling.substitute-for-name', { name: original.sku ?? original.name })
                  : line.moving
                    ? this.intl.t('pallet.ui.selling.units-on-their-way', { units: f.num(line.moving) })
                    : line.short && line.cover
                      ? this.intl.t('pallet.ui.selling.po-date', { po: line.cover.order, date: f.date(line.cover.expected, this.intl.t('pallet.ui.selling.no-date')) })
                      : '—';
            const isPicking = order.status === 'picking' && line.outstanding > 0 && line.state !== 'picked';
            return {
                ...line,
                line,
                at: index + 1,
                where,
                gone: line.cancelled ? this.intl.t('pallet.ui.selling.units-cancelled', { units: f.num(line.cancelled) }) : '—',
                badge: isPicking ? { text: this.intl.t('pallet.ui.selling.picking'), tone: 'pk-sky', dot: true } : selling.lineBadge(line),
                decided: line.decision?.kind && line.decision.kind !== 'substitute' && line.short ? selling.decisionBadge(line.decision) : null,
                canDecide: line.is_short && line.short > 0 && order.can.allocate === true,
            };
        });
    }

    get canAdd() {
        const { can, locked, status } = this.order;
        return can.edit === true && !locked.some((lock) => lock.field === 'lines') && !['shipped', 'delivered', 'cancelled', 'out_for_delivery'].includes(status);
    }

    get substitutions() {
        const { order, f } = this;
        return order.lines
            .filter((line) => line.decision?.substitute)
            .map((line) => {
                const { status, original, asked_at: at, asked_to: to, reply_by: by } = line.decision.substitute;
                const isWaiting = status === 'asked';
                return {
                    line,
                    isWaiting,
                    badge: isWaiting
                        ? { text: this.intl.t('pallet.ui.selling.waits-for-the-customer'), tone: 'pk-warn', dot: true }
                        : { text: this.intl.t('pallet.ui.selling.agreed'), tone: 'pk-ok', dot: true },
                    facts: [
                        at && {
                            label: this.intl.t('pallet.ui.selling.asked'),
                            value: [f.when(at), to && this.intl.t('pallet.ui.selling.email-to-email', { email: to })].filter(Boolean).join(' · '),
                        },
                        { label: this.intl.t('pallet.ui.selling.original'), value: [original?.name, original?.sku, f.num(original?.units)].filter(Boolean).join(' · ') },
                        {
                            label: this.intl.t('pallet.ui.selling.offered'),
                            value: [line.name, line.sku, this.intl.t('pallet.ui.selling.units-at-price', { units: f.num(line.quantity), price: f.money(line.unit_price, order.currency) })]
                                .filter(Boolean)
                                .join(' · '),
                        },
                        isWaiting && {
                            label: this.intl.t('pallet.ui.selling.if-no-reply'),
                            value: this.intl.t('pallet.ui.selling.backorder-the-original-on-date', { date: f.when(by) }),
                            tip: this.intl.t('pallet.ui.selling.set-the-reply-time-in-settings'),
                        },
                    ].filter(Boolean),
                };
            });
    }

    /** What was let go and what has to be brought back. */
    get returned() {
        const { order } = this;
        return [
            ...order.put_backs.map((task) => ({
                key: task.id,
                number: task.number,
                product: task.product,
                lot: task.lot,
                where: [task.list, task.to].filter(Boolean).join(' → '),
                units: task.units,
                badge: {
                    open: { text: this.intl.t('pallet.ui.selling.put-away-open'), tone: 'pk-warn', dot: true },
                    kept: { text: this.intl.t('pallet.ui.selling.kept-at-staging'), tone: 'pk-neu', dot: true },
                    done: { text: this.intl.t('pallet.ui.selling.put-away'), tone: 'pk-ok', dot: true },
                }[task.status],
            })),
            ...order.released.map((hold, index) => ({
                key: `${hold.number}-${index}`,
                number: hold.number,
                product: hold.product,
                lot: hold.lot,
                where: hold.location ?? hold.warehouse,
                units: hold.units,
                why: hold.reason,
                badge: { text: this.intl.t('pallet.ui.selling.released'), tone: 'pk-neu', dot: true },
            })),
        ];
    }

    open = (line) => line.product_id && openDocument(this, { kind: 'product', id: line.product_id });
    add = () => this.selling.edit(this.order);
    decide = (line) => this.selling.decide(this.order, line.uuid);
    answer = (line, answer) => this.selling.answerSubstitute(this.order, line, answer);
}
