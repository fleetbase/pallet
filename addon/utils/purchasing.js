/**
 * Purchase orders as the list and the document both speak of them: how a status, a next step and an approval rule are
 * worded, and what each action opens. Made with the component it works for: `buying = new Purchasing(this)`.
 *
 * An `order` is what the list's rows and the document hold: `uuid`, `public_id`, `number`, `status`, `revision`…
 */
export default class Purchasing {
    constructor(host) {
        this.host = host;
        this.intl = host.intl;
        this.f = host.f;
    }

    get api() {
        return this.host.api;
    }

    get flow() {
        return this.host.flow;
    }

    /** The company's own currency, which approval rules are written in. */
    get home() {
        return this.f.homeCurrency();
    }

    /* ── Wording ────────────────────────────────────────────────────────── */

    statusName = (status) =>
        ({
            draft: this.intl.t('pallet.ui.purchasing.draft'),
            awaiting_approval: this.intl.t('pallet.ui.purchasing.awaiting-approval'),
            approved: this.intl.t('pallet.ui.purchasing.approved'),
            sent: this.intl.t('pallet.ui.purchasing.sent'),
            confirmed: this.intl.t('pallet.ui.purchasing.confirmed'),
            partial: this.intl.t('pallet.ui.purchasing.partially-received'),
            received: this.intl.t('pallet.ui.purchasing.received'),
            closed: this.intl.t('pallet.ui.purchasing.closed'),
            closed_short: this.intl.t('pallet.ui.purchasing.closed-short'),
            cancelled: this.intl.t('pallet.ui.purchasing.cancelled'),
        })[status] ?? this.f.label(status);

    statusTone = (status) =>
        ({ draft: 'pk-neu', awaiting_approval: 'pk-warn', approved: 'pk-info', sent: 'pk-sky', confirmed: 'pk-sky', partial: 'pk-warn', received: 'pk-ok', cancelled: 'pk-crit' })[status] ??
        'pk-neu';

    /** The status, and the chips beside it. */
    chips = (order) => [
        { text: this.statusName(order.status), tone: this.statusTone(order.status), dot: true },
        ...(order.badges ?? []).map(
            (badge) =>
                ({
                    late: { text: this.intl.t('pallet.ui.purchasing.late'), tone: 'pk-crit' },
                    rejected: { text: this.intl.t('pallet.ui.purchasing.rejected'), tone: 'pk-crit' },
                    send_failed: { text: this.intl.t('pallet.ui.purchasing.send-failed'), tone: 'pk-crit' },
                    confirmed: { text: this.intl.t('pallet.ui.purchasing.confirmed'), tone: 'pk-sky' },
                    revision_awaiting: { text: this.intl.t('pallet.ui.purchasing.rev-number-awaiting-approval', { number: order.revision }), tone: 'pk-warn' },
                    revision_to_send: { text: this.intl.t('pallet.ui.purchasing.changed'), tone: 'pk-warn' },
                })[badge]
        ),
    ];

    nextStep = ({ next = {}, status }) => {
        const text = {
            add_lines: () => this.intl.t('pallet.ui.purchasing.add-lines'),
            submit: () => this.intl.t('pallet.ui.purchasing.submit-for-approval'),
            approve: () => (next.who ? this.intl.t('pallet.ui.purchasing.approve-name', { name: next.who }) : this.intl.t('pallet.ui.purchasing.approve')),
            send: () => this.intl.t('pallet.ui.purchasing.send-to-supplier'),
            send_revision: () => this.intl.t('pallet.ui.purchasing.send-revision-number', { number: next.revision }),
            chase: () => this.intl.t('pallet.ui.purchasing.chase-days-days-late', { days: next.days }),
            await_confirmation: () => this.intl.t('pallet.ui.purchasing.await-confirmation'),
            receive: () =>
                next.due
                    ? this.intl.t('pallet.ui.purchasing.receive-units-due-date', { units: this.f.num(next.units), date: this.f.date(next.due) })
                    : this.intl.t('pallet.ui.purchasing.receive-units', { units: this.f.num(next.units) }),
            add_supplier: () => this.intl.t('pallet.ui.purchasing.add-supplier'),
            resolve: () => this.intl.t('pallet.ui.purchasing.resolve-count-issues', { count: next.count }),
            close: () => this.intl.t('pallet.ui.purchasing.close'),
        }[next.do]?.();
        return { text: text ?? '—', icon: !text ? null : next.do === 'chase' ? 'warning' : 'chevron-right', isDone: !text || status === 'closed' };
    };

