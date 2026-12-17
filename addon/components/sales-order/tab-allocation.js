import PkComponent from '../../utils/pk-component';
import { openDocument } from '../../utils/pk-open';

/** What is held for an order, lot by lot, why those lots, and what is still missing. */
export default class SalesOrderTabAllocationComponent extends PkComponent {
    get doc() {
        return this.args.doc;
    }

    get order() {
        return this.doc.order;
    }

    get selling() {
        return this.doc.selling;
    }

    get canAct() {
        return this.order.can.allocate === true;
    }

    get rules() {
        return ['fefo', 'fifo', 'hand'].map((id) => ({ id, name: this.selling.ruleName(id), isOn: id === this.order.allocation_rule }));
    }

    stateOf = (hold) =>
        ({
            held: { text: this.intl.t('pallet.ui.selling.held'), tone: 'pk-info', dot: true },
            on_list: {
                text: hold.pick_list ? this.intl.t('pallet.ui.selling.on-list', { list: hold.pick_list }) : this.intl.t('pallet.ui.selling.on-a-pick-list'),
                tone: 'pk-sky',
                dot: true,
            },
            transfer_needed: { text: this.intl.t('pallet.ui.selling.transfer-needed'), tone: 'pk-warn', dot: true },
            transfer_planned: { text: this.intl.t('pallet.ui.selling.transfer-planned'), tone: 'pk-info', dot: true },
            ships_from_there: { text: this.intl.t('pallet.ui.selling.second-shipment'), tone: 'pk-info', dot: true },
        })[hold.state];

    get groups() {
        const { order, f, selling } = this;
        const known = new Set(order.lines.map((line) => line.uuid));
        const rowOf = (hold) => ({
            ...hold,
            key: hold.uuid,
            hold,
            where: hold.is_elsewhere ? hold.warehouse : (hold.location ?? hold.warehouse),
            isPlace: !hold.is_elsewhere && Boolean(hold.location),
            kind: hold.type === 'soft' ? { text: this.intl.t('pallet.ui.selling.soft'), tone: 'pk-neu' } : { text: this.intl.t('pallet.ui.selling.hard'), tone: 'pk-info' },
            says: this.stateOf(hold),
            canRelease: hold.state !== 'on_list' && this.canAct,
            canTransfer: hold.state === 'transfer_needed',
        });
        const groups = order.lines
            .filter((line) => line.ordered > 0)
            .map((line) => {
                const held = order.holds.filter((hold) => hold.line === line.uuid);
                const isAsked = line.state === 'asked';
                const waits = line.short > 0 || line.asked > 0;
                const isFree = line.free > 0 && !line.decision;
                return {
                    key: line.uuid,
                    title: [
                        line.name,
                        line.sku,
                        this.intl.t('pallet.ui.selling.units-ordered', { units: f.num(line.ordered) }),
                        this.intl.t('pallet.ui.selling.units-allocated', { units: f.num(line.allocated) }),
                        line.shipped ? this.intl.t('pallet.ui.selling.units-shipped', { units: f.num(line.shipped) }) : null,
                    ]
                        .filter(Boolean)
                        .join(' · '),
                    rows: held.map(rowOf),
                    isDone: !held.length && !waits,
                    done: line.picked ? this.intl.t('pallet.ui.selling.units-picked', { units: f.num(line.picked) }) : line.shipped ? this.intl.t('pallet.ui.selling.shipped') : '—',
                    waits: waits
                        ? {
                              units: line.short || line.asked,
                              line,
                              kind: isFree ? { text: this.intl.t('pallet.ui.selling.to-allocate'), tone: 'pk-info' } : { text: this.intl.t('pallet.ui.selling.backorder'), tone: 'pk-crit' },
                              says: isAsked
                                  ? selling.lineBadge(line)
                                  : isFree
                                    ? { text: this.intl.t('pallet.ui.selling.units-free-here', { units: f.num(line.free) }), tone: 'pk-info', dot: true }
                                    : line.cover
                                      ? { text: this.intl.t('pallet.ui.selling.waits-for-po', { po: line.cover.order }), tone: 'pk-warn', dot: true }
                                      : { text: this.intl.t('pallet.ui.selling.nothing-incoming-2'), tone: 'pk-crit', dot: true },
                              button: isAsked
                                  ? null
                                  : isFree
                                    ? this.intl.t('pallet.ui.selling.allocate')
                                    : line.decision
                                      ? this.intl.t('pallet.ui.selling.change')
                                      : this.intl.t('pallet.ui.selling.decide'),
                              run: () => (isFree ? selling.allocate(order) : selling.decide(order, line.uuid)),
                          }
                        : null,
                };
            });
        const others = order.holds.filter((hold) => !known.has(hold.line));
        return others.length ? [...groups, { key: 'others', title: this.intl.t('pallet.ui.selling.held-for-this-order-for-none'), rows: others.map(rowOf) }] : groups;
    }

