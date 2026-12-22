import { next } from '@ember/runloop';
import { differenceInCalendarDays } from 'date-fns';
import PkDocBase from '../../utils/pk-doc';
import Purchasing from '../../utils/purchasing';

const TABS = ['lines', 'receipts', 'costs', 'discrepancies', 'attachments', 'activity', 'revisions'];
const WITH_SUPPLIER = ['sent', 'confirmed', 'partial'];
const DONE = ['received', 'closed', 'closed_short', 'cancelled'];

/** One purchase order, whole: what was ordered and what came, who agreed, what the supplier has, and what is next. */
export default class PurchaseOrderDocumentComponent extends PkDocBase {
    icon = 'inbox';
    topic = 'purchase-orders';
    alsoOn = ['stock', 'suppliers'];
    listRoute = 'orders.purchase-orders.index';
    route = 'orders.purchase-orders.details';

    buying = new Purchasing(this);

    constructor() {
        super(...arguments);
        if (this.args.edit) {
            // after this render: a sheet cannot open while the page that shows them is being drawn
            next(() => !this.isDestroying && this.startEdit());
        }
    }

    startEdit = async () => {
        const order = this.record ?? (await this.read('record', () => this.api.get(`purchase-orders/${this.id}/document`)));
        order && this.buying.change(order);
    };

    async load() {
        this.loadError = null;
        await this.read('record', () => this.api.get(`purchase-orders/${this.id}/document`));
    }

    get order() {
        return this.record;
    }

    get title() {
        return this.record?.number ?? '';
    }

    get tab() {
        const { tab } = this.args.controller ?? {};
        return TABS.includes(tab) ? tab : 'lines';
    }

    goTab = (tab) => {
        this.args.controller.tab = tab === 'lines' ? '' : tab;
    };

    /* ── Head ───────────────────────────────────────────────────────────── */

    get badges() {
        const { order } = this;
        if (!order) {
            return [];
        }
        const { approval } = order;
        return [
            { text: this.intl.t('pallet.ui.purchasing.rev-number', { number: order.revision }), tone: order.revision_state ? 'pk-warn' : 'pk-neu' },
            ...this.buying.chips(order),
            approval?.is_waiting && approval.of > 1 && { text: this.intl.t('pallet.ui.purchasing.step-at-of-of', { at: approval.current, of: approval.of }), tone: 'pk-neu' },
        ].filter(Boolean);
    }

    get facts() {
        const { order } = this;
        if (!order) {
            return [];
        }
        return [
            { text: `${order.supplier?.name ?? this.intl.t('pallet.ui.purchasing.no-supplier')} → ${order.warehouse?.name ?? this.intl.t('pallet.ui.purchasing.no-warehouse')}` },
            { text: order.expected_at ? this.intl.t('pallet.ui.purchasing.expected-date', { date: this.f.date(order.expected_at) }) : this.intl.t('pallet.ui.purchasing.no-expected-date') },
            order.buyer && { text: this.intl.t('pallet.ui.purchasing.buyer-name', { name: order.buyer.name }) },
        ].filter(Boolean);
    }

    get isWithSupplier() {
        return WITH_SUPPLIER.includes(this.order?.status);
    }

    /** It can take goods in: sent, or approved and the goods came before it was. */
    get canReceive() {
        const { status, units } = this.order;
        return ['approved', ...WITH_SUPPLIER].includes(status) && units.outstanding > 0;
    }

