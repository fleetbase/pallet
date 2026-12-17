import { createReturn, createWave, openDocument, shipOrder } from './pk-open';

/** An order as the flows of picking, packing and shipping take it. */
const about = ({ uuid, public_id: id, number }) => ({ uuid, id, number });

/** What can still be picked, so it can be allocated, held or cancelled. */
const OPEN = ['to_allocate', 'backordered', 'part_allocated', 'ready', 'picking', 'to_pack', 'packed'];

/**
 * Sales orders as the lists, the sheets and the document speak of them: how a status, a next step and a decision are
 * worded, and what each action opens. Made with the component it works for: `selling = new Selling(this)`.
 *
 * An `order` is what the list's rows and the document hold: `uuid`, `public_id`, `number`, `status`, `next`…
 */
export default class Selling {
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

    /* ── Wording ────────────────────────────────────────────────────────── */

    statusName = (status, short) =>
        ({
            draft: this.intl.t('pallet.ui.selling.draft'),
            to_allocate: this.intl.t('pallet.ui.selling.to-allocate'),
            backordered: short ? this.intl.t('pallet.ui.selling.backordered-units', { units: this.f.num(short) }) : this.intl.t('pallet.ui.selling.backordered'),
            part_allocated: this.intl.t('pallet.ui.selling.part-allocated'),
            ready: this.intl.t('pallet.ui.selling.ready-to-pick'),
            picking: this.intl.t('pallet.ui.selling.picking'),
            to_pack: this.intl.t('pallet.ui.selling.to-pack'),
            packed: this.intl.t('pallet.ui.selling.packed'),
            handed: this.intl.t('pallet.ui.selling.waits-for-the-driver'),
            stuck: this.intl.t('pallet.ui.selling.could-not-post'),
            shipped: this.intl.t('pallet.ui.selling.shipped'),
            out_for_delivery: this.intl.t('pallet.ui.selling.out-for-delivery'),
            delivered: this.intl.t('pallet.ui.selling.delivered'),
            on_hold: this.intl.t('pallet.ui.selling.on-hold'),
            cancelled: this.intl.t('pallet.ui.selling.cancelled'),
        })[status] ?? this.f.label(status);

    statusTone = (status) =>
        ({
            to_allocate: 'pk-info',
            backordered: 'pk-crit',
            part_allocated: 'pk-warn',
            ready: 'pk-vio',
            picking: 'pk-sky',
            to_pack: 'pk-sky',
            packed: 'pk-ok',
            handed: 'pk-ok',
            stuck: 'pk-crit',
            shipped: 'pk-ok',
            out_for_delivery: 'pk-ok',
            on_hold: 'pk-warn',
        })[status] ?? 'pk-neu';

    badge = (order) => ({ text: this.statusName(order.status, order.status === 'backordered' ? (order.short ?? order.units?.short) : null), tone: this.statusTone(order.status), dot: true });

    methodName = (method) =>
        ({ own_fleet: this.intl.t('pallet.ui.selling.own-fleet-fleet-ops'), carrier: this.intl.t('pallet.ui.selling.carrier'), pickup: this.intl.t('pallet.ui.selling.customer-picks-up') })[
            method
        ] ?? null;
    methodShort = (method) =>
        ({ own_fleet: this.intl.t('pallet.ui.selling.own-fleet'), carrier: this.intl.t('pallet.ui.selling.carrier'), pickup: this.intl.t('pallet.ui.selling.pick-up') })[method] ?? null;
    priorityName = (priority) =>
        ({
            low: this.intl.t('pallet.ui.selling.low'),
            normal: this.intl.t('pallet.ui.selling.normal'),
            high: this.intl.t('pallet.ui.selling.high'),
            urgent: this.intl.t('pallet.ui.selling.urgent'),
        })[priority] ?? this.f.label(priority);
    ruleName = (rule) =>
        ({ fefo: this.intl.t('pallet.ui.selling.fefo-then-fifo'), fifo: this.intl.t('pallet.ui.selling.fifo'), hand: this.intl.t('pallet.ui.selling.by-hand') })[rule] ?? this.f.label(rule);
    shortRuleName = (rule) =>
        ({ backorder: this.intl.t('pallet.ui.selling.backorder'), ask: this.intl.t('pallet.ui.selling.ask-me'), cancel: this.intl.t('pallet.ui.selling.cancel') })[rule] ??
        this.f.label(rule);

