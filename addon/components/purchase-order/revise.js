import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing, { fromCents, netOf, toCents, totalsOf } from '../../utils/purchasing';

let counter = 0;

/**
 * Changes an order the supplier has, as its next revision: first what changes, then what that sets off.
 * `@args`: `order`, the document as it was read. Nothing is saved before the review is accepted.
 */
export default class PurchaseOrderReviseComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked order = this.args.args.order;
    @tracked lines = this.order.lines.map((line) => ({ ...line, key: ++counter, was: line, typed: fromCents(line.unit_cost), discount: Number(line.discount) || 0 }));
    @tracked note = '';
    /** The order as it is now, when somebody received on it or changed it meanwhile. */
    @tracked newer = null;
    @tracked review = null;
    @tracked resend = true;
    @tracked askConfirm = true;
    @tracked approver = null;

    constructor() {
        super(...arguments);
        this.listen(['purchase-orders', 'stock'], this.look);
        this.args.guard?.(() =>
            this.changeCount
                ? {
                      title: this.intl.t('pallet.ui.purchasing.discard-revision-number', { number: this.number }),
                      body: this.intl.t('pallet.ui.purchasing.what-you-changed-is-not-kept'),
                      accept: this.intl.t('pallet.ui.purchasing.discard-revision'),
                      cancel: this.intl.t('pallet.ui.purchasing.keep-editing'),
                      danger: true,
                  }
                : null
        );
    }

    get now() {
        return Math.max(1, this.order.revision);
    }

    get number() {
        return this.now + 1;
    }

    get sub() {
        const { sent_at: sentAt } = this.order;
        return sentAt
            ? this.intl.t('pallet.ui.purchasing.changes-are-tracked-against-revision-number', { number: this.now, date: this.f.date(sentAt) })
            : this.intl.t('pallet.ui.purchasing.changes-are-tracked-against-revision-number-2', { number: this.now });
    }

    money = (amount) => this.f.money(amount, this.order.currency);

    get symbol() {
        return this.f.symbol(this.order.currency);
    }

    /* ── While somebody else works on it ────────────────────────────────── */

    look = async () => {
        const order = await this.api.get(`purchase-orders/${this.order.uuid}/document`).catch(() => null);
        if (order && !this.isDestroying && order.read_at !== this.order.read_at) {
            this.newer = order;
        }
    };

    get news() {
        if (!this.newer) {
            return null;
        }
        const now = new Map(this.newer.lines.map((line) => [line.uuid, line.received]));
        const more = this.order.lines.filter((line) => (now.get(line.uuid) ?? 0) > line.received);
        return more.length
            ? more
                  .map((line) =>
                      this.intl.t('pallet.ui.purchasing.units-name-were-received-while-you', {
                          units: this.f.num(now.get(line.uuid) - line.received),
                          name: line.name,
                          now: this.f.num(now.get(line.uuid)),
                      })
                  )
                  .join(' ')
            : this.intl.t('pallet.ui.purchasing.somebody-else-changed-this-order-while');
    }

    /** Takes what arrived and what others changed, and keeps what was typed here. */
    reload = () => {
        const { newer } = this;
        const now = new Map(newer.lines.map((line) => [line.uuid, line]));
        const kept = this.lines
            .filter((line) => !line.was || now.has(line.uuid))
            .map((line) => {
                if (!line.was) {
                    return line;
                }
                const was = now.get(line.uuid);
                return {
                    ...line,
                    was,
                    received: was.received,
                    quantity: Number(line.quantity) === line.was.quantity ? was.quantity : line.quantity,
                    typed: toCents(line.typed) === line.was.unit_cost ? fromCents(was.unit_cost) : line.typed,
                };
            });
        const had = new Set(kept.map((line) => line.uuid));
        this.lines = [
            ...kept,
            ...newer.lines
                .filter((line) => !had.has(line.uuid))
                .map((line) => ({ ...line, key: ++counter, was: line, typed: fromCents(line.unit_cost), discount: Number(line.discount) || 0 })),
        ];
        this.order = newer;
        this.newer = null;
        this.error = null;
    };

    /* ── Lines ──────────────────────────────────────────────────────────── */

    asLine = (line) => ({ ...line, quantity: Number(line.quantity) || 0, unit_cost: toCents(line.typed), discount: Number(line.discount) || 0 });

    get rows() {
        return this.lines.map((line) => {
            const { was } = line;
            const now = this.asLine(line);
            const isQuantity = Boolean(was) && now.quantity !== was.quantity;
            const isCost = Boolean(was) && now.unit_cost !== was.unit_cost;
            const isDiscount = Boolean(was) && now.discount !== (Number(was.discount) || 0);
            const isBelow = !line.isRemoved && now.quantity < (line.received ?? 0);
            const isEmpty = !line.isRemoved && (now.quantity < 1 || now.unit_cost === null);
            const change = line.isRemoved ? 'removed' : isBelow || isEmpty ? 'bad' : !was ? 'new' : isQuantity || isCost || isDiscount ? 'changed' : null;
            return {
                ...line,
                line,
                change,
                isQuantity,
                isCost,
                isBelow,
                isEmpty,
                received: line.received ?? 0,
                oldCost: was ? fromCents(was.unit_cost) : null,
                total: netOf(now),
                word: {
                    removed: this.intl.t('pallet.ui.purchasing.removed'),
                    bad: isBelow ? this.intl.t('pallet.ui.purchasing.below-received') : this.intl.t('pallet.ui.purchasing.incomplete'),
                    new: this.intl.t('pallet.ui.purchasing.new'),
                    changed: this.intl.t('pallet.ui.purchasing.changed'),
                }[change],
                tone: { removed: 'pk-crit', bad: 'pk-crit', new: 'pk-ok', changed: 'pk-ok' }[change],
                rowClass: { removed: 'pk-del', bad: 'pk-badrow', new: 'pk-add', changed: 'pk-add' }[change],
                canRemove: !(line.received > 0),
            };
        });
    }

    get left() {
        return this.lines.filter((line) => !line.isRemoved);
    }

    get changeCount() {
        return this.rows.filter((row) => row.change).length;
    }

    get errors() {
        const { f } = this;
        return this.rows
            .filter((row) => row.isBelow || row.isEmpty)
            .map((row) =>
                row.isBelow
                    ? this.intl.t('pallet.ui.purchasing.name-units-received-quantity-cannot-be', { name: row.name, units: f.num(row.received) })
                    : this.intl.t('pallet.ui.purchasing.name-needs-a-quantity-and-a', { name: row.name })
            )
            .concat(this.left.length ? [] : [this.intl.t('pallet.ui.purchasing.an-order-keeps-at-least-one')]);
    }

    get firstError() {
        return this.errors[0];
    }

    get before() {
        return this.order.totals.total;
    }

    get after() {
        return totalsOf(this.left.map(this.asLine), this.order.charges).total;
    }

    get changeText() {
        const { before, after } = this;
        if (before === after) {
            return this.money(0);
        }
        const percent = before ? Math.round(((after - before) / before) * 1000) / 10 : null;
        return `${this.buying.signedMoney(after - before, this.order.currency)}${percent === null ? '' : ` · ${this.f.signed(percent)}%`}`;
    }

    change(line, patch) {
        this.lines = this.lines.map((one) => (one.key === line.key ? { ...one, ...patch } : one));
        this.error = null;
    }

    setQuantity = (line, event) => this.change(line, { quantity: event.target.value === '' ? '' : Math.max(0, parseInt(event.target.value, 10) || 0) });
    setCost = (line, event) => this.change(line, { typed: event.target.value });
    setDiscount = (line, event) => this.change(line, { discount: event.target.value === '' ? '' : Math.min(100, Math.max(0, Number(event.target.value) || 0)) });
    remove = (line) => (line.was ? this.change(line, { isRemoved: true }) : (this.lines = this.lines.filter((one) => one.key !== line.key)));
    restore = (line) => this.change(line, { isRemoved: false });

    add = (row) => {
        const had = this.lines.find((line) => line.product_uuid === row.product_uuid);
        if (had) {
            this.change(had, { isRemoved: false, quantity: (Number(had.quantity) || 0) + (Number(row.minimum) || 1) });
            return;
        }
        const taxed = this.order.lines.find((line) => line.tax_rate > 0);
        const cost = !row.currency || row.currency === this.order.currency ? row.last_cost : null;
        this.lines = [
            ...this.lines,
            {
                ...row,
                uuid: null,
                was: null,
                key: ++counter,
                received: 0,
                quantity: Number(row.minimum) || 1,
                typed: fromCents(cost),
                discount: 0,
                tax_name: taxed?.tax_name ?? null,
                tax_rate: taxed?.tax_rate ?? 0,
            },
        ];
        this.error = null;
    };

    setNote = (event) => {
        this.note = event.target.value;
    };

    get payload() {
        return {
            note: this.note.trim() || null,
            read_at: this.order.read_at,
            lines: this.left.map(this.asLine).map((line) => ({
                uuid: line.uuid ?? null,
                product_uuid: line.product_uuid,
                variant_uuid: line.variant_uuid ?? null,
                supplier_sku: line.supplier_sku ?? null,
                quantity: line.quantity,
                unit_cost: line.unit_cost,
                discount: line.discount,
                tax_name: line.tax_name ?? null,
                tax_rate: line.tax_rate ?? 0,
                for_sales_order: line.for_sales_order ?? null,
            })),
        };
    }

    /* ── Review ─────────────────────────────────────────────────────────── */

    lookOver = async () => {
        const review = await this.act('review', () => this.api.post(`purchase-orders/${this.order.uuid}/revision/review`, { order: this.payload }));
        if (review) {
            this.review = review;
            this.approver = review.steps[0]?.people[0] ?? null;
        }
    };

    back = () => {
        this.review = null;
        this.error = null;
    };

    get changes() {
        return this.review.changes.map((row) => ({
            ...row,
            ...this.buying.changeOf(row, this.order.currency),
            valueText: this.buying.signedMoney(row.value, this.order.currency),
            rowClass: { removed: 'pk-del', added: 'pk-add' }[row.field],
        }));
    }

    get sums() {
        const { before, after } = this.review;
        const { currency } = this.order;
        const names = [...new Set([...before.taxes, ...after.taxes].map((tax) => tax.name))];
        const of = (side, name) => side.taxes.find((tax) => tax.name === name)?.amount ?? 0;
        const row = (name, from, to, isTotal) => ({ name, from: this.money(from), to: this.money(to), change: this.buying.signedMoney(to - from, currency), isTotal });
        return [...names.map((name) => row(name, of(before, name), of(after, name))), row(this.intl.t('pallet.ui.purchasing.total'), before.total, after.total, true)];
    }

    get difference() {
        return this.buying.signedMoney(this.review.after.total - this.review.before.total, this.order.currency);
    }

    get isDearer() {
        return this.review.after.total > this.review.before.total;
    }

    get approvalNote() {
        const { percent, limit, needs_approval: needsApproval } = this.review;
        const signed = percent === null ? this.difference : `${this.f.signed(percent)}%`;
        return needsApproval
            ? {
                  text: this.intl.t('pallet.ui.purchasing.percent-is-over-the-limit-rule', { percent: signed, limit }),
                  strong: this.intl.t('pallet.ui.purchasing.it-has-to-be-approved-again'),
              }
            : {
                  text: this.isDearer
                      ? this.intl.t('pallet.ui.purchasing.percent-is-within-the-limit-rule', { percent: signed, limit })
                      : this.intl.t('pallet.ui.purchasing.the-total-does-not-go-up'),
              };
    }

    get incoming() {
        const { incoming } = this.review;
        return incoming.length && this.order.is_incoming
            ? this.intl.t('pallet.ui.purchasing.incoming-at-warehouse-changes', {
                  warehouse: this.order.warehouse?.name ?? '—',
                  changes: incoming.map((row) => `${row.line} ${this.f.signed(row.units)}`).join(', '),
              })
            : this.intl.t('pallet.ui.purchasing.nothing-changes-in-what-is-incoming');
    }

    get status() {
        return this.intl.t('pallet.ui.purchasing.status-stays-status-receiving-goes-on', { status: this.buying.statusName(this.order.status), number: this.number });
    }

    flipResend = () => {
        this.resend = !this.resend;
    };

    flipConfirm = () => {
        this.askConfirm = !this.askConfirm;
    };

    get approvers() {
        return this.review.steps[0]?.people ?? [];
    }

    setApprover = (person) => {
        this.approver = person;
    };

    get saveText() {
        return this.review.needs_approval
            ? this.intl.t('pallet.ui.purchasing.save-and-submit-to-name', { name: this.approver?.name ?? '—' })
            : this.resend
              ? this.intl.t('pallet.ui.purchasing.save-and-send')
              : this.intl.t('pallet.ui.purchasing.save-revision-number', { number: this.number });
    }

    save = async () => {
        const { order, review, number, approver } = this;
        const answer = await this.act('save', async () => {
            try {
                return await this.api.post(`purchase-orders/${order.uuid}/revision`, {
                    order: { ...this.payload, resend: this.resend, ask_confirm: this.askConfirm, approver_uuid: approver?.uuid ?? null },
                });
            } catch (error) {
                if (error?.status === 409 || error?.payload?.is_stale) {
                    this.review = null;
                    this.look();
                }
                throw error;
            }
        });
        if (!answer) {
            return;
        }
        this.api.changed('purchase-orders', 'stock');
        this.flow.toast(
            review.needs_approval
                ? this.intl.t('pallet.ui.purchasing.revision-number-saved-and-sent-to', { number, name: approver?.name ?? '' })
                : this.intl.t('pallet.ui.purchasing.revision-number-of-order-saved', { number, order: order.number })
        );
        this.args.close(answer);
        if (!review.needs_approval && this.resend) {
            this.buying.send({ ...order, ...answer });
        }
    };
}