    get actions() {
        const { order, buying } = this;
        if (!order) {
            return [];
        }
        const { approval, status } = order;
        const edit = { label: this.intl.t('pallet.ui.purchasing.edit'), icon: 'pencil', run: () => buying.change(order) };
        const receive = this.canReceive && { label: this.intl.t('pallet.ui.purchasing.receive-units', { units: this.f.num(order.units.outstanding) }), icon: 'inbox', run: this.receive };
        const decide = approval?.is_waiting && [
            (approval.is_asked || !approval.cannot_decide) && { label: this.intl.t('pallet.ui.purchasing.reject'), icon: 'x', run: () => buying.reject(order) },
            !approval.is_asked && approval.can_withdraw && { label: this.intl.t('pallet.ui.purchasing.withdraw'), icon: 'undo', run: () => buying.withdraw(order) },
            {
                label: this.intl.t('pallet.ui.purchasing.approve'),
                icon: 'check',
                primary: true,
                disabled: Boolean(approval.cannot_decide) || Boolean(this.busy),
                note: approval.cannot_decide,
                run: this.approve,
            },
        ];
        if (status === 'awaiting_approval') {
            return (decide || []).filter(Boolean);
        }
        if (status === 'draft') {
            return [
                order.can_delete && { label: this.intl.t('pallet.ui.purchasing.delete-draft'), icon: 'trash', run: this.discard },
                { ...edit, primary: Boolean(order.badges.includes('rejected') || !order.lines.length) },
                order.lines.length > 0 &&
                    !order.badges.includes('rejected') && {
                        label: order.has_rules ? this.intl.t('pallet.ui.purchasing.submit-for-approval') : this.intl.t('pallet.ui.purchasing.send'),
                        icon: 'send',
                        primary: true,
                        run: () => buying.submit(order),
                    },
            ].filter(Boolean);
        }
        if (status === 'approved') {
            return order.send_error
                ? [
                      { label: this.intl.t('pallet.ui.purchasing.download-pdf'), icon: 'download', run: this.pdf },
                      { label: this.intl.t('pallet.ui.purchasing.mark-sent-manually'), icon: 'check', run: this.markSent },
                      { label: this.intl.t('pallet.ui.purchasing.resend'), icon: 'send', primary: true, run: () => buying.send(order) },
                  ]
                : [
                      edit,
                      { label: this.intl.t('pallet.ui.purchasing.download-pdf'), icon: 'download', run: this.pdf },
                      { label: this.intl.t('pallet.ui.purchasing.send-to-supplier'), icon: 'send', primary: true, run: () => buying.send(order) },
                  ];
        }
        if (order.revision_state) {
            const isWaiting = order.revision_state === 'awaiting';
            return [
                ...(isWaiting && approval?.is_asked ? decide : []),
                receive && { ...receive },
                {
                    label: this.intl.t('pallet.ui.purchasing.send-revision-number', { number: order.revision }),
                    icon: 'send',
                    primary: !isWaiting,
                    disabled: isWaiting,
                    note: isWaiting
                        ? this.intl.t('pallet.ui.purchasing.it-goes-out-once-name-approves', { name: approval?.waits_for?.name ?? this.intl.t('pallet.ui.purchasing.somebody') })
                        : null,
                    run: () => buying.send(order),
                },
            ].filter(Boolean);
        }
        if (this.isWithSupplier) {
            return [
                edit,
                status === 'sent'
                    ? { label: this.intl.t('pallet.ui.purchasing.mark-confirmed'), icon: 'check', run: () => buying.confirm(order) }
                    : { label: this.intl.t('pallet.ui.purchasing.remind'), icon: 'mail', run: () => buying.remind([order]) },
                receive && { ...receive, primary: true },
            ].filter(Boolean);
        }
        return [
            { label: this.intl.t('pallet.ui.purchasing.duplicate'), icon: 'copy', run: () => buying.duplicate(order) },
            status === 'received' && { label: this.intl.t('pallet.ui.purchasing.close'), icon: 'check', primary: true, run: () => buying.closeShort(order) },
        ].filter(Boolean);
    }