    /** What was decided about a short line: the badge of the Backordered list and of the line. */
    decisionBadge = (decision) => {
        if (!decision) {
            return { text: this.intl.t('pallet.ui.selling.undecided'), tone: 'pk-crit', dot: true };
        }
        const asked = decision.substitute?.status === 'asked';
        return {
            partial: { text: this.intl.t('pallet.ui.selling.ship-partial'), tone: 'pk-ok', dot: true },
            complete: { text: this.intl.t('pallet.ui.selling.wait-for-po'), tone: 'pk-info', dot: true },
            substitute: { text: asked ? this.intl.t('pallet.ui.selling.substitute-offered') : this.intl.t('pallet.ui.selling.substituted'), tone: asked ? 'pk-warn' : 'pk-ok', dot: true },
            transfer: { text: this.intl.t('pallet.ui.selling.transfer-in'), tone: 'pk-info', dot: true },
            second: { text: this.intl.t('pallet.ui.selling.second-shipment'), tone: 'pk-info', dot: true },
        }[decision.kind];
    };

    lineBadge = (line) => {
        const named = {
            draft: [this.intl.t('pallet.ui.selling.draft'), 'pk-neu'],
            shipped: [this.intl.t('pallet.ui.selling.shipped'), 'pk-ok'],
            cancelled: [this.intl.t('pallet.ui.selling.cancelled'), 'pk-neu'],
            asked: [this.intl.t('pallet.ui.selling.substitute-asked'), 'pk-warn'],
            picked: [this.intl.t('pallet.ui.selling.picked'), 'pk-ok'],
            allocated: [this.intl.t('pallet.ui.selling.allocated'), 'pk-info'],
            in_transfer: [this.intl.t('pallet.ui.selling.on-its-way'), 'pk-info'],
            part: [this.intl.t('pallet.ui.selling.part-allocated'), 'pk-warn'],
            short: [this.intl.t('pallet.ui.selling.short'), 'pk-crit'],
            to_allocate: [this.intl.t('pallet.ui.selling.to-allocate'), 'pk-info'],
        }[line.state];
        return { text: named[0], tone: named[1], dot: true };
    };

    /** "12 Kaki Bukit Rd 1, #03-08, 415934" */
    addressText = (address) => (address ? [address.line || address.name, address.line2, address.city, address.postcode].filter(Boolean).join(', ') : '');
    contactText = (contact) => (contact ? [contact.name, contact.phone || contact.email].filter(Boolean).join(' · ') : '');

    /* ── The next step ──────────────────────────────────────────────────── */

