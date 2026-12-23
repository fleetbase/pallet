import { getOwner } from '@ember/application';
import { next } from '@ember/runloop';
import PkDocBase from '../../utils/pk-doc';
import Selling, { totalsOf } from '../../utils/selling';
import { openDocument } from '../../utils/pk-open';

/**
 * The tabs of a sales order, in order. Each is a component given `@doc`; a tab shows once its component
 * exists, so one that another area brings needs only its line here and its name in `tabNames`. `isBare` leaves out the steps and figures over it, `count` names one
 * of the order's counts. Other extensions add theirs through the extension service.
 */
const TABS = [
    { id: 'overview', component: 'sales-order/tab-overview' },
    { id: 'lines', component: 'sales-order/tab-lines', count: 'lines', isBare: true },
    { id: 'allocation', component: 'sales-order/tab-allocation', count: 'holds' },
    { id: 'fulfilment', component: 'sales-order/tab-fulfilment', count: 'shipments' },
    { id: 'returns', component: 'sales-order/tab-returns', count: 'returns', isBare: true },
    { id: 'activity', component: 'sales-order/tab-activity', count: 'activity', isBare: true, isQuiet: true },
];

/** One sales order, whole: where it stands, what is next, its lines, what is held for it and all that happened. */
export default class SalesOrderDocumentComponent extends PkDocBase {
    icon = 'logout';
    topic = 'sales-orders';
    alsoOn = ['stock', 'transfers', 'reservations'];
    listRoute = 'orders.sales-orders.index';
    route = 'orders.sales-orders.details';

    selling = new Selling(this);

    constructor() {
        super(...arguments);
        if (this.args.edit) {
            // after this render: a sheet cannot open while the page that shows them is being drawn
            next(() => !this.isDestroying && this.startEdit());
        }
    }

    startEdit = async () => {
        const order = this.record ?? (await this.read('record', () => this.api.get(`sales-orders/${this.id}/document`)));
        order && order.can.edit === true && this.selling.edit(order);
    };

    async load() {
        this.loadError = null;
        await this.read('record', () => this.api.get(`sales-orders/${this.id}/document`));
    }

    get order() {
        return this.record;
    }

    get title() {
        return this.record?.number ?? '';
    }

    /* ── Tabs ───────────────────────────────────────────────────────────── */

    get tabNames() {
        return {
            overview: this.intl.t('pallet.ui.selling.overview'),
            lines: this.intl.t('pallet.ui.selling.lines'),
            allocation: this.intl.t('pallet.ui.selling.allocation-2'),
            fulfilment: this.intl.t('pallet.ui.selling.fulfilment'),
            returns: this.intl.t('pallet.ui.selling.returns'),
            activity: this.intl.t('pallet.ui.selling.activity'),
        };
    }

    get sections() {
        const names = this.tabNames;
        const owner = getOwner(this);
        const counts = this.order?.counts ?? {};
        const own = TABS.filter((tab) => owner.factoryFor(`component:${tab.component}`)).map((tab) => ({ ...tab, label: names[tab.id], count: tab.count ? (counts[tab.count] ?? 0) : null }));
        const added = this.extensions.tabs('sales-order').map((tab) => ({ ...tab, isAdded: true, isBare: true }));
        return [...own.slice(0, -1), ...added, ...own.slice(-1)];
    }

    get tab() {
        const { tab } = this.args.controller ?? {};
        return this.sections.some((one) => one.id === tab) ? tab : 'overview';
    }

    get section() {
        return this.sections.find((one) => one.id === this.tab);
    }

    goTab = (tab) => {
        this.args.controller.tab = tab === 'overview' ? '' : tab;
    };

    /* ── Head ───────────────────────────────────────────────────────────── */

    get badges() {
        const { order, f } = this;
        if (!order) {
            return [];
        }
        const isGoing = !['draft', 'cancelled', 'delivered', 'shipped', 'out_for_delivery'].includes(order.status);
        const asked = order.lines.some((line) => line.state === 'asked');
        return [
            this.selling.badge(order),
            { text: [order.channel.label, order.channel.reference].filter(Boolean).join(' '), tone: 'pk-neu' },
            ...this.extensions.collect('sales-order', 'badges', order, this.extensions.t),
            isGoing && order.ship_by && { text: this.intl.t('pallet.ui.selling.ship-by-date-2', { date: f.date(order.ship_by) }), tone: order.is_late ? 'pk-crit' : 'pk-neu' },
            isGoing &&
                order.status !== 'backordered' &&
                order.units.short > 0 && { text: this.intl.t('pallet.ui.selling.units-short', { units: f.num(order.units.short) }), tone: 'pk-crit' },
            asked && { text: this.intl.t('pallet.ui.selling.substitute-asked'), tone: 'pk-warn' },
            order.approval && { text: this.intl.t('pallet.ui.selling.needs-approval'), tone: 'pk-warn' },
            order.is_part_cancelled && { text: this.intl.t('pallet.ui.selling.part-cancelled'), tone: 'pk-warn' },
        ].filter(Boolean);
    }