    get menu() {
        const { order, buying } = this;
        if (!order) {
            return [];
        }
        const { status, units, approval } = order;
        const isDone = DONE.includes(status);
        return [
            this.isWithSupplier && { label: this.intl.t('pallet.ui.purchasing.remind-supplier'), icon: 'mail', run: () => buying.remind([order]) },
            this.isWithSupplier &&
                !order.revision_state && {
                    label: this.intl.t('pallet.ui.purchasing.mark-confirmed'),
                    icon: 'check',
                    run: () => buying.confirm(order),
                    disabled: Boolean(order.confirmed_at),
                    note: order.confirmed_at ? this.intl.t('pallet.ui.purchasing.done') : null,
                },
            this.isWithSupplier && !order.revision_state && { label: this.intl.t('pallet.ui.purchasing.send-again'), icon: 'send', run: () => buying.send(order) },
            !isDone && { label: this.intl.t('pallet.ui.purchasing.move-expected-date'), icon: 'calendar', run: () => buying.moveExpected([order]) },
            approval?.is_waiting && { label: this.intl.t('pallet.ui.purchasing.withdraw'), icon: 'undo', disabled: !approval.can_withdraw, run: () => buying.withdraw(order) },
            { label: this.intl.t('pallet.ui.purchasing.download-pdf'), icon: 'download', run: this.pdf },
            { label: this.intl.t('pallet.ui.purchasing.duplicate'), icon: 'copy', run: () => buying.duplicate(order) },
            { rule: true },
            this.isWithSupplier &&
                units.outstanding > 0 && {
                    label: this.intl.t('pallet.ui.purchasing.close-short-units-not-coming', { units: this.f.num(units.outstanding) }),
                    icon: 'check',
                    run: () => buying.closeShort(order),
                },
            status === 'draft' && order.can_delete
                ? { label: this.intl.t('pallet.ui.purchasing.delete-draft'), icon: 'trash', danger: true, run: this.discard }
                : {
                      label: this.intl.t('pallet.ui.purchasing.cancel-order'),
                      icon: 'ban',
                      danger: true,
                      disabled: isDone || units.received > 0 || Boolean(approval?.is_waiting),
                      note:
                          units.received > 0
                              ? this.intl.t('pallet.ui.purchasing.goods-were-received')
                              : isDone
                                ? this.intl.t('pallet.ui.purchasing.it-is-done')
                                : approval?.is_waiting
                                  ? this.intl.t('pallet.ui.purchasing.withdraw-it-first')
                                  : null,
                      run: () => buying.cancel(order),
                  },
        ].filter(Boolean);
    }

    pdf = () => this.buying.pdf([this.order]);
    markSent = () =>
        this.buying.run(this.order, 'mark-sent', { is_incoming: this.order.is_incoming }, this.intl.t('pallet.ui.purchasing.number-marked-as-sent', { number: this.order.number }));
    discard = async () => (await this.buying.discard(this.order)) && this.close();

    receive = async () => {
        const { order } = this;
        if (
            order.status === 'approved' &&
            !(await this.flow.confirm({
                title: this.intl.t('pallet.ui.purchasing.receive-an-order-that-was-not'),
                body: this.intl.t('pallet.ui.purchasing.the-supplier-was-never-sent-number', { number: order.number }),
                accept: this.intl.t('pallet.ui.purchasing.receive-anyway'),
                icon: 'warning',
            }))
        ) {
            return;
        }
        this.buying.receive(order);
    };

    approve = () => this.act('approve', () => this.buying.approve(this.order));

    /* ── The banner over the figures ────────────────────────────────────── */