    /** "S$1,000 to S$10,000", without the cents nobody typed. */
    round = (amount) => this.f.money(amount, this.home).replace(/[.,]00$/, '');

    /** What a rule's code stands for: `total:100000:1000000`, `first`, `rate`. */
    ruleName = (code, isSentence = false) => {
        const [kind, from, to] = String(code ?? '').split(':');
        if (kind === 'first') {
            return isSentence ? this.intl.t('pallet.ui.purchasing.first-order-with-this-supplier') : this.intl.t('pallet.ui.purchasing.first-order-with-a-supplier');
        }
        if (kind === 'rate') {
            return this.intl.t('pallet.ui.purchasing.no-exchange-rate-for-this-currency');
        }
        if (!Number(from)) {
            return to ? this.intl.t('pallet.ui.purchasing.up-to-amount', { amount: this.round(to) }) : this.intl.t('pallet.ui.purchasing.any-total');
        }
        return to
            ? this.intl.t('pallet.ui.purchasing.from-to-to', { from: this.round(from), to: this.round(to) })
            : this.intl.t('pallet.ui.purchasing.over-amount', { amount: this.round(from) });
    };

    /** "Over S$1,000" or "First order with this supplier": why somebody has to agree. */
    ruleReason = (code) => {
        const [kind, from] = String(code ?? '').split(':');
        return kind === 'total' && Number(from) ? this.intl.t('pallet.ui.purchasing.over-amount', { amount: this.round(from) }) : this.ruleName(code, true);
    };

    reasons = () => [
        { id: 'price', label: this.intl.t('pallet.ui.purchasing.price') },
        { id: 'quantity', label: this.intl.t('pallet.ui.purchasing.quantity') },
        { id: 'not_needed', label: this.intl.t('pallet.ui.purchasing.not-needed') },
        { id: 'budget', label: this.intl.t('pallet.ui.purchasing.budget') },
        { id: 'supplier', label: this.intl.t('pallet.ui.purchasing.supplier') },
        { id: 'other', label: this.intl.t('pallet.ui.purchasing.other') },
    ];

    reasonName = (id) => this.reasons().find((reason) => reason.id === id)?.label ?? this.f.label(id);

    sourceName = (source) =>
        ({
            manual: this.intl.t('pallet.ui.purchasing.by-hand'),
            low_stock: this.intl.t('pallet.ui.purchasing.low-stock'),
            duplicate: this.intl.t('pallet.ui.purchasing.a-copy'),
            api: this.intl.t('pallet.ui.purchasing.api'),
            import: this.intl.t('pallet.ui.purchasing.import'),
        })[source] ?? this.f.label(source);

    /** "+S$336.81" */
    signedMoney = (amount, currency) => (Number(amount) === 0 ? '—' : `${amount > 0 ? '+' : '−'}${this.f.money(Math.abs(amount), currency)}`);

