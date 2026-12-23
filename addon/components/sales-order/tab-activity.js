import PkComponent, { tracked } from '../../utils/pk-component';

/** Everything that happened to an order, newest first, with a comment box that can tell people. */
export default class SalesOrderTabActivityComponent extends PkComponent {
    @tracked log = null;
    @tracked kind = '';
    @tracked comment = '';
    @tracked people = null;
    @tracked suggested = [];
    mentions = new Map();

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['sales-orders'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    get selling() {
        return this.args.doc.selling;
    }

    load = () => {
        this.loadError = null;
        return this.read('log', () => this.api.get(`sales-orders/${this.order.uuid}/activity`, { kind: this.kind }));
    };

    pick = (kind) => {
        this.kind = kind;
        this.load();
    };

    get kinds() {
        const { all = 0, counts = {}, groups = [] } = this.log ?? {};
        return [
            { id: '', label: this.intl.t('pallet.ui.selling.all'), count: all },
            { id: 'stock', label: this.intl.t('pallet.ui.selling.stock'), count: counts.stock ?? 0 },
            { id: 'status', label: this.intl.t('pallet.ui.selling.status'), count: counts.status ?? 0 },
            { id: 'changes', label: this.intl.t('pallet.ui.selling.changes'), count: counts.changes ?? 0 },
            { id: 'emails', label: this.intl.t('pallet.ui.selling.emails'), count: counts.emails ?? 0 },
            ...groups.map((group) => ({ id: group.key, label: group.label, count: counts[group.key] ?? 0 })),
            { id: 'comments', label: this.intl.t('pallet.ui.selling.comments'), count: counts.comments ?? 0 },
        ];
    }

    get events() {
        return (this.log?.events ?? []).map((event) => {
            const { f } = this;
            const meta = Array.isArray(event.meta) ? {} : (event.meta ?? {});
            const says = this.wordsOf({ ...event, meta });
            return { ...event, icon: 'clock', ...says, about: [f.when(event.at), event.by, says.about, event.is_ext ? event.why : null].flat().filter(Boolean).join(' · ') };
        });
    }

    changesOf(changes = []) {
        const { f, order, selling } = this;
        const money = (amount) => f.money(amount, order.currency);
        const show = {
            unit_price: money,
            shipping: money,
            ship_by: (date) => f.date(date),
            quantity: (units) => f.num(units),
            discount: (share) => `${Number(share) || 0}%`,
            delivery_method: (method) => selling.methodShort(method),
            priority: selling.priorityName,
            allocation_rule: selling.ruleName,
            short_rule: selling.shortRuleName,
            allow_partial: (is) => (is ? this.intl.t('pallet.ui.selling.allowed') : this.intl.t('pallet.ui.selling.ship-complete')),
        };
        const name = {
            customer: this.intl.t('pallet.ui.selling.customer-2'),
            contact: this.intl.t('pallet.ui.selling.contact'),
            ship_to: this.intl.t('pallet.ui.selling.ship-to-2'),
            bill_to: this.intl.t('pallet.ui.selling.bill-to-2'),
            ship_from: this.intl.t('pallet.ui.selling.ship-from-2'),
            ship_by: this.intl.t('pallet.ui.selling.ship-by-2'),
            customer_po: this.intl.t('pallet.ui.selling.customer-po-2'),
            price_list: this.intl.t('pallet.ui.selling.price-list-2'),
            delivery_method: this.intl.t('pallet.ui.selling.delivery-2'),
            priority: this.intl.t('pallet.ui.selling.priority-2'),
            allocation_rule: this.intl.t('pallet.ui.selling.allocation-2'),
            min_shelf_days: this.intl.t('pallet.ui.selling.shelf-life-2'),
            allow_partial: this.intl.t('pallet.ui.selling.partial-shipments-2'),
            short_rule: this.intl.t('pallet.ui.selling.short-lines-2'),
            shipping: this.intl.t('pallet.ui.selling.shipping-2'),
            customer_note: this.intl.t('pallet.ui.selling.note-to-customer-2'),
            internal_note: this.intl.t('pallet.ui.selling.internal-note-2'),
            quantity: this.intl.t('pallet.ui.selling.quantity'),
            unit_price: this.intl.t('pallet.ui.selling.price-2'),
            discount: this.intl.t('pallet.ui.selling.discount'),
            tax_name: this.intl.t('pallet.ui.selling.tax'),
        };
        return changes.map(({ line, field, from, to }) => {
            const write = (value) => (value === null || value === '' || value === undefined ? '—' : (show[field]?.(value) ?? value));
            if (field === 'added') {
                return this.intl.t('pallet.ui.selling.name-added-units', { name: line, units: f.num(to) });
            }
            return field === 'removed'
                ? this.intl.t('pallet.ui.selling.name-removed', { name: line })
                : `${[line, name[field] ?? field].filter(Boolean).join(' ')} ${write(from)} → ${write(to)}`;
        });
    }

    /** What an event is called, with its icon, the facts under it, and what it changed. */
    wordsOf({ action, meta, why, is_ext: isExt, label }) {
        const { f, order, selling } = this;
        const units = f.num(meta.units);
        const money = (amount) => f.money(amount, order.currency);
        const row = (icon, title, about, tone, chips) => ({ icon, title, about, tone, chips: (chips ?? []).filter(Boolean) });
        const words = {
            Created: () =>
                row('plus', meta.reference ? this.intl.t('pallet.ui.selling.created-from-name', { name: meta.reference }) : this.intl.t('pallet.ui.selling.created'), [
                    meta.lines && this.intl.t('pallet.ui.selling.count-lines', { count: meta.lines }),
                ]),
            Placed: () => row('check', this.intl.t('pallet.ui.selling.placed'), [this.intl.t('pallet.ui.selling.units-units', { units })], 'pk-info'),
            Changed: () =>
                row(
                    'pencil',
                    this.intl.t('pallet.ui.selling.changed'),
                    [meta.total && meta.total[0] !== meta.total[1] && this.intl.t('pallet.ui.selling.total-from-to', { from: money(meta.total[0]), to: money(meta.total[1]) })],
                    null,
                    this.changesOf(meta.changes)
                ),
            Allocated: () =>
                row(
                    'lock',
                    this.intl.t('pallet.ui.selling.allocated-units', { units }),
                    [
                        meta.rule && selling.ruleName(meta.rule),
                        meta.holds && this.intl.t('pallet.ui.selling.count-holds', { count: meta.holds }),
                        meta.short && this.intl.t('pallet.ui.selling.units-short', { units: f.num(meta.short) }),
                        meta.from,
                    ],
                    'pk-info'
                ),
            Reserved: () =>
                row(
                    'lock',
                    this.intl.t('pallet.ui.selling.reserved-units', { units }),
                    [meta.until && this.intl.t('pallet.ui.selling.until-time', { time: f.when(meta.until) }), why],
                    'pk-info'
                ),
            Released: () => row('undo', this.intl.t('pallet.ui.selling.released-units', { units }), [(meta.numbers ?? []).join(', '), why]),
            Decided: () =>
                row(
                    'split',
                    this.intl.t('pallet.ui.selling.name-decision', {
                        name: meta.line,
                        decision: meta.kind === 'cancel' ? this.intl.t('pallet.ui.selling.cancel-the-short-units') : (selling.decisionBadge({ kind: meta.kind })?.text ?? meta.kind),
                    }),
                    [this.intl.t('pallet.ui.selling.units-units', { units }), meta.po, meta.by_default && this.intl.t('pallet.ui.selling.by-the-rule-on-the-order')]
                ),
            'Substitute offered': () =>
                row(
                    'mail',
                    this.intl.t('pallet.ui.selling.substitute-offered-name', { name: meta.with }),
                    [this.intl.t('pallet.ui.selling.instead-of-name', { name: meta.line }), meta.to],
                    'pk-warn'
                ),
            Substituted: () =>
                row('swap', this.intl.t('pallet.ui.selling.substituted-with-name', { name: meta.with }), [this.intl.t('pallet.ui.selling.instead-of-name', { name: meta.line })]),
            'Substitute approved': () => row('check', this.intl.t('pallet.ui.selling.substitute-approved'), [meta.with], 'pk-ok'),
            'Substitute declined': () => row('x', this.intl.t('pallet.ui.selling.substitute-declined'), [meta.line], 'pk-crit'),
            'Substitute withdrawn': () => row('undo', this.intl.t('pallet.ui.selling.substitute-withdrawn'), [meta.line]),
            'Substitute not answered': () =>
                row('clock', this.intl.t('pallet.ui.selling.no-answer-about-the-substitute'), [this.intl.t('pallet.ui.selling.name-is-backordered', { name: meta.line })], 'pk-warn'),
            'Transfer planned': () =>
                row('truck', this.intl.t('pallet.ui.selling.transfer-number-planned', { number: meta.number }), [
                    this.intl.t('pallet.ui.selling.units-units', { units }),
                    `${meta.from} → ${meta.to}`,
                ]),
            'Approval asked': () =>
                row(
                    'shield',
                    this.intl.t('pallet.ui.selling.approval-asked'),
                    [
                        meta.kind === 'credit'
                            ? this.intl.t('pallet.ui.selling.amount-over-the-credit-limit', { amount: money(meta.amount) })
                            : meta.units && this.intl.t('pallet.ui.selling.units-units', { units }),
                        meta.shipment,
                        why,
                    ],
                    'pk-warn'
                ),
            Approved: () =>
                row(
                    'check',
                    this.intl.t('pallet.ui.selling.approved'),
                    [meta.kind === 'credit' ? this.intl.t('pallet.ui.selling.credit') : meta.units && this.intl.t('pallet.ui.selling.units-units', { units }), why],
                    'pk-ok'
                ),
            Rejected: () => row('x', this.intl.t('pallet.ui.selling.rejected'), [why], 'pk-crit'),
            'Approval withdrawn': () => row('undo', this.intl.t('pallet.ui.selling.request-withdrawn')),
            'Put on hold': () => row('ban', this.intl.t('pallet.ui.selling.put-on-hold'), [why], 'pk-warn'),
            'Taken off hold': () => row('play', this.intl.t('pallet.ui.selling.taken-off-hold')),
            Cancelled: () =>
                row(
                    'ban',
                    meta.is_whole ? this.intl.t('pallet.ui.selling.cancelled') : this.intl.t('pallet.ui.selling.cancelled-units-units-on-count-lines', { units, count: meta.lines ?? 1 }),
                    [why, meta.note],
                    'pk-warn',
                    (meta.changes ?? []).map((change) => `${change.sku ?? change.line} ${f.num(change.from)} → ${f.num(change.to)}`)
                ),
            'Put back': () => row('undo', this.intl.t('pallet.ui.selling.units-put-back', { units }), [meta.product, meta.to, meta.number], 'pk-ok'),
            'Picking started': () =>
                row(
                    'waves',
                    meta.wave ? this.intl.t('pallet.ui.selling.released-in-wave', { wave: meta.wave }) : this.intl.t('pallet.ui.selling.picking-started'),
                    [(meta.lists ?? []).join(', '), meta.units && this.intl.t('pallet.ui.selling.units-units', { units })],
                    'pk-info'
                ),
            Picked: () => row('scan', this.intl.t('pallet.ui.selling.picked-units', { units }), [meta.list], 'pk-info'),
            'Short at picking': () =>
                row(
                    'warning',
                    this.intl.t('pallet.ui.selling.short-pick-at-place-units-product', { place: meta.location ?? '—', units, product: meta.product }),
                    [meta.reason, meta.replaced && this.intl.t('pallet.ui.selling.units-taken-from-place', { units: f.num(meta.replaced), place: meta.from ?? '—' })],
                    'pk-warn'
                ),
            'Packed short': () => row('warning', this.intl.t('pallet.ui.selling.packed-short-units-product', { units, product: meta.product }), [meta.list], 'pk-warn'),
            'Sent back to pick': () => row('undo', this.intl.t('pallet.ui.selling.sent-back-to-pick-units-product', { units, product: meta.product }), [meta.list]),
            Packed: () =>
                row('box', this.intl.t('pallet.ui.selling.packed-in-count-cartons', { count: meta.cartons ?? 0 }), [
                    meta.weight && this.intl.t('pallet.ui.selling.weight-kg', { weight: f.num(meta.weight) }),
                ]),
            Shipped: () =>
                row(
                    'logout',
                    meta.units ? this.intl.t('pallet.ui.selling.shipped-units-units', { units }) : this.intl.t('pallet.ui.selling.shipped'),
                    [meta.shipment, meta.carrier ?? selling.methodShort(meta.method)],
                    'pk-ok'
                ),
            'Handed over': () => row('truck', this.intl.t('pallet.ui.selling.handed-over'), [meta.shipment], 'pk-ok'),
            Delivered: () => row('check', this.intl.t('pallet.ui.selling.delivered'), [meta.shipment], 'pk-ok'),
            'Could not post': () => row('warning', this.intl.t('pallet.ui.selling.stock-did-not-match-when-it'), [meta.shipment], 'pk-crit'),
            'Shipment undone': () => row('undo', this.intl.t('pallet.ui.selling.shipment-undone'), [meta.shipment]),
            'Shipment cancelled': () => row('x', this.intl.t('pallet.ui.selling.shipment-cancelled'), [meta.shipment]),
            'Carrier booked': () =>
                row(
                    'send',
                    this.intl.t('pallet.ui.carriers.booked-with-carrier', { carrier: meta.carrier }),
                    [meta.shipment, meta.service, meta.tracking, meta.price !== undefined && f.money(meta.price, meta.currency)],
                    'pk-ok'
                ),
            'Carrier booking failed': () => row('warning', this.intl.t('pallet.ui.carriers.carrier-did-not-take-the-booking', { carrier: meta.carrier }), [meta.shipment, why], 'pk-crit'),
            'Carrier booking voided': () => row('x', this.intl.t('pallet.ui.carriers.booking-with-carrier-voided', { carrier: meta.carrier }), [meta.shipment, meta.tracking]),
            'Carrier pickup booked': () => row('truck', this.intl.t('pallet.ui.carriers.carrier-comes-to-collect', { carrier: meta.carrier }), [meta.shipment, meta.reference]),
            'Carrier update': () =>
                row(
                    { delivered: 'check', exception: 'warning', returned: 'return', cancelled: 'ban' }[meta.status] ?? 'truck',
                    {
                        pending: this.intl.t('pallet.ui.carriers.carrier-booked', { carrier: meta.carrier }),
                        in_transit: this.intl.t('pallet.ui.carriers.carrier-has-it', { carrier: meta.carrier }),
                        out_for_delivery: this.intl.t('pallet.ui.carriers.carrier-out-for-delivery', { carrier: meta.carrier }),
                        delivered: this.intl.t('pallet.ui.carriers.carrier-delivered', { carrier: meta.carrier }),
                        exception: this.intl.t('pallet.ui.carriers.carrier-reports-a-problem', { carrier: meta.carrier }),
                        returned: this.intl.t('pallet.ui.carriers.carrier-on-its-way-back', { carrier: meta.carrier }),
                        cancelled: this.intl.t('pallet.ui.carriers.carrier-cancelled-the-booking', { carrier: meta.carrier }),
                    }[meta.status] ?? meta.carrier,
                    [meta.shipment, meta.text, meta.location],
                    { delivered: 'pk-ok', exception: 'pk-crit', returned: 'pk-warn', cancelled: 'pk-warn' }[meta.status] ?? 'pk-info'
                ),
            'Return label made': () =>
                row('return', this.intl.t('pallet.ui.carriers.return-label-made-for-number', { number: meta.return }), [
                    meta.carrier,
                    meta.tracking,
                    meta.price !== undefined && f.money(meta.price, meta.currency),
                ]),
            'Return label voided': () => row('x', this.intl.t('pallet.ui.carriers.return-label-of-number-voided', { number: meta.return }), [meta.carrier]),
            'Return created': () => row('undo', this.intl.t('pallet.ui.selling.return-number-created', { number: meta.return }), [this.intl.t('pallet.ui.selling.units-units', { units })]),
            'Return received': () =>
                row('inbox', this.intl.t('pallet.ui.selling.return-number-received', { number: meta.return }), [this.intl.t('pallet.ui.selling.units-units', { units })]),
            'Return inspected': () => row('check', this.intl.t('pallet.ui.selling.return-number-inspected', { number: meta.return })),
            'Return credited': () => row('undo', this.intl.t('pallet.ui.selling.return-number-credited', { number: meta.return }), [meta.amount && money(meta.amount)]),
            'Replacement made': () => row('swap', this.intl.t('pallet.ui.selling.replacement-number-made', { number: meta.number }), [meta.return]),
            'Return cancelled': () => row('x', this.intl.t('pallet.ui.selling.return-number-cancelled', { number: meta.return })),
            Emailed: () => row('mail', meta.subject ?? this.intl.t('pallet.ui.selling.emailed'), [[meta.to].flat().join(', ')]),
            'Email failed': () => row('warning', this.intl.t('pallet.ui.selling.email-failed'), [[meta.to].flat().join(', '), meta.error], 'pk-crit'),
            Comment: () => ({ ...row('message', this.intl.t('pallet.ui.selling.comment')), text: meta.comment }),
        };
        if (isExt) {
            return { ...row(meta.icon ?? 'store', label ?? action, [meta.text], meta.tone, meta.chips), text: meta.comment };
        }
        return words[action]?.() ?? row('clock', action, [why]);
    }

    /* ── Comments ───────────────────────────────────────────────────────── */

    setField = (element) => {
        this.field = element;
    };

    write = async (event) => {
        this.comment = event.target.value;
        this.error = null;
        const typed = /@([^@]{0,40})$/.exec(this.comment.slice(0, event.target.selectionStart));
        if (!typed || [...this.mentions.keys()].some((name) => typed[1].startsWith(name))) {
            this.suggested = [];
            return;
        }
        this.at = typed.index;
        if (!this.people) {
            await this.read('people', () => this.api.get('purchase-orders/buyers'));
        }
        const needle = typed[1].toLowerCase();
        this.suggested = (this.people ?? []).filter((person) => person.name?.toLowerCase().includes(needle)).slice(0, 6);
    };

    onKeydown = (event) => {
        if (event.key === 'Enter' && this.suggested.length) {
            event.preventDefault();
            this.mention(this.suggested[0]);
        }
    };

    mention = (person) => {
        this.mentions.set(person.name, person.uuid);
        this.comment = `${this.comment.slice(0, this.at)}@${person.name} `;
        this.suggested = [];
        this.field?.focus();
    };

    post = async (event) => {
        event.preventDefault();
        const content = this.comment.trim();
        if (!content) {
            return;
        }
        const mentions = [...this.mentions].filter(([name]) => content.includes(`@${name}`)).map(([, uuid]) => uuid);
        const saved = await this.act('comment', () => this.api.post(`sales-orders/${this.order.uuid}/comments`, { content, mentions }));
        if (saved) {
            this.comment = '';
            this.mentions.clear();
            this.api.changed('sales-orders');
            saved.notified && this.flow.toast(this.intl.t('pallet.ui.selling.comment-added-count-people-told', { count: saved.notified }));
        }
    };

    export = async () => {
        if (
            !(await this.act('export', () =>
                this.api.download(`sales-orders/${this.order.uuid}/activity`, { format: 'csv', kind: this.kind }, { fileName: `${this.order.number}-activity.csv` })
            ))
        ) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