    get banner() {
        const { order, buying } = this;
        const { approval, status } = order;
        const money = this.f.money(order.totals.total, order.currency);
        const waiting = approval?.steps.find((step) => step.status === 'waiting');
        const earlier = approval?.steps.filter((step) => step.status === 'approved').at(-1);
        if (approval?.is_waiting && approval.is_asked) {
            return {
                tone: 'pk-warn',
                icon: 'shield',
                strong: approval.requested_by?.name ?? this.intl.t('pallet.ui.purchasing.somebody-2'),
                text: [
                    this.intl.t('pallet.ui.purchasing.asks-you-to-approve'),
                    money,
                    this.intl.t('pallet.ui.purchasing.rule-rule-2', { rule: buying.ruleName(waiting.rule) }),
                    approval.message && `“${approval.message}”`,
                ]
                    .filter(Boolean)
                    .join(' · '),
            };
        }
        if (order.revision_state === 'awaiting') {
            return {
                tone: 'pk-warn',
                icon: 'clock',
                before: this.intl.t('pallet.ui.purchasing.revision-number-is-waiting-for', { number: order.revision }),
                strong: approval?.waits_for?.name ?? '—',
                text: this.intl.t('pallet.ui.purchasing.receiving-continues-against-its-lines-the', { number: order.changed?.against ?? order.revision - 1 }),
                action: { label: this.intl.t('pallet.ui.purchasing.remind'), run: () => buying.remindApprover(order) },
            };
        }
        if (approval?.is_waiting) {
            return {
                tone: 'pk-warn',
                icon: 'clock',
                before: this.intl.t('pallet.ui.purchasing.waiting-for'),
                strong: approval.waits_for?.name ?? '—',
                text: [
                    approval.of > 1 && this.intl.t('pallet.ui.purchasing.step-at-of-of-2', { at: approval.current, of: approval.of }),
                    earlier && this.intl.t('pallet.ui.purchasing.name-approved-when', { name: earlier.approver?.name, when: this.f.ago(earlier.decided_at) }),
                ]
                    .filter(Boolean)
                    .join(' '),
            };
        }
        if (order.badges.includes('rejected')) {
            const last = approval?.steps.find((step) => step.status === 'rejected');
            return last
                ? {
                      tone: 'pk-crit',
                      icon: 'x',
                      strong: this.intl.t('pallet.ui.purchasing.rejected-by-name', { name: last.approver?.name }),
                      text: ` · ${buying.reasonName(last.reason)} · “${last.comment}”`,
                      action: { label: this.intl.t('pallet.ui.purchasing.edit-and-resubmit'), icon: 'pencil', primary: true, run: () => buying.edit(order) },
                  }
                : {
                      tone: 'pk-warn',
                      icon: 'clock',
                      strong: this.intl.t('pallet.ui.purchasing.the-approval-request-ran-out'),
                      text: this.intl.t('pallet.ui.purchasing.submit-it-again-when-it-is'),
                  };
        }
        if (order.send_error && status === 'approved') {
            return {
                tone: 'pk-crit',
                icon: 'warning',
                strong: this.intl.t('pallet.ui.purchasing.email-to-to-failed', { to: order.sent_to ?? order.contact?.email ?? '—' }),
                text: ` · ${order.send_error} ${this.intl.t('pallet.ui.purchasing.the-order-is-still-approved-the')}`,
                action: { label: this.intl.t('pallet.ui.purchasing.fix-the-address'), run: () => buying.send(order) },
            };
        }
        if (status === 'approved') {
            const by = earlier?.approver?.name;
            return {
                tone: 'pk-ok',
                icon: 'check',
                strong: by ? this.intl.t('pallet.ui.purchasing.approved-by-name', { name: by }) : this.intl.t('pallet.ui.purchasing.approved'),
                text: `${order.approved_at ? ` · ${this.f.ago(order.approved_at)}. ` : '. '}${this.intl.t('pallet.ui.purchasing.not-sent-yet-the-supplier-has')}`,
            };
        }
        if (order.revision_state === 'to_send') {
            return {
                tone: 'pk-info',
                icon: 'send',
                strong: this.intl.t('pallet.ui.purchasing.revision-number-is-approved', { number: order.revision }),
                text: this.intl.t('pallet.ui.purchasing.the-supplier-still-has-revision-number', { number: order.changed?.against ?? order.revision - 1 }),
            };
        }
        if (status === 'sent' && !order.confirmed_at) {
            return {
                tone: 'pk-info',
                icon: 'mail',
                before: order.sent_to ? this.intl.t('pallet.ui.purchasing.emailed-to') : null,
                strong: order.sent_to ?? this.intl.t('pallet.ui.purchasing.marked-as-sent'),
                text: ` · ${this.f.when(order.sent_at ?? order.created_at)}. ${this.intl.t('pallet.ui.purchasing.waiting-for-the-supplier-to-confirm')}`,
            };
        }
        if (status === 'cancelled' || status === 'closed_short') {
            const why = order.closed?.reason;
            return { tone: 'pk-neu', icon: 'ban', strong: buying.statusName(status), text: why ? ` · ${why}` : '' };
        }
        return null;
    }

    /* ── Figures and tabs ───────────────────────────────────────────────── */

    get inDays() {
        const days = this.order.expected_at ? differenceInCalendarDays(new Date(`${this.order.expected_at}T00:00:00`), new Date()) : null;
        if (days === null) {
            return null;
        }
        return days === 0
            ? this.intl.t('pallet.ui.purchasing.today')
            : days > 0
              ? this.intl.t('pallet.ui.purchasing.in-days-days', { days })
              : this.intl.t('pallet.ui.purchasing.days-days-late', { days: -days });
    }