    /** What a change of a revision is about, and its two sides. */
    changeOf = (row, currency) => {
        const money = (amount) => this.f.money(amount, currency);
        const line = (side) => `${this.f.num(side.quantity)} × ${money(side.unit_cost)}`;
        const name = {
            quantity: this.intl.t('pallet.ui.purchasing.quantity'),
            unit_cost: this.intl.t('pallet.ui.purchasing.unit-cost'),
            discount: this.intl.t('pallet.ui.purchasing.discount'),
            tax_name: this.intl.t('pallet.ui.purchasing.tax'),
            supplier_sku: this.intl.t('pallet.ui.purchasing.supplier-sku'),
            added: this.intl.t('pallet.ui.purchasing.line'),
            removed: this.intl.t('pallet.ui.purchasing.line'),
            charge: row.label || this.intl.t('pallet.ui.purchasing.charge'),
            supplier: this.intl.t('pallet.ui.purchasing.supplier'),
            warehouse: this.intl.t('pallet.ui.purchasing.ship-to'),
            expected_at: this.intl.t('pallet.ui.purchasing.expected'),
            currency: this.intl.t('pallet.ui.purchasing.currency'),
            payment_terms: this.intl.t('pallet.ui.purchasing.payment-terms'),
            incoterms: this.intl.t('pallet.ui.purchasing.incoterms'),
            ship_via: this.intl.t('pallet.ui.purchasing.ship-via'),
            supplier_quote: this.intl.t('pallet.ui.purchasing.supplier-quote'),
            buyer: this.intl.t('pallet.ui.purchasing.buyer'),
            contact: this.intl.t('pallet.ui.purchasing.contact'),
            supplier_note: this.intl.t('pallet.ui.purchasing.notes-to-supplier'),
        }[row.field];
        const side = (value) => {
            if (value === null || value === undefined || value === '') {
                return '—';
            }
            return (
                {
                    quantity: () => this.f.num(value),
                    unit_cost: () => money(value),
                    charge: () => money(value),
                    discount: () => `${Number(value)}%`,
                    added: () => line(value),
                    removed: () => line(value),
                    expected_at: () => this.f.date(value),
                }[row.field]?.() ?? String(value)
            );
        };
        return { name: name ?? this.f.label(row.field), from: side(row.from), to: side(row.to) };
    };

    /* ── What each action opens ─────────────────────────────────────────── */

    sheet = (name, args, options) => this.flow.sheet(`purchase-order/${name}`, args, { width: 1180, ...options });
    dialog = (name, args, options) => this.flow.dialog(`purchase-order/${name}`, args, { width: 560, ...options });

    open = (order, tab) => this.host.openRoute('orders.purchase-orders.details', order.public_id, ...(tab ? [{ queryParams: { tab } }] : []));
    edit = (order) => this.sheet('create', { order }, { label: this.intl.t('pallet.ui.purchasing.edit-number', { number: order.number }) });
    submit = (order, options) => this.dialog('submit', { order }, { label: this.intl.t('pallet.ui.purchasing.submit-for-approval'), ...options });
    reject = (order) => this.dialog('reject', { order }, { width: 520, label: this.intl.t('pallet.ui.purchasing.reject-number', { number: order.number }) });
    send = (order) => this.sheet('send', { order }, { width: 1060, label: this.intl.t('pallet.ui.purchasing.send-number-to-the-supplier', { number: order.number }) });
    confirm = (order) => this.dialog('confirm', { order }, { width: 760, label: this.intl.t('pallet.ui.purchasing.mark-confirmed-by-the-supplier') });
    remind = (orders) => this.dialog('remind', { orders }, { width: 560, label: this.intl.t('pallet.ui.purchasing.remind-the-supplier') });
    moveExpected = (orders) => this.dialog('move-expected', { orders }, { width: 440, label: this.intl.t('pallet.ui.purchasing.move-the-expected-date') });
    cancel = (order) => this.dialog('close', { order, mode: 'cancel' }, { width: 600, label: this.intl.t('pallet.ui.purchasing.cancel-number', { number: order.number }) });

    receive = (order) => this.sheet('receive', { order }, { label: this.intl.t('pallet.ui.purchasing.receive-number', { number: order.number }) });

    /** Ends an order: closed when everything came, closed short when some will not. */
    closeShort = (order) => this.dialog('close', { order }, { width: 600, label: this.intl.t('pallet.ui.purchasing.close-number', { number: order.number }) });

    /** Editing an order the supplier has makes a revision, and says so first. */
    change = (order) =>
        ['sent', 'confirmed', 'partial'].includes(order.status)
            ? this.dialog('start-revision', { order }, { width: 520, label: this.intl.t('pallet.ui.purchasing.edit-a-sent-order') })
            : this.edit(order);

    /** Posts one action of an order, tells whoever shows orders, and says what came of it. */
    run = async (order, path, data, done, action) => {
        try {
            const answer = await this.api.post(`purchase-orders/${order.uuid}/${path}`, data ?? {});
            this.api.changed('purchase-orders', 'stock');
            done && this.flow.toast({ text: typeof done === 'function' ? done(answer) : done, action });
            return answer;
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
            return null;
        }
    };

    approve = async (order) => {
        const step = order.approval?.current && order.approval.current < order.approval.of;
        return this.run(order, 'approve', {}, () =>
            step
                ? this.intl.t('pallet.ui.purchasing.you-approved-your-step-of-number', { number: order.number })
                : this.intl.t('pallet.ui.purchasing.number-approved', { number: order.number })
        );
    };