    /** A wave of just these orders. */
    wave = (orders, options) => createWave(this.flow, { orders: [orders].flat().map((order) => order.uuid), warehouse: this.#houseOf([orders].flat()[0]) }, options);
    pick = (order) => this.open(order, 'fulfilment');
    pack = (order) => this.host.openRoute('operations.pack', order.public_id);
    ship = (order) => shipOrder(this.flow, { order: about(order) });
    takeBack = (order) => createReturn(this.flow, { order: about(order) });

    /** A list's row names its warehouse; the document holds it whole. */
    #houseOf = ({ warehouse }) => (warehouse?.uuid ? { uuid: warehouse.uuid, name: warehouse.name } : null);

    /**
     * The one action that moves an order on, as a button: `{ label, isPrimary, isCrit, run(order) }`, or `{ text }` when it
     * waits for somebody else. Null when there is nothing to do.
     */
    nextStep = (order) => {
        const { next = {} } = order;
        return (
            {
                place: () => ({ label: this.intl.t('pallet.ui.selling.finish'), run: this.edit }),
                resume: () => ({ label: this.intl.t('pallet.ui.selling.resume'), run: this.resume }),
                release_hold: () => ({ label: this.intl.t('pallet.ui.selling.release-hold'), run: this.releaseStale }),
                allocate: () => ({ label: this.intl.t('pallet.ui.selling.allocate'), isPrimary: true, run: this.allocate }),
                decide: () => ({ label: this.intl.t('pallet.ui.selling.decide'), isCrit: true, run: (one) => this.decide(one, one.next.item) }),
                await_customer: () => ({ label: this.intl.t('pallet.ui.selling.answer'), run: (one) => this.open(one, 'lines') }),
                await_stock: () => ({ text: next.eta ? this.intl.t('pallet.ui.selling.waits-for-date', { date: this.f.date(next.eta) }) : this.intl.t('pallet.ui.selling.waits-for-stock') }),
                await_transfer: () => ({ label: this.intl.t('pallet.ui.selling.open-transfer'), run: () => openDocument(this.host, { kind: 'transfer', id: next.id }) }),
                transfer: () => ({ label: this.intl.t('pallet.ui.selling.plan-transfer'), run: this.transfer }),
                wave: () => ({ label: this.intl.t('pallet.ui.selling.add-to-wave'), run: this.wave }),
                pick: () => ({ label: this.intl.t('pallet.ui.selling.pick'), run: order.status === 'picking' ? this.pick : this.wave }),
                pack: () => ({ label: this.intl.t('pallet.ui.selling.pack'), run: this.pack }),
                ship: () =>
                    order.delivery || order.delivery_method
                        ? { label: this.intl.t('pallet.ui.selling.ship'), isPrimary: true, run: this.ship }
                        : { label: this.intl.t('pallet.ui.selling.choose-delivery'), run: this.edit },
                settle: () => ({ label: this.intl.t('pallet.ui.selling.see-what-is-missing'), isPrimary: true, run: (one) => this.open(one, 'fulfilment') }),
                track: () => ({
                    label: order.going?.fleet?.failed_at ? this.intl.t('pallet.ui.selling.reschedule') : this.intl.t('pallet.ui.selling.track'),
                    run: (one) => this.open(one, 'fulfilment'),
                }),
                return: () => ({ label: this.intl.t('pallet.ui.selling.return'), run: this.takeBack }),
            }[next.do]?.() ?? null
        );
    };

    isOpen = (order) => OPEN.includes(order.status);

    /* ── What each action opens ─────────────────────────────────────────── */

    sheet = (name, args, options) => this.flow.sheet(`sales-order/${name}`, args, { width: 1000, ...options });
    dialog = (name, args, options) => this.flow.dialog(`sales-order/${name}`, args, { width: 600, ...options });

    open = (order, tab) => this.host.openRoute('orders.sales-orders.details', order.public_id, ...(tab ? [{ queryParams: { tab } }] : []));

    create = (args = {}, options) => this.sheet('create', args, { width: 1080, label: this.intl.t('pallet.ui.selling.new-sales-order'), ...options });

    /** A draft is finished in the sheet that made it; a placed order is edited in one that says what a save changes. */
    edit = (order) =>
        ['draft'].includes(order.raw_status ?? order.status)
            ? this.create({ order }, { label: this.intl.t('pallet.ui.selling.edit-number', { number: order.number }) })
            : this.sheet('edit', { order }, { width: 1000, label: this.intl.t('pallet.ui.selling.edit-number', { number: order.number }) });

    allocate = (order, options) => this.sheet('allocate', { order, ...options }, { width: 1000, label: this.intl.t('pallet.ui.selling.allocate-number', { number: order.number }) });
    decide = (order, item) => this.sheet('decide', { order, item }, { width: 820, label: this.intl.t('pallet.ui.selling.decide-on-a-short-line') });
    reserve = (order) => this.sheet('reserve', { order }, { width: 780, label: this.intl.t('pallet.ui.selling.reserve-stock-for-number', { number: order.number }) });
    cancel = (order, options) => this.sheet('cancel', { order, ...options }, { width: 1000, label: this.intl.t('pallet.ui.selling.cancel-number', { number: order.number }) });
    putOnHold = (order) => this.dialog('put-on-hold', { order }, { width: 480, label: this.intl.t('pallet.ui.selling.put-number-on-hold', { number: order.number }) });

    /** Posts one action of an order, tells whoever shows orders, and says what came of it. */
    run = async (order, path, data, done, action) => {
        try {
            const answer = await this.api.post(`sales-orders/${order.uuid}/${path}`, data ?? {});
            this.changed();
            done && this.flow.toast({ text: typeof done === 'function' ? done(answer) : done, action });
            return answer;
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
            return null;
        }
    };

    changed = () => this.api.changed('sales-orders', 'stock', 'reservations');

    viewHolds = (order) => ({ label: this.intl.t('pallet.ui.selling.view-holds'), fn: () => this.open(order, 'allocation') });

    resume = (order) => this.run(order, 'resume', {}, this.intl.t('pallet.ui.selling.number-goes-on', { number: order.number }));

    releaseStale = async (order) => {
        const held = order.stale_hold;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.selling.release-the-hold-on-number', { number: order.number }),
            body: this.intl.t('pallet.ui.selling.units-units-still-held-by-hold', { units: held.units, hold: held.number }),
            accept: this.intl.t('pallet.ui.selling.release-hold'),
            icon: 'lock',
        });
        return (
            isSure &&
            this.run(order, 'release', { holds: held.holds, reason: 'Left over after the order shipped' }, (answer) =>
                this.intl.t('pallet.ui.selling.units-units-released', { units: answer.units })
            )
        );
    };

