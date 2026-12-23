import PkComponent from '../../utils/pk-component';
import { tracked } from '@glimmer/tracking';

const HIDDEN = 'pallet-po-line-columns';

/** The lines of an order, with what the reader has to decide or do about them. */
export default class PurchaseOrderTabLinesComponent extends PkComponent {
    @tracked hidden = this.currentUser.getOption?.(HIDDEN, []) ?? [];

    get order() {
        return this.args.doc.order;
    }

    get buying() {
        return this.args.doc.buying;
    }

    money = (amount) => this.f.money(amount, this.order.currency);

    /* ── Approval ───────────────────────────────────────────────────────── */

    get approval() {
        return this.order.approval;
    }

    /** The person asked looks at what to check; everybody else at who it waits for. */
    get isDeciding() {
        return Boolean(this.approval?.is_waiting && this.approval.is_asked && this.order.checks.length);
    }

    get showsSteps() {
        return Boolean(this.approval?.is_waiting && (!this.isDeciding || this.approval.of > 1));
    }

    get steps() {
        return this.approval.steps.map((step) => {
            const days = step.asked_at ? Math.floor((Date.now() - new Date(step.asked_at)) / 86400000) : 0;
            return {
                ...step,
                ruleName: this.buying.ruleName(step.rule),
                decision: {
                    approved: this.intl.t('pallet.ui.purchasing.approved'),
                    rejected: this.intl.t('pallet.ui.purchasing.rejected'),
                    withdrawn: this.intl.t('pallet.ui.purchasing.withdrawn'),
                    expired: this.intl.t('pallet.ui.purchasing.expired'),
                    queued: this.intl.t('pallet.ui.purchasing.next'),
                    waiting: days ? this.intl.t('pallet.ui.purchasing.waiting-days-days', { days }) : this.intl.t('pallet.ui.purchasing.waiting'),
                }[step.status],
                tone: { approved: 'pk-ok', rejected: 'pk-crit', waiting: 'pk-warn' }[step.status] ?? 'pk-neu',
            };
        });
    }

    get checks() {
        return this.order.checks.map((row) => ({
            ...row,
            changeText: row.change === null ? '—' : row.change === 0 ? this.intl.t('pallet.ui.purchasing.same') : `${this.f.signed(row.change)}%`,
            changeTone: row.change > 0 ? 'pk-t-warn' : row.change < 0 ? 'pk-t-ok' : 'pk-muted',
        }));
    }

    get oddOnes() {
        const odd = this.order.checks.filter((row) => row.is_enough);
        return odd.length
            ? this.intl.t('pallet.ui.purchasing.name-is-above-its-reorder-point', { name: odd[0].name, available: this.f.num(odd[0].available), point: this.f.num(odd[0].reorder_point) })
            : null;
    }

    get hasNotes() {
        return this.order.status === 'draft' && this.order.lines.some((line) => line.approver_note);
    }

    /* ── Lines ──────────────────────────────────────────────────────────── */

    get choices() {
        return [
            { id: 'supplier_sku', label: this.intl.t('pallet.ui.purchasing.supplier-sku') },
            { id: 'tracking', label: this.intl.t('pallet.ui.purchasing.tracking') },
            { id: 'received', label: this.intl.t('pallet.ui.purchasing.received') },
            { id: 'unit_cost', label: this.intl.t('pallet.ui.purchasing.unit-cost') },
            { id: 'discount', label: this.intl.t('pallet.ui.purchasing.discount'), isExtra: true },
            { id: 'tax', label: this.intl.t('pallet.ui.purchasing.tax'), isExtra: true },
            { id: 'status', label: this.intl.t('pallet.ui.purchasing.line') },
        ].map((choice) => ({ ...choice, isOn: choice.isExtra ? this.hidden.includes(`+${choice.id}`) : !this.hidden.includes(choice.id) }));
    }

    get shows() {
        return Object.fromEntries(this.choices.map((choice) => [choice.id, choice.isOn]));
    }

    toggle = (choice) => {
        const key = choice.isExtra ? `+${choice.id}` : choice.id;
        this.hidden = this.hidden.includes(key) ? this.hidden.filter((one) => one !== key) : [...this.hidden, key];
        this.currentUser.setOption?.(HIDDEN, this.hidden);
    };