    /** The reasons in words, from the lots that are held. */
    get why() {
        const { order, f } = this;
        const { allocation_rule: rule } = order;
        const says = order.lines.flatMap((line) => {
            const held = order.holds.filter((hold) => hold.line === line.uuid && !hold.is_elsewhere);
            if (!held.length) {
                return [];
            }
            const name = line.sku ?? line.name;
            const nameOf = (hold) => hold.lot ?? hold.location ?? this.intl.t('pallet.ui.selling.the-stock-without-a-lot');
            const dated = held.filter((hold) => hold.expires).sort((one, other) => one.expires.localeCompare(other.expires));
            if (rule === 'hand') {
                return [this.intl.t('pallet.ui.selling.name-the-lots-were-chosen-by', { name })];
            }
            if (rule === 'fefo' && dated.length) {
                const [first, second] = dated;
                return [
                    second
                        ? this.intl.t('pallet.ui.selling.name-lot-expires-first-date-so', {
                              name,
                              lot: nameOf(first),
                              date: f.date(first.expires),
                              units: f.num(first.units),
                              more: f.num(second.units),
                              next: nameOf(second),
                          })
                        : this.intl.t('pallet.ui.selling.name-lot-expires-first-date-and', { name, lot: nameOf(first), date: f.date(first.expires) }),
                ];
            }
            const oldest = held.filter((hold) => hold.received).sort((one, other) => one.received.localeCompare(other.received))[0];
            return [
                oldest
                    ? rule === 'fefo'
                        ? this.intl.t('pallet.ui.selling.name-has-no-expiry-so-fifo', { name, date: f.date(oldest.received) })
                        : this.intl.t('pallet.ui.selling.name-fifo-takes-the-oldest-receipt', { name, date: f.date(oldest.received) })
                    : this.intl.t('pallet.ui.selling.name-has-neither-an-expiry-nor', { name }),
            ];
        });
        return says.length ? says : [this.intl.t('pallet.ui.selling.nothing-is-held-yet-allocate-to')];
    }

    get facts() {
        const { order, f } = this;
        const units = order.holds.reduce((sum, hold) => sum + hold.units, 0);
        const soft = order.holds.filter((hold) => hold.type === 'soft' && hold.until);
        const until = soft.map((hold) => hold.until).sort()[0];
        return [
            {
                label: this.intl.t('pallet.ui.selling.held-now'),
                value: this.intl.t('pallet.ui.selling.units-units-in-count-reservations', { units: f.num(units), count: order.holds.length }),
            },
            {
                label: this.intl.t('pallet.ui.selling.type'),
                value: !order.holds.length
                    ? '—'
                    : soft.length === order.holds.length
                      ? this.intl.t('pallet.ui.selling.soft-pick-lists-do-not-use')
                      : soft.length
                        ? this.intl.t('pallet.ui.selling.hard-and-count-soft', { count: soft.length })
                        : this.intl.t('pallet.ui.selling.hard-only-this-order-can-pick'),
            },
            {
                label: this.intl.t('pallet.ui.selling.expires'),
                value: until ? this.intl.t('pallet.ui.selling.the-soft-ones-on-date', { date: f.when(until) }) : this.intl.t('pallet.ui.selling.never-an-order-keeps-its-stock'),
            },
            { label: this.intl.t('pallet.ui.selling.released-by'), value: this.intl.t('pallet.ui.selling.shipping-cancelling-or-anyone-with-permission') },
            { label: this.intl.t('pallet.ui.selling.ledger'), value: this.intl.t('pallet.ui.selling.count-movements-holds-do-not-change', { count: order.ledger.length }) },
        ];
    }

    get onHand() {
        const { order, f } = this;
        const bins = order.holds.filter((hold) => !hold.is_elsewhere).slice(0, 3);
        return bins.length
            ? bins
                  .map((hold) =>
                      this.intl.t('pallet.ui.selling.place-has-units-on-hand-held', { place: hold.location ?? hold.warehouse, units: f.num(hold.on_hand), held: f.num(hold.units) })
                  )
                  .join(' · ')
            : null;
    }

    pickRule = (event) => this.selling.allocate(this.order, { rule: event.target.value, again: true });
    again = () => this.selling.allocate(this.order, { again: true });
    release = (hold) => this.selling.release(this.order, [hold]);
    transfer = () => this.selling.transfer(this.order);
    open = (hold) => openDocument(this, { kind: 'reservation', id: hold.public_id });
}