    /** What the order came to before units were cancelled. */
    get totalBefore() {
        const { order } = this;
        return order.is_part_cancelled
            ? totalsOf(
                  order.lines.map((line) => ({ ...line, quantity: line.was })),
                  order.shipping
              ).total
            : null;
    }

    get facts() {
        const { order, f } = this;
        if (!order) {
            return [];
        }
        const before = this.totalBefore;
        return [
            { text: order.customer?.name ?? this.intl.t('pallet.ui.selling.no-customer') },
            { text: order.warehouse ? this.intl.t('pallet.ui.selling.ships-from-name', { name: order.warehouse.name }) : this.intl.t('pallet.ui.selling.no-warehouse-yet') },
            before === null
                ? {
                      text: order.created_by
                          ? this.intl.t('pallet.ui.selling.created-when-by-name', { when: f.when(order.created_at), name: order.created_by })
                          : this.intl.t('pallet.ui.selling.created-when', { when: f.when(order.created_at) }),
                  }
                : { text: this.intl.t('pallet.ui.selling.total-now-was-before', { now: f.money(order.totals.total, order.currency), before: f.money(before, order.currency) }) },
            ...this.extensions.collect('sales-order', 'facts', order, this.extensions.t),
        ];
    }

    get canPick() {
        const { units, status } = this.order;
        return units.allocated > units.to_transfer && ['ready', 'part_allocated'].includes(status);
    }

    get actions() {
        const { order, selling } = this;
        if (!order) {
            return [];
        }
        const { can, units, status } = order;
        const edit = { icon: 'pencil', label: '', note: can.edit === true ? this.intl.t('pallet.ui.selling.edit') : can.edit, disabled: can.edit !== true, run: () => selling.edit(order) };
        const print = { icon: 'printer', label: '', note: this.intl.t('pallet.ui.selling.download-as-a-pdf'), run: () => selling.pdf([order]) };
        if (status === 'draft') {
            return [
                { label: this.intl.t('pallet.ui.selling.reserve-stock'), icon: 'lock', disabled: !order.warehouse || !order.lines.length, run: () => selling.reserve(order) },
                {
                    label: this.intl.t('pallet.ui.selling.finish-the-order'),
                    icon: 'pencil',
                    primary: true,
                    disabled: can.edit !== true,
                    note: can.edit === true ? null : can.edit,
                    run: () => selling.edit(order),
                },
                print,
            ];
        }
        if (order.on_hold) {
            return [{ label: this.intl.t('pallet.ui.selling.resume'), icon: 'play', primary: true, run: () => selling.resume(order) }, edit, print];
        }
        const isAllocating = order.next?.do === 'allocate';
        const waits = (isAllocating || units.short > 0) && order.raw_status !== 'cancelled';
        const step = selling.nextStep(order);
        const wave = this.canPick
            ? {
                  label: status === 'part_allocated' ? this.intl.t('pallet.ui.selling.release-to-pick') : this.intl.t('pallet.ui.selling.add-to-wave'),
                  icon: status === 'part_allocated' ? 'play' : 'waves',
                  primary: true,
                  run: () => selling.wave(order),
              }
            : null;
        return [
            waits && {
                label: this.intl.t('pallet.ui.selling.allocate'),
                icon: 'check',
                primary: isAllocating,
                disabled: can.allocate !== true,
                note: can.allocate === true ? null : can.allocate,
                run: () => selling.allocate(order),
            },
            wave,
            // what is decided or answered is said in the banner, which has the button for it
            ['pick', 'pack', 'ship', 'return'].includes(order.next?.do) &&
                !wave &&
                step?.run && {
                    label: step.label,
                    icon: { pick: 'scan', pack: 'box', ship: 'truck', return: 'undo' }[order.next.do],
                    primary: order.next.do !== 'return',
                    run: () => step.run(order),
                },
            order.next?.do === 'settle' &&
                this.tab !== 'fulfilment' && { label: this.intl.t('pallet.ui.selling.see-what-is-missing'), icon: 'warning', primary: true, run: () => this.goTab('fulfilment') },
            order.next?.do === 'track' && this.tab !== 'fulfilment' && { label: this.intl.t('pallet.ui.selling.track'), icon: 'pin', run: () => this.goTab('fulfilment') },
            !['shipped', 'out_for_delivery', 'delivered', 'cancelled'].includes(status) && edit,
            print,
        ].filter(Boolean);
    }