    get strip() {
        const { order, f } = this;
        const { units, totals, approval, status, counts, changed } = order;
        const isDone = DONE.includes(status);
        const tax = totals.taxes.length
            ? this.intl.t('pallet.ui.purchasing.incl-tax', { tax: totals.taxes.length === 1 ? totals.taxes[0].name.split(' ')[0] : this.intl.t('pallet.ui.purchasing.tax-2') })
            : this.intl.t('pallet.ui.purchasing.no-tax');
        const ordered = {
            label: this.intl.t('pallet.ui.purchasing.ordered'),
            value: f.num(units.ordered),
            note: this.intl.t('pallet.ui.purchasing.count-lines', { count: order.lines.length }),
        };
        const total = {
            label: this.intl.t('pallet.ui.purchasing.total'),
            value: order.currency ? f.money(totals.total, order.currency) : this.intl.t('pallet.ui.purchasing.no-currency'),
            note: order.revision > 1 ? this.intl.t('pallet.ui.purchasing.rev-number-2', { number: order.revision }) : tax,
        };
        const received = {
            label: this.intl.t('pallet.ui.purchasing.received'),
            value: f.num(units.received),
            note: this.intl.t('pallet.ui.purchasing.count-receipts', { count: counts.receipts }),
        };
        const left = {
            label: this.intl.t('pallet.ui.purchasing.outstanding'),
            value: f.num(isDone ? 0 : units.outstanding),
            note: isDone ? this.intl.t('pallet.ui.purchasing.nothing-due') : order.expected_at ? this.intl.t('pallet.ui.purchasing.due-date', { date: f.date(order.expected_at) }) : '—',
        };
        const expected = {
            label: this.intl.t('pallet.ui.purchasing.expected'),
            value: f.date(order.expected_at),
            note: isDone ? '—' : ['draft', 'awaiting_approval', 'approved'].includes(status) ? this.intl.t('pallet.ui.purchasing.not-sent-yet') : (this.inDays ?? '—'),
            tone: order.days_late > 0 ? 'pk-t-crit' : '',
        };
        if (order.badges.includes('rejected') && approval) {
            const last = approval.steps.find((step) => step.status === 'rejected');
            return [
                ordered,
                total,
                {
                    label: this.intl.t('pallet.ui.purchasing.approval'),
                    value: last ? this.intl.t('pallet.ui.purchasing.rejected') : this.intl.t('pallet.ui.purchasing.expired'),
                    note: last ? `${last.approver?.name} · ${f.date(last.decided_at)}` : '—',
                    tone: 'pk-t-crit',
                },
                expected,
            ];
        }
        if (status === 'awaiting_approval') {
            return [
                ordered,
                received,
                total,
                {
                    label: this.intl.t('pallet.ui.purchasing.approval'),
                    value: this.intl.t('pallet.ui.purchasing.done-of-of', { done: approval?.done ?? 0, of: approval?.of ?? 1 }),
                    note: approval?.waits_for?.name ?? '—',
                },
                approval?.expires_at ? { label: this.intl.t('pallet.ui.purchasing.expires'), value: f.date(approval.expires_at), note: f.ago(approval.expires_at) } : left,
                expected,
            ];
        }
        if (order.revision_state && changed) {
            return [
                ordered,
                received,
                left,
                total,
                {
                    label: this.intl.t('pallet.ui.purchasing.change'),
                    value: changed.percent === null ? this.buying.signedMoney(changed.amount, order.currency) : `${f.signed(changed.percent)}%`,
                    note: this.intl.t('pallet.ui.purchasing.vs-rev-number', { number: changed.against }),
                },
                expected,
            ];
        }
        if (status === 'sent') {
            return [
                ordered,
                received,
                {
                    label: this.intl.t('pallet.ui.purchasing.incoming'),
                    value: f.num(order.is_incoming ? units.outstanding : 0),
                    note: order.is_incoming ? this.intl.t('pallet.ui.purchasing.at-warehouse', { warehouse: order.warehouse?.name }) : this.intl.t('pallet.ui.purchasing.not-counted'),
                },
                total,
                { label: this.intl.t('pallet.ui.purchasing.confirmed'), value: '—', note: this.intl.t('pallet.ui.purchasing.waiting-2') },
                expected,
            ];
        }
        return [
            ordered,
            received,
            left,
            total,
            {
                label: this.intl.t('pallet.ui.purchasing.landed'),
                value: order.landed ? f.money(order.landed, order.currency) : '—',
                note: order.landed ? this.intl.t('pallet.ui.purchasing.with-costs') : this.intl.t('pallet.ui.purchasing.no-costs-yet'),
            },
            expected,
        ];
    }