    get isBeingWritten() {
        return ['draft', 'awaiting_approval', 'approved'].includes(this.order.status);
    }

    get lines() {
        return this.order.lines.map((line) => {
            const has = line.tracking;
            const tracking = [
                (has.includes('lot') || has.includes('expiry')) && {
                    text:
                        has.includes('lot') && has.includes('expiry')
                            ? this.intl.t('pallet.ui.purchasing.lot-expiry')
                            : has.includes('lot')
                              ? this.intl.t('pallet.ui.purchasing.lot')
                              : this.intl.t('pallet.ui.purchasing.expiry'),
                    tone: 'pk-vio',
                },
                has.includes('serial') && { text: this.intl.t('pallet.ui.purchasing.serial'), tone: 'pk-sky' },
                has.includes('qc') && { text: this.intl.t('pallet.ui.purchasing.qc'), tone: 'pk-warn' },
            ].filter(Boolean);
            const isIn = line.received >= line.quantity && line.quantity > 0;
            return {
                ...line,
                tracking,
                share: line.quantity ? (line.received / line.quantity) * 100 : 0,
                barTone: isIn ? 'pk-ok' : 'pk-warn',
                state: isIn
                    ? this.intl.t('pallet.ui.purchasing.received')
                    : line.received
                      ? this.intl.t('pallet.ui.purchasing.partial')
                      : this.order.status === 'cancelled'
                        ? this.intl.t('pallet.ui.purchasing.cancelled')
                        : this.intl.t('pallet.ui.purchasing.open'),
                stateTone: isIn ? 'pk-ok' : line.received ? 'pk-warn' : 'pk-neu',
            };
        });
    }

    /** What is still to do about this order, each on its own line. */
    get todo() {
        const { order, f } = this;
        const step = order.next?.do;
        const list = [];
        const inDays = this.args.doc.inDays;
        if (['receive', 'chase'].includes(step)) {
            list.push({
                icon: 'inbox',
                text: order.expected_at
                    ? this.intl.t('pallet.ui.purchasing.receive-units-units-due-date-when', { units: f.num(order.units.outstanding), date: f.date(order.expected_at), when: inDays })
                    : this.intl.t('pallet.ui.purchasing.receive-units-units', { units: f.num(order.units.outstanding) }),
            });
        } else if (step) {
            list.push({ icon: 'chevron-right', text: this.buying.nextStep(order).text });
        }
        if (step === 'await_confirmation') {
            list.push({ icon: 'inbox', text: this.intl.t('pallet.ui.purchasing.units-units-count-as-incoming-until', { units: f.num(order.is_incoming ? order.units.outstanding : 0) }) });
        }
        if (!['received', 'closed', 'closed_short', 'cancelled'].includes(order.status)) {
            order.lines.forEach((line) => {
                const { confirmed } = line;
                if (confirmed && confirmed.quantity < line.quantity) {
                    const rest = line.quantity - confirmed.quantity;
                    list.push({
                        icon: 'clock',
                        text: confirmed.date
                            ? this.intl.t('pallet.ui.purchasing.name-supplier-confirmed-units-by-date', {
                                  name: line.name,
                                  units: f.num(confirmed.quantity),
                                  date: f.date(order.expected_at),
                                  rest: f.num(rest),
                                  later: f.date(confirmed.date),
                              })
                            : this.intl.t('pallet.ui.purchasing.name-supplier-confirmed-units-of-ordered', {
                                  name: line.name,
                                  units: f.num(confirmed.quantity),
                                  ordered: f.num(line.quantity),
                              }),
                    });
                }
            });
            const checked = order.lines.filter((line) => line.tracking.includes('qc') && line.received < line.quantity);
            checked.length &&
                list.push({
                    icon: 'shield',
                    text:
                        checked.length === 1
                            ? this.intl.t('pallet.ui.purchasing.name-needs-a-qc-check-on', { name: checked[0].name })
                            : this.intl.t('pallet.ui.purchasing.count-lines-need-a-qc-check', { count: checked.length }),
                });
        }
        order.supplier?.is_on_hold && list.push({ icon: 'ban', text: this.intl.t('pallet.ui.purchasing.name-is-on-hold', { name: order.supplier.name }) });
        return list;
    }

    openProduct = (id) => this.openRoute('catalog.products.index.details', id);
}
