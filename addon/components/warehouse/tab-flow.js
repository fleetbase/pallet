import PkComponent, { tracked } from '../../utils/pk-component';
import { createPurchaseOrder, transfer } from '../../utils/pk-open';

/** What is due in, what is being picked and what leaves: the day along its hours, then every open order behind it. */
export default class WarehouseTabFlowComponent extends PkComponent {
    @tracked body = null;
    @tracked range = 'open';
    @tracked dock = null;
    @tracked showsClosed = false;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'purchase-orders', 'sales-orders', 'transfers', 'picks', 'docks'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    load = () => this.read('body', () => this.api.get(`warehouses/${this.doc.id}/flow`, { range: this.range, dock: this.dock }));

    setRange = (range) => {
        this.range = range;
        this.load();
    };

    setDock = (dock) => {
        this.dock = dock;
        this.load();
    };

    get ranges() {
        return [
            { id: 'open', label: this.intl.t('pallet.ui.warehousedoc.open') },
            { id: 'today', label: this.intl.t('pallet.ui.warehousedoc.today') },
            { id: 'week', label: this.intl.t('pallet.ui.warehousedoc.next-7-days') },
            { id: 'past', label: this.intl.t('pallet.ui.warehousedoc.last-90-days') },
        ];
    }

    get dockName() {
        return this.body.docks.find((dock) => dock.uuid === this.dock)?.dock_number ?? this.intl.t('pallet.ui.warehousedoc.dock');
    }

    /* ── The day ────────────────────────────────────────────────────────── */

    /** Open work with no hour to draw it at is named in its lane instead. */
    unplanned(rows, many) {
        const left = rows.filter((row) => row.is_open && !row.appointment);
        return left.length === 1
            ? this.intl.t('pallet.ui.warehousedoc.number-no-dock-time', { number: left[0].number })
            : left.length
              ? this.intl.t('pallet.ui.warehousedoc.what-no-dock-time', { what: many(left.length) })
              : null;
    }

    get lanes() {
        const { strip, purchases, coming, sales, going, picking, now } = this.body;
        const slots = (way) =>
            strip
                .filter((slot) => slot.direction === way)
                .map((slot) => ({
                    id: slot.id,
                    label: [slot.label ?? this.intl.t('pallet.ui.warehousedoc.booked'), slot.dock].filter(Boolean).join(' · '),
                    from: slot.from,
                    to: slot.to,
                    icon: slot.status === 'done' ? 'check' : 'truck',
                    tone: slot.status === 'done' ? 'pk-ok' : slot.status === 'arrived' ? 'pk-info' : 'pk-neu',
                    run: () => this.doc.goTab('docks'),
                }));
        const today = picking.filter((list) => list.is_open && list.started && new Date(now) - new Date(list.started) < 86400000);
        const waiting = picking.filter((list) => list.is_open && !today.includes(list));
        return [
            {
                id: 'in',
                label: this.intl.t('pallet.ui.warehousedoc.in'),
                items: slots('inbound'),
                note: this.unplanned([...purchases, ...coming], (count) => this.intl.t('pallet.ui.warehousedoc.count-orders-2', { count })),
            },
            {
                id: 'out',
                label: this.intl.t('pallet.ui.warehousedoc.out'),
                items: slots('outbound'),
                note: this.unplanned([...sales, ...going], (count) => this.intl.t('pallet.ui.warehousedoc.count-orders-2', { count })),
            },
            {
                id: 'picking',
                label: this.intl.t('pallet.ui.warehousedoc.picking'),
                items: today.map((list) => ({
                    id: list.uuid,
                    label: list.number,
                    from: list.started,
                    to: now,
                    icon: 'list',
                    tone: 'pk-info',
                    run: () => this.doc.follow({ kind: 'pick-list', id: list.public_id }),
                })),
                note: waiting.length === 1 ? waiting[0].number : waiting.length ? this.intl.t('pallet.ui.warehousedoc.count-pick-lists', { count: waiting.length }) : null,
            },
        ];
    }

    /* ── Orders ─────────────────────────────────────────────────────────── */

    open = (kind, row) => this.doc.follow({ kind, id: row.public_id });

    expected = (row) => (row.appointment ? this.f.when(row.appointment.at) : this.f.date(row.expected ?? row.promised));
    isLate = (row) => Boolean(row.is_open && (row.expected ?? row.promised) && new Date(row.expected ?? row.promised) < new Date(this.body.now));

    allocation = (row) =>
        ({
            none: { text: this.intl.t('pallet.ui.warehousedoc.not-allocated') },
            partly_allocated: { text: this.intl.t('pallet.ui.warehousedoc.held-of-ordered-held', { held: row.held, ordered: row.ordered }), tone: 'pk-warn' },
            allocated: { text: this.intl.t('pallet.ui.warehousedoc.allocated'), tone: 'pk-ok' },
            partly_shipped: { text: this.intl.t('pallet.ui.warehousedoc.partly-shipped'), tone: 'pk-warn' },
            shipped: { text: this.intl.t('pallet.ui.warehousedoc.shipped'), tone: 'pk-ok' },
        })[row.allocation];

    get openPurchases() {
        return this.body.purchases.filter((row) => row.is_open).length;
    }

    get stale() {
        return this.body.picking
            .filter((list) => list.is_open && (list.stale_days > 0 || !list.assigned))
            .map((list) => ({
                ...list,
                note:
                    list.stale_days > 0
                        ? list.assigned
                            ? this.intl.t('pallet.ui.warehousedoc.number-has-been-in-progress-for', { number: list.number, days: list.stale_days })
                            : this.intl.t('pallet.ui.warehousedoc.number-has-been-in-progress-for-2', { number: list.number, days: list.stale_days })
                        : this.intl.t('pallet.ui.warehousedoc.number-has-nobody-assigned', { number: list.number }),
                mayAssign: ['pending', 'assigned'].includes(list.status),
            }));
    }

    isShort = (row) => row.status === 'completed' && row.received < row.quantity;

    newOrder = () => createPurchaseOrder(this.flow, { warehouse: this.doc.ref });
    newTransfer = () => transfer(this.flow, { from: this.doc.ref });
    book = (subject, direction, kind) =>
        this.flow.sheet(
            'warehouse/appointment',
            { warehouse: this.doc.ref, direction, subject: { uuid: subject.uuid, type: kind, name: subject.number, party: subject.supplier ?? subject.customer ?? subject.other } },
            { width: 560, label: this.intl.t('pallet.ui.warehousedoc.book-appointment') }
        );
    assign = (list) => this.flow.dialog('warehouse/assign', { list }, { width: 440, label: this.intl.t('pallet.ui.warehousedoc.assign') });

    cancel = async (list) => {
        if (
            !(await this.flow.confirm({
                title: this.intl.t('pallet.ui.warehousedoc.cancel-number', { number: list.number }),
                body: this.intl.t('pallet.ui.warehousedoc.what-it-holds-goes-back-to'),
                accept: this.intl.t('pallet.ui.warehousedoc.cancel-the-pick-list'),
                cancel: this.intl.t('pallet.ui.warehousedoc.keep-it'),
                danger: true,
                icon: 'ban',
            }))
        ) {
            return;
        }
        if (await this.act('cancel', () => this.api.post(`pick-lists/${list.public_id}/cancel`))) {
            this.api.changed('picks', 'stock', 'warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.number-cancelled', { number: list.number }));
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    all = (route) => this.openRoute(route);
}