    get menu() {
        const { order, selling } = this;
        if (!order) {
            return [];
        }
        const { can, units } = order;
        const isDraft = order.status === 'draft';
        const free = order.holds.filter((hold) => hold.state !== 'on_list');
        const blocked = (why) => ({ disabled: why !== true, note: why === true ? null : why });
        const shipped = units.shipped > 0;
        return [
            selling.isOpen(order) && !order.on_hold && { label: this.intl.t('pallet.ui.selling.put-on-hold'), icon: 'ban', disabled: !can.hold, run: () => selling.putOnHold(order) },
            order.on_hold && { label: this.intl.t('pallet.ui.selling.resume'), icon: 'play', run: () => selling.resume(order) },
            (isDraft || order.next?.do === 'allocate' || units.short > 0) &&
                order.raw_status !== 'cancelled' && { label: this.intl.t('pallet.ui.selling.reserve-stock'), icon: 'clock', disabled: !order.warehouse, run: () => selling.reserve(order) },
            free.length > 0 && { label: this.intl.t('pallet.ui.selling.release-the-holds'), icon: 'lock', ...blocked(can.allocate), run: () => selling.release(order, free) },
            units.to_transfer > 0 && { label: this.intl.t('pallet.ui.selling.plan-transfer'), icon: 'truck', run: () => selling.transfer(order) },
            { label: this.intl.t('pallet.ui.selling.duplicate'), icon: 'copy', run: () => selling.duplicate(order) },
            { label: this.intl.t('pallet.ui.selling.download-pdf'), icon: 'download', run: () => selling.pdf([order]) },
            shipped && { label: this.intl.t('pallet.ui.selling.return'), icon: 'undo', run: () => selling.takeBack(order) },
            ...this.extensions.collect('sales-order', 'menu', order, this.extensions.t, this),
            { rule: true },
            isDraft
                ? { label: this.intl.t('pallet.ui.selling.delete-the-draft'), icon: 'trash', danger: true, run: this.discard }
                : { label: this.intl.t('pallet.ui.selling.cancel-order-or-units'), icon: 'ban', danger: true, ...blocked(can.cancel), run: () => selling.cancel(order) },
        ].filter(Boolean);
    }

    discard = async () => (await this.selling.discard(this.order)) && this.close();

    /* ── What is next ───────────────────────────────────────────────────── */

    get openTask() {
        return this.order.put_backs.find((task) => task.status === 'open') ?? null;
    }