    withdraw = (order) =>
        this.run(
            order,
            'withdraw',
            {},
            order.revision_state === 'awaiting'
                ? this.intl.t('pallet.ui.purchasing.revision-revision-withdrawn-number-is-as', { revision: order.revision, number: order.number })
                : this.intl.t('pallet.ui.purchasing.number-is-a-draft-again', { number: order.number })
        );
    remindApprover = (order) => this.run(order, 'remind-approver', {}, (answer) => this.intl.t('pallet.ui.purchasing.name-was-reminded', { name: answer.name }));

    duplicate = async (order) => {
        const copy = await this.run(order, 'duplicate', {}, null);
        if (copy) {
            this.flow.toast(this.intl.t('pallet.ui.purchasing.number-made-from-from', { number: copy.number, from: order.number }));
            this.open(copy);
        }
    };

    pdf = async (orders) => {
        try {
            await this.api.download('purchase-orders/pdf', { ids: orders.map((order) => order.uuid) }, { method: 'POST', fileName: 'purchase-orders.pdf' });
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
        }
    };

    discard = async (order) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.purchasing.delete-number', { number: order.number }),
            body: this.intl.t('pallet.ui.purchasing.the-draft-and-its-lines-go'),
            accept: this.intl.t('pallet.ui.purchasing.delete-draft'),
            danger: true,
        });
        if (!isSure) {
            return false;
        }
        try {
            await this.api.delete(`purchase-orders/${order.uuid}/draft`);
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
            return false;
        }
        this.api.changed('purchase-orders');
        this.flow.toast(this.intl.t('pallet.ui.purchasing.number-deleted', { number: order.number }));
        return true;
    };

    /** What the next step of an order is, as an action: the list's Next step and the document's primary button. */
    act = (order) =>
        ({
            add_lines: this.edit,
            submit: this.submit,
            approve: this.open,
            send: this.send,
            send_revision: this.send,
            chase: (one) => this.remind([one]),
            await_confirmation: this.confirm,
            receive: this.receive,
            add_supplier: this.open,
            resolve: (one) => this.open(one, 'discrepancies'),
            close: this.closeShort,
        })[order.next?.do]?.(order);
}

/** A typed price (2.15) in minor units, with the parts of a cent some parts are priced in. */
export function toCents(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const amount = Number(String(value).replace(/,/g, ''));
    return Number.isNaN(amount) ? null : Math.round(amount * 1e6) / 1e4;
}

/** Minor units as a field shows them: 215 → 2.15, 0.5 → 0.005. */
export function fromCents(value) {
    if (value === null || value === undefined || value === '') {
        return '';
    }
    const amount = Number(value) / 100;
    return Number.isInteger(Number(value)) ? amount.toFixed(2) : String(amount);
}

/** What a line comes to after its discount, in whole minor units. */
export const netOf = (line) => Math.round((Number(line.quantity) || 0) * (Number(line.unit_cost) || 0) * (1 - (Number(line.discount) || 0) / 100));

/** What lines and charges add up to, the way the server adds them. */
export function totalsOf(lines, charges = []) {
    const taxes = new Map();
    let gross = 0;
    let net = 0;
    let units = 0;
    lines.forEach((line) => {
        const kept = netOf(line);
        gross += Math.round((Number(line.quantity) || 0) * (Number(line.unit_cost) || 0));
        net += kept;
        units += Number(line.quantity) || 0;
        const rate = Number(line.tax_rate) || 0;
        if (rate > 0) {
            const name = line.tax_name || `Tax ${rate}%`;
            taxes.set(name, { name, rate, base: (taxes.get(name)?.base ?? 0) + kept });
        }
    });
    const list = [...taxes.values()].map((tax) => ({ ...tax, amount: Math.round((tax.base * tax.rate) / 100) }));
    const extra = charges.filter((charge) => charge.label || charge.amount);
    const total = net + list.reduce((sum, tax) => sum + tax.amount, 0) + extra.reduce((sum, charge) => sum + (Number(charge.amount) || 0), 0);
    return { units, lines: gross, discounts: gross - net, net, taxes: list, charges: extra, total };
}