    /** Lets holds go: the ones given, or every one nobody picks yet. */
    release = async (order, holds) => {
        const units = holds.reduce((sum, hold) => sum + hold.units, 0);
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.selling.release-units-units', { units }),
            body: this.intl.t('pallet.ui.selling.other-orders-can-take-them-at', { number: order.number }),
            accept: this.intl.t('pallet.ui.selling.release'),
            icon: 'lock',
        });
        return isSure && this.run(order, 'release', { holds: holds.map((hold) => hold.uuid) }, (answer) => this.intl.t('pallet.ui.selling.units-units-released', { units: answer.units }));
    };

    transfer = async (order) => {
        const units = order.units?.to_transfer ?? order.next?.units;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.selling.plan-the-transfer'),
            body: this.intl.t('pallet.ui.selling.units-units-held-elsewhere-for-number', {
                units,
                number: order.number,
                warehouse: order.warehouse?.name ?? '—',
            }),
            accept: this.intl.t('pallet.ui.selling.plan-transfer'),
            icon: 'truck',
        });
        if (!isSure) {
            return null;
        }
        const answer = await this.run(order, 'transfer', {}, null);
        if (answer) {
            this.api.changed('transfers');
            const [first] = answer.transfers;
            this.flow.toast({
                text: this.intl.t('pallet.ui.selling.count-transfers-are-planned', { count: answer.transfers.length, number: first?.number }),
                action: first && { label: this.intl.t('pallet.ui.selling.open'), fn: () => openDocument(this.host, { kind: 'transfer', id: first.id ?? first.public_id }) },
            });
        }
        return answer;
    };

    answerSubstitute = (order, line, answer) =>
        this.run(
            order,
            'substitute',
            { item: line.uuid, answer },
            answer === 'approve'
                ? this.intl.t('pallet.ui.selling.substitute-approved-its-units-are-held')
                : answer === 'decline'
                  ? this.intl.t('pallet.ui.selling.declined-the-line-waits-for-stock')
                  : this.intl.t('pallet.ui.selling.substitute-withdrawn')
        );

    duplicate = async (order) => {
        const copy = await this.run(order, 'duplicate', {}, null);
        if (copy) {
            this.flow.toast(this.intl.t('pallet.ui.selling.number-made-from-from', { number: copy.number, from: order.number }));
            this.open(copy);
        }
    };

    pdf = async (orders) => {
        try {
            await this.api.download('sales-orders/pdf', { ids: orders.map((order) => order.uuid) }, { method: 'POST', fileName: 'sales-orders.pdf' });
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
        }
    };

    discard = async (order) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.selling.delete-number', { number: order.number }),
            body: this.intl.t('pallet.ui.selling.the-draft-its-lines-and-what'),
            accept: this.intl.t('pallet.ui.selling.delete-draft'),
            danger: true,
        });
        if (!isSure) {
            return false;
        }
        try {
            await this.api.delete(`sales-orders/${order.uuid}/draft`);
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
            return false;
        }
        this.changed();
        this.flow.toast(this.intl.t('pallet.ui.selling.number-deleted', { number: order.number }));
        return true;
    };
}

/** What a line comes to after its discount, in whole minor units. */
export const netOf = (line) => Math.round((Number(line.quantity) || 0) * (Number(line.unit_price) || 0) * (1 - (Number(line.discount) || 0) / 100));

/** What lines and shipping add up to, the way the server adds them: shipping is taxed like most of the order. */
export function totalsOf(lines, shipping = 0) {
    const taxes = new Map();
    let gross = 0;
    let net = 0;
    let units = 0;
    lines.forEach((line) => {
        const kept = netOf(line);
        gross += Math.round((Number(line.quantity) || 0) * (Number(line.unit_price) || 0));
        net += kept;
        units += Number(line.quantity) || 0;
        const rate = Number(line.tax_rate) || 0;
        if (rate > 0) {
            const name = line.tax_name || `Tax ${rate}%`;
            taxes.set(name, { name, rate, base: (taxes.get(name)?.base ?? 0) + kept });
        }
    });
    const list = [...taxes.values()];
    const carried = Math.round(Number(shipping) || 0);
    if (carried > 0 && list.length) {
        list.reduce((most, tax) => (tax.base > most.base ? tax : most)).base += carried;
    }
    const charged = list.map((tax) => ({ ...tax, amount: Math.round((tax.base * tax.rate) / 100) }));
    const tax = charged.reduce((sum, one) => sum + one.amount, 0);
    return { units, subtotal: gross, discounts: gross - net, net, shipping: carried, taxes: charged, tax, total: net + carried + tax };
}