    get sections() {
        const { counts, lines } = this.order;
        return [
            { id: 'lines', label: this.intl.t('pallet.ui.purchasing.lines'), count: lines.length },
            { id: 'receipts', label: this.intl.t('pallet.ui.purchasing.receipts'), count: counts.receipts },
            { id: 'costs', label: this.intl.t('pallet.ui.purchasing.costs') },
            { id: 'discrepancies', label: this.intl.t('pallet.ui.purchasing.discrepancies'), count: counts.discrepancies },
            { id: 'attachments', label: this.intl.t('pallet.ui.purchasing.attachments'), count: counts.attachments },
            { id: 'activity', label: this.intl.t('pallet.ui.purchasing.activity'), count: counts.activity },
            { id: 'revisions', label: this.intl.t('pallet.ui.purchasing.revisions'), count: counts.revisions },
        ];
    }

    /** The receiving, cost and discrepancy tabs come with their own flows; until then their tab says so. */
    get section() {
        return `purchase-order/tab-${this.tab}`;
    }

    get aside() {
        const { order, f } = this;
        const { supplier, contact, warehouse, approval } = order;
        const approvers = [...new Set((approval?.steps ?? []).filter((step) => step.status === 'approved').map((step) => step.approver?.name))].filter(Boolean);
        const fact = (label, value, more = {}) => ({ label, value: value || '—', ...more });
        return [
            {
                title: this.intl.t('pallet.ui.purchasing.supplier'),
                facts: [
                    fact(this.intl.t('pallet.ui.purchasing.name'), supplier?.name, {
                        isWide: true,
                        open: supplier ? () => this.openRoute('catalog.suppliers.index.details', supplier.id) : null,
                    }),
                    fact(this.intl.t('pallet.ui.purchasing.contact'), contact?.name),
                    fact(this.intl.t('pallet.ui.purchasing.email'), contact?.email ?? supplier?.email),
                    fact(this.intl.t('pallet.ui.purchasing.their-ref'), order.supplier_reference),
                    fact(this.intl.t('pallet.ui.purchasing.confirmed'), order.confirmed_at && f.date(order.confirmed_at)),
                ],
            },
            {
                title: this.intl.t('pallet.ui.purchasing.ship-to'),
                facts: [
                    fact(this.intl.t('pallet.ui.purchasing.warehouse'), warehouse?.name, {
                        open: warehouse ? () => this.openRoute('facilities.warehouses.index.details', warehouse.id) : null,
                    }),
                    fact(this.intl.t('pallet.ui.purchasing.dock'), warehouse?.dock),
                    fact(this.intl.t('pallet.ui.purchasing.receive-into'), warehouse?.receive_into?.name),
                    fact(
                        this.intl.t('pallet.ui.purchasing.over-receipt'),
                        order.over_receipt === null ? null : this.intl.t('pallet.ui.purchasing.share-tolerance', { share: order.over_receipt })
                    ),
                ],
            },
            {
                title: this.intl.t('pallet.ui.purchasing.terms'),
                facts: [
                    fact(this.intl.t('pallet.ui.purchasing.payment'), order.payment_terms),
                    fact(this.intl.t('pallet.ui.purchasing.incoterms'), order.incoterms),
                    fact(this.intl.t('pallet.ui.purchasing.currency'), order.currency),
                    fact(this.intl.t('pallet.ui.purchasing.ship-via'), order.ship_via),
                ],
            },
            {
                title: this.intl.t('pallet.ui.purchasing.people-and-dates'),
                facts: [
                    fact(this.intl.t('pallet.ui.purchasing.buyer'), order.buyer?.name),
                    fact(
                        this.intl.t('pallet.ui.purchasing.approved-by'),
                        approvers.join(' · ') ||
                            (approval?.is_waiting ? this.intl.t('pallet.ui.purchasing.pending') : order.approved_at ? this.intl.t('pallet.ui.purchasing.no-approval-needed') : null)
                    ),
                    fact(this.intl.t('pallet.ui.purchasing.ordered'), f.fullDate(order.ordered_at)),
                    fact(this.intl.t('pallet.ui.purchasing.expected'), f.fullDate(order.expected_at)),
                ],
            },
        ];
    }
}