    finishTask = async () => {
        const task = this.openTask;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.selling.units-back-in-place'),
            body: this.intl.t('pallet.ui.selling.units-product-from-from-are-in', {
                units: this.f.num(task.units),
                product: task.product,
                from: task.list ?? this.intl.t('pallet.ui.selling.the-pick-list'),
                to: task.to ?? '—',
            }),
            accept: this.intl.t('pallet.ui.selling.they-are-back'),
            icon: 'check',
        });
        isSure && this.selling.run(this.order, 'put-back', { task: task.id }, this.intl.t('pallet.ui.selling.units-units-put-back', { units: this.f.num(task.units) }));
    };

    openTransfer = () => openDocument(this, { kind: 'transfer', id: this.order.next.id });

    answerApproval = async (answer) => {
        const { approval } = this.order;
        const done = { approve: this.intl.t('pallet.ui.selling.approved'), reject: this.intl.t('pallet.ui.selling.rejected'), withdraw: this.intl.t('pallet.ui.selling.request-withdrawn') }[
            answer
        ];
        if (answer !== 'approve') {
            const isSure = await this.flow.confirm({
                title: answer === 'reject' ? this.intl.t('pallet.ui.selling.reject-this-request') : this.intl.t('pallet.ui.selling.withdraw-this-request'),
                body: approval.kind === 'credit' ? this.intl.t('pallet.ui.selling.the-order-stays-a-draft') : this.intl.t('pallet.ui.selling.nothing-more-is-reserved'),
                accept: answer === 'reject' ? this.intl.t('pallet.ui.selling.reject') : this.intl.t('pallet.ui.selling.withdraw'),
            });
            if (!isSure) {
                return;
            }
        }
        await this.selling.run(this.order, 'approval', { answer }, done);
    };

    get approvalBanner() {
        const { approval, currency } = this.order;
        const { f } = this;
        const who = approval.by ?? this.intl.t('pallet.ui.selling.somebody');
        return {
            tone: 'pk-warn',
            icon: 'shield',
            strong: this.intl.t('pallet.ui.selling.needs-approval-2'),
            text: [
                approval.kind === 'credit'
                    ? this.intl.t('pallet.ui.selling.name-asks-to-go-amount-over', { name: who, amount: f.money(approval.amount, currency) })
                    : this.intl.t('pallet.ui.selling.name-asks-to-reserve-units-units', { name: who, units: f.num(approval.units) }),
                approval.why && `“${approval.why}”`,
                f.ago(approval.at),
                approval.cannot_decide && this.intl.t('pallet.ui.selling.anyone-with-permission-to-approve-sales'),
            ]
                .filter(Boolean)
                .join(' · '),
            buttons: [
                ...(approval.is_mine ? [{ label: this.intl.t('pallet.ui.selling.withdraw'), run: () => this.answerApproval('withdraw') }] : []),
                { label: this.intl.t('pallet.ui.selling.reject'), disabled: Boolean(approval.cannot_decide), note: approval.cannot_decide, run: () => this.answerApproval('reject') },
                {
                    label: this.intl.t('pallet.ui.selling.approve'),
                    primary: true,
                    disabled: Boolean(approval.cannot_decide),
                    note: approval.cannot_decide,
                    run: () => this.answerApproval('approve'),
                },
            ],
        };
    }

    /** The sentence over the document: what happens next, and the button for it when the head has none. */
    get banner() {
        const { order, f, selling } = this;
        const { next: step, units, status } = order;
        const num = (value) => f.num(value);
        const say = (text, button, tone = 'pk-info') => ({ tone, icon: 'flag', strong: this.intl.t('pallet.ui.selling.next-2'), text, buttons: button ? [button] : [] });
        if (order.approval) {
            return this.approvalBanner;
        }
        if (order.on_hold) {
            return {
                tone: 'pk-warn',
                icon: 'ban',
                strong: this.intl.t('pallet.ui.selling.on-hold'),
                text: [order.on_hold.reason, order.on_hold.by, f.when(order.on_hold.at)].filter(Boolean).join(' · '),
                buttons: [{ label: this.intl.t('pallet.ui.selling.resume'), run: () => selling.resume(order) }],
            };
        }
        if (order.stale_hold) {
            return say(
                this.intl.t('pallet.ui.selling.units-units-are-still-held-by', { units: num(order.stale_hold.units), hold: order.stale_hold.number }),
                { label: this.intl.t('pallet.ui.selling.release-hold'), run: () => selling.releaseStale(order) },
                'pk-warn'
            );
        }
        const task = this.openTask;
        if (task) {
            return say(
                [
                    this.intl.t('pallet.ui.selling.put-units-product-back-to-place', { units: num(task.units), product: task.product, place: task.to ?? '—' }),
                    units.outstanding > 0 && this.intl.t('pallet.ui.selling.the-rest-of-the-order-goes'),
                ]
                    .filter(Boolean)
                    .join(' '),
                { label: this.intl.t('pallet.ui.selling.mark-as-put-back'), run: this.finishTask }
            );
        }
        if (status === 'cancelled') {
            return {
                tone: 'pk-neu',
                icon: 'ban',
                strong: this.intl.t('pallet.ui.selling.cancelled'),
                text: [order.closed?.reason, order.closed?.at && f.when(order.closed.at)].filter(Boolean).join(' · '),
                buttons: [],
            };
        }
        const line = order.lines.find((one) => one.short > 0) ?? null;
        const cover = line?.cover;
        const short = line
            ? cover
                ? this.intl.t('pallet.ui.selling.name-is-units-short-po-is', {
                      name: line.name,
                      units: num(line.short),
                      po: cover.order,
                      date: f.date(cover.expected, this.intl.t('pallet.ui.selling.with-no-date')),
                  })
                : this.intl.t('pallet.ui.selling.name-is-units-short-and-nothing', { name: line.name, units: num(line.short) })
            : '';
        const moves = this.intl.t('pallet.ui.selling.units-units-are-held-at-another', { units: num(units.to_transfer) });
        const decide = line && { label: this.intl.t('pallet.ui.selling.decide-on-units', { units: num(line.short) }), run: () => selling.decide(order, line.uuid) };
        const asked = order.lines.find((one) => one.state === 'asked');
        return {
            place: () => (order.problems.length ? say(order.problems.join(' ')) : say(this.intl.t('pallet.ui.selling.finish-this-draft-nothing-is-held'))),
            allocate: () => say(this.intl.t('pallet.ui.selling.allocate-units-units-they-are-free', { units: num(step.units), name: order.warehouse?.name ?? '—' })),
            decide: () => say(step.can_pick ? this.intl.t('pallet.ui.selling.release-units-allocated-units-to-picking', { units: num(units.allocated), short }) : short, decide),
            await_stock: () => say(short || this.intl.t('pallet.ui.selling.waits-for-stock-2'), decide),
            await_customer: () =>
                say(
                    asked
                        ? this.intl.t('pallet.ui.selling.the-customer-was-asked-whether-name', { name: asked.name, date: f.when(asked.decision?.substitute?.reply_by) })
                        : this.intl.t('pallet.ui.selling.waits-for-the-customer-2'),
                    this.tab === 'lines' ? null : { label: this.intl.t('pallet.ui.selling.answer-for-them'), run: () => this.goTab('lines') }
                ),
            await_transfer: () =>
                say(this.intl.t('pallet.ui.selling.units-units-come-with-number-they', { units: num(step.units), number: step.number }), {
                    label: this.intl.t('pallet.ui.selling.open-transfer'),
                    run: this.openTransfer,
                }),
            transfer: () => say(moves, { label: this.intl.t('pallet.ui.selling.plan-transfer'), run: () => selling.transfer(order) }),
            wave: () => say(this.intl.t('pallet.ui.selling.all-units-units-are-allocated-release', { units: num(units.allocated) })),
            pick: () =>
                status === 'part_allocated'
                    ? say(this.intl.t('pallet.ui.selling.release-units-allocated-units-to-picking', { units: num(units.allocated), short }))
                    : say(this.intl.t('pallet.ui.selling.picking-picked-of-units-units-are', { picked: num(units.picked), units: num(units.outstanding) })),
            pack: () => say(this.intl.t('pallet.ui.selling.everything-is-picked-pack-it')),
            ship: () =>
                say(
                    order.delivery_method
                        ? this.intl.t('pallet.ui.selling.packed-ship-it-with-method', { method: selling.methodName(order.delivery_method) })
                        : this.intl.t('pallet.ui.selling.packed-say-how-it-is-delivered'),
                    order.delivery_method ? null : { label: this.intl.t('pallet.ui.selling.choose-delivery'), run: () => selling.edit(order) }
                ),
            settle: () => say(this.intl.t('pallet.ui.selling.its-shipment-could-not-post-some'), null, 'pk-crit'),
            track: () =>
                order.going?.fleet?.failed_at
                    ? say(this.intl.t('pallet.ui.selling.the-delivery-failed-on-when-plan', { when: f.when(order.going.fleet.failed_at) }), null, 'pk-crit')
                    : say(
                          status === 'handed'
                              ? this.intl.t('pallet.ui.selling.handed-over-the-driver-collects-it')
                              : order.going?.fleet
                                ? this.intl.t('pallet.ui.selling.fleet-ops-is-delivering-proof-of')
                                : this.intl.t('pallet.ui.selling.carrier-has-it', { carrier: order.going?.carrier ?? this.intl.t('pallet.ui.selling.the-carrier') }),
                          null,
                          'pk-ok'
                      ),
            return: () => null,
        }[step?.do]?.();
    }

    /* ── Steps and figures ──────────────────────────────────────────────── */

    get steps() {
        const name = {
            created: this.intl.t('pallet.ui.selling.created'),
            allocated: this.intl.t('pallet.ui.selling.allocated'),
            picked: this.intl.t('pallet.ui.selling.picked'),
            packed: this.intl.t('pallet.ui.selling.packed'),
            shipped: this.intl.t('pallet.ui.selling.shipped'),
            delivered: this.intl.t('pallet.ui.selling.delivered'),
        };
        return this.order.steps.map((step) => ({
            ...step,
            name: name[step.key],
            isDone: step.state === 'done',
            title: step.units !== null && step.of ? this.intl.t('pallet.ui.selling.units-of-of-units', { units: this.f.num(step.units), of: this.f.num(step.of) }) : null,
        }));
    }

    get strip() {
        const { order, f } = this;
        const { units, totals, counts, going } = order;
        const num = (value) => f.num(value);
        const cover = order.lines.find((line) => line.short > 0 && line.cover)?.cover;
        const ordered = { label: this.intl.t('pallet.ui.selling.ordered'), value: num(units.ordered), note: this.intl.t('pallet.ui.selling.count-lines', { count: counts.lines }) };
        const total = {
            label: this.intl.t('pallet.ui.selling.total'),
            value: f.money(totals.total, order.currency),
            note: totals.taxes.length
                ? this.intl.t('pallet.ui.selling.tax-incl', { tax: totals.taxes.length === 1 ? totals.taxes[0].name.split(' ')[0] : this.intl.t('pallet.ui.selling.tax-2') })
                : this.intl.t('pallet.ui.selling.no-tax'),
        };
        const held = units.allocated + units.picked + units.shipped;
        const share = units.ordered ? `${Math.min(100, Math.round((held / units.ordered) * 100))}%` : '—';
        const short = {
            label: this.intl.t('pallet.ui.selling.short'),
            value: num(units.short),
            tone: units.short ? 'pk-t-crit' : '',
            note: units.short
                ? cover
                    ? this.intl.t('pallet.ui.selling.po-due-date', { date: f.date(cover.expected, this.intl.t('pallet.ui.selling.with-no-date')) })
                    : this.intl.t('pallet.ui.selling.no-open-po')
                : this.intl.t('pallet.ui.selling.nothing-missing'),
        };
        if (this.tab === 'allocation') {
            const away = order.holds.find((hold) => hold.is_elsewhere);
            return [
                ordered,
                { label: this.intl.t('pallet.ui.selling.allocated'), value: num(units.allocated), note: this.intl.t('pallet.ui.selling.in-count-holds', { count: counts.holds }) },
                short,
                {
                    label: this.intl.t('pallet.ui.selling.needs-transfer'),
                    value: num(units.to_transfer),
                    tone: units.to_transfer ? 'pk-t-warn' : '',
                    note: units.to_transfer ? `${away?.warehouse ?? '—'} → ${order.warehouse?.name ?? '—'}` : '—',
                },
                total,
            ];
        }
        if (this.tab === 'fulfilment') {
            return [
                ordered,
                { label: this.intl.t('pallet.ui.selling.shipped'), value: num(units.shipped), note: this.intl.t('pallet.ui.selling.count-shipments', { count: counts.shipments }) },
                {
                    label: this.intl.t('pallet.ui.selling.cartons'),
                    value: num(going?.cartons),
                    note: going?.weight ? this.intl.t('pallet.ui.selling.weight-kg', { weight: num(going.weight) }) : '—',
                },
                {
                    label: this.intl.t('pallet.ui.selling.delivery-2'),
                    value: going?.delivered_at
                        ? f.date(going.delivered_at)
                        : going?.eta
                          ? this.intl.t('pallet.ui.selling.eta-time', { time: f.when(going.eta) })
                          : (this.selling.methodShort(order.delivery_method) ?? '—'),
                    note: going?.delivered_at
                        ? this.intl.t('pallet.ui.selling.delivered-2')
                        : (this.selling.methodShort(order.delivery_method) ?? this.intl.t('pallet.ui.selling.not-chosen-yet-2')),
                },
                total,
            ];
        }
        return [
            ordered,
            { label: this.intl.t('pallet.ui.selling.allocated'), value: num(units.allocated), note: share },
            { label: this.intl.t('pallet.ui.selling.picked'), value: num(units.picked), note: units.picked ? this.intl.t('pallet.ui.selling.of-units', { units: num(units.ordered) }) : '—' },
            {
                label: this.intl.t('pallet.ui.selling.shipped'),
                value: num(units.shipped),
                note: units.shipped ? this.intl.t('pallet.ui.selling.of-units', { units: num(units.ordered) }) : '—',
            },
            short,
            total,
        ];
    }
}
