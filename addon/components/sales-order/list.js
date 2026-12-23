import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import Selling from '../../utils/selling';
import { createPurchaseOrder } from '../../utils/pk-open';

const CHANNELS = [
    { key: 'manual', label: 'Manual', icon: 'pencil' },
    { key: 'api', label: 'API', icon: 'code' },
];

/**
 * Every sales order, in views by what it waits for, with the next step of each as a button. The Backordered view is of
 * lines, not orders: one row for each that is short, with what was decided about it.
 *
 * Other extensions add channels, views, filters, columns and bulk actions (see `pallet-extensions`).
 */
export default class SalesOrderListComponent extends PkListBase {
    key = 'sales-orders';
    endpoint = 'sales-orders/table';
    topics = ['sales-orders', 'stock'];
    defaultSort = '-created';

    /** The chips in the bar are the filters, so the kit's own filter button stays away. */
    hasOwnFilters = true;

    /** Whether `rows` holds short lines; it follows the rows, not the tab, so a row is never read as the other kind. */
    @tracked isLines = false;
    @tracked summary = null;

    selling = new Selling(this);

    #read = this.load;

    load = () => {
        this.endpoint = this.view === 'backordered' ? 'sales-orders/short-lines' : 'sales-orders/table';
        return this.#read();
    };

    rowsOf(body) {
        this.isLines = Boolean(body.summary);
        this.summary = body.summary ?? null;
        return body.data;
    }

    async loadCounts() {
        this.read('counts', () => this.api.get('sales-orders/table/counts', { ...this.scope, view: undefined }));
    }

    t = (key, options) => this.intl.t(key, options);
    added = (key, ...args) => this.extensions.collect('sales-order', key, ...args);

    get tabs() {
        const tab = (id, label, count = this.counts[id]) => ({ id, label, count });
        return [
            tab('all', this.intl.t('pallet.ui.selling.all')),
            tab('to_allocate', this.intl.t('pallet.ui.selling.to-allocate')),
            tab('backordered', this.intl.t('pallet.ui.selling.backordered'), this.counts.short_lines),
            tab('ready', this.intl.t('pallet.ui.selling.ready-to-pick')),
            tab('picking', this.intl.t('pallet.ui.selling.picking')),
            tab('to_pack', this.intl.t('pallet.ui.selling.to-pack')),
            tab('packed', this.intl.t('pallet.ui.selling.packed')),
            tab('shipped', this.intl.t('pallet.ui.selling.shipped')),
            tab('cancelled', this.intl.t('pallet.ui.selling.cancelled')),
            ...this.added('views', this.counts, this.t),
        ];
    }

    /* ── Columns ────────────────────────────────────────────────────────── */

    get columns() {
        return this.isLines ? this.lineColumns : [...this.orderColumns, ...this.added('columns', this.t)];
    }

    get orderColumns() {
        const { f, selling, view } = this;
        const muted = (text) => ({ text, muted: true });
        const is = (...views) => views.includes(view);
        const column = (id, label, cell, more = {}) => ({ id, label, cell, ...more });
        const number = column('number', this.intl.t('pallet.ui.selling.order'), (row) => ({ text: row.number, mono: true, strong: true }), { sort: 'number' });
        const channel = column('channel', this.intl.t('pallet.ui.selling.channel'), (row) => ({ icon: row.channel.icon, text: row.channel.label }), { sort: 'channel' });
        const customer = column(
            'customer',
            this.intl.t('pallet.ui.selling.customer-2'),
            (row) => (row.customer ? { text: row.customer.name, title: row.customer.name, class: 'pk-so-name' } : muted(this.intl.t('pallet.ui.selling.no-customer'))),
            {
                sort: 'customer',
            }
        );
        const from = column('warehouse', this.intl.t('pallet.ui.selling.ship-from-2'), (row) => ({ text: row.warehouse?.name ?? '—', title: row.warehouse?.name, class: 'pk-so-name' }), {
            sort: 'warehouse',
        });
        const shipBy = column(
            'ship_by',
            this.intl.t('pallet.ui.selling.ship-by-2'),
            (row) => ({ text: f.date(row.ship_by), muted: !row.ship_by, strong: row.is_late, class: row.is_late ? 'pk-t-crit' : '' }),
            { sort: 'ship_by' }
        );
        const status = column('status', this.intl.t('pallet.ui.selling.status'), (row) => selling.badge(row), { help: 'sales-order/legend' });
        const units = column('units', this.intl.t('pallet.ui.selling.units'), (row) => ({ text: f.num(row.units) }), { align: 'r', sort: 'units' });

        if (is('to_allocate')) {
            return [
                number,
                channel,
                customer,
                units,
                column('free_now', this.intl.t('pallet.ui.selling.free-now'), (row) => ({ text: f.num(row.free_now) }), { align: 'r' }),
                column('covered', this.intl.t('pallet.ui.selling.covered'), (row) =>
                    row.free_now >= row.need
                        ? { text: this.intl.t('pallet.ui.selling.full'), tone: 'pk-ok' }
                        : { text: this.intl.t('pallet.ui.selling.free-of-need', { free: f.num(row.free_now), need: f.num(row.need) }), tone: 'pk-warn' }
                ),
                column('rule', this.intl.t('pallet.ui.selling.rule'), (row) => ({ text: selling.ruleName(row.rule) })),
                shipBy,
                status,
            ];
        }
        if (is('packed')) {
            return [
                number,
                { ...channel, hidden: true },
                customer,
                from,
                column('cartons', this.intl.t('pallet.ui.selling.cartons'), (row) => ({ text: f.num(row.going?.cartons, '—') }), { align: 'r' }),
                column('weight', this.intl.t('pallet.ui.selling.weight'), (row) => ({ text: this.weight(row.going?.weight), muted: !row.going?.weight }), { align: 'r' }),
                column('delivery', this.intl.t('pallet.ui.selling.delivery-2'), (row) =>
                    row.delivery ? { text: selling.methodShort(row.delivery) } : muted(this.intl.t('pallet.ui.selling.not-chosen'))
                ),
                column('service', this.intl.t('pallet.ui.selling.service'), (row) => ({
                    text: [row.going?.carrier, row.going?.service].filter(Boolean).join(' · ') || '—',
                    muted: !row.going?.service && !row.going?.carrier,
                })),
                column('packed', this.intl.t('pallet.ui.selling.packed'), (row) => ({ text: f.when(row.going?.packed_at) })),
                column('packed_by', this.intl.t('pallet.ui.selling.packed-by'), (row) => ({ text: row.going?.packed_by ?? '—', muted: !row.going?.packed_by })),
                { ...shipBy, hidden: true },
                { ...status, hidden: true },
            ];
        }
        if (is('shipped')) {
            return [
                number,
                { ...channel, hidden: true },
                customer,
                column('shipped', this.intl.t('pallet.ui.selling.shipped'), (row) => ({ text: f.date(row.going?.posted_at ?? row.shipped_at) }), { sort: 'shipped' }),
                column('carrier', this.intl.t('pallet.ui.selling.carrier'), (row) => ({
                    text: row.going?.shipment?.method === 'own_fleet' ? this.intl.t('pallet.ui.selling.own-fleet') : (row.going?.carrier ?? '—'),
                    muted: !row.going?.shipment,
                })),
                column('tracking', this.intl.t('pallet.ui.selling.tracking'), (row) => ({
                    text: row.going?.tracking ?? '—',
                    mono: Boolean(row.going?.tracking),
                    muted: !row.going?.tracking,
                })),
                column('delivery_state', this.intl.t('pallet.ui.selling.delivery-2'), (row) => this.deliveryOf(row)),
                column('eta', this.intl.t('pallet.ui.selling.eta'), (row) => ({
                    text: row.going?.delivered_at ? f.date(row.going.delivered_at) : f.when(row.going?.eta),
                    muted: !row.going?.eta && !row.going?.delivered_at,
                })),
                column('proof', this.intl.t('pallet.ui.selling.proof'), (row) => ({ text: row.going?.proof ? f.label(row.going.proof) : '—', muted: !row.going?.proof })),
            ];
        }
        return [
            number,
            channel,
            customer,
            from,
            column('lines', this.intl.t('pallet.ui.selling.lines'), (row) => ({ text: f.num(row.lines) }), { align: 'r', sort: 'lines' }),
            units,
            column('total', this.intl.t('pallet.ui.selling.value'), (row) => ({ text: f.money(row.total, row.currency) }), { align: 'r', sort: 'total' }),
            shipBy,
            status,
            column('priority', this.intl.t('pallet.ui.selling.priority-2'), (row) => ({ text: selling.priorityName(row.priority) }), { hidden: true }),
            column('created', this.intl.t('pallet.ui.selling.created'), (row) => ({ text: f.date(row.created_at) }), { hidden: true, sort: 'created' }),
        ];
    }

    get lineColumns() {
        const { f, selling } = this;
        const number = (id, label, key, more = {}) => ({ id, label, align: 'r', cell: (row) => ({ text: f.num(row[key]), ...more }) });
        return [
            { id: 'number', label: this.intl.t('pallet.ui.selling.order'), cell: (row) => ({ text: row.order.number, mono: true, strong: true }) },
            {
                id: 'customer',
                label: this.intl.t('pallet.ui.selling.customer-2'),
                cell: (row) => ({ text: row.customer?.name ?? this.intl.t('pallet.ui.selling.no-customer'), title: row.customer?.name, muted: !row.customer, class: 'pk-so-name' }),
            },
            { id: 'product', label: this.intl.t('pallet.ui.selling.product'), cell: (row) => ({ text: row.product.name, title: row.product.name, class: 'pk-so-name' }) },
            { id: 'sku', label: this.intl.t('pallet.ui.selling.sku'), cell: (row) => ({ text: row.sku ?? '—', mono: true }) },
            number('ordered', this.intl.t('pallet.ui.selling.ordered'), 'ordered'),
            number('allocated', this.intl.t('pallet.ui.selling.allocated'), 'allocated'),
            number('short', this.intl.t('pallet.ui.selling.short'), 'short', { strong: true, class: 'pk-t-crit' }),
            {
                id: 'cover',
                label: this.intl.t('pallet.ui.selling.covered-by'),
                cell: (row) => (row.cover ? { text: row.cover.order, mono: true } : { text: this.intl.t('pallet.ui.selling.nothing-incoming-2'), muted: true }),
            },
            { id: 'eta', label: this.intl.t('pallet.ui.selling.eta'), cell: (row) => ({ text: f.date(row.eta), muted: !row.eta }) },
            { id: 'decision', label: this.intl.t('pallet.ui.selling.decision'), cell: (row) => selling.decisionBadge(row.decision) },
        ];
    }

    weight = (kilos) => (kilos ? this.intl.t('pallet.ui.selling.weight-kg', { weight: this.f.num(kilos) }) : '—');

    deliveryOf({ going, status }) {
        if (going?.fleet?.failed_at) {
            return { text: this.intl.t('pallet.ui.selling.failed-attempt'), tone: 'pk-crit', dot: true };
        }
        if (status === 'delivered' || going?.delivered_at) {
            return { text: this.intl.t('pallet.ui.selling.delivered'), tone: 'pk-neu', dot: true };
        }
        if (!going?.shipment) {
            return { text: this.intl.t('pallet.ui.selling.not-tracked'), muted: true };
        }
        return status === 'out_for_delivery'
            ? { text: this.intl.t('pallet.ui.selling.out-for-delivery'), tone: 'pk-ok', dot: true }
            : { text: this.intl.t('pallet.ui.selling.in-transit'), tone: 'pk-info', dot: true };
    }

    rowClass = (row) => (this.isLines ? '' : row.going?.fleet?.failed_at ? 'pk-badrow' : row.stale_hold || (row.status === 'packed' && !row.delivery) ? 'pk-warnrow' : '');

    /* ── Filters ────────────────────────────────────────────────────────── */

    get channels() {
        return this.meta?.channels ?? CHANNELS.map((one) => (one.key === 'manual' ? { ...one, label: this.intl.t('pallet.ui.selling.manual') } : one));
    }

    get fields() {
        const ops = [{ id: 'is', label: this.intl.t('pallet.ui.selling.is') }];
        const of = (key, label, options, more) => ({ key, label, type: 'select', options, ops, params: (op, value) => ({ [key]: value }), ...more });
        const days = (key, label) => ({ key, label, type: 'dates', ops, params: (op, value) => ({ [`${key}_from`]: value?.from, [`${key}_to`]: value?.to }) });
        const channel = of(
            'channel',
            this.intl.t('pallet.ui.selling.channel'),
            this.channels.map((one) => ({ value: one.key, label: one.label })),
            { icon: 'store' }
        );
        const from = of('warehouse', this.intl.t('pallet.ui.selling.ship-from-2'), null, { type: 'pick', endpoint: 'warehouses' });
        const carriers = [{ value: 'own_fleet', label: this.intl.t('pallet.ui.selling.own-fleet') }, ...(this.meta?.carriers ?? []).map((name) => ({ value: name, label: name }))];
        const delivery = ['own_fleet', 'carrier', 'pickup'].map((value) => ({ value, label: this.selling.methodShort(value) }));
        const added = this.added('filters', this.t);
        return (
            {
                backordered: [
                    of('decision', this.intl.t('pallet.ui.selling.decision'), [
                        { value: 'undecided', label: this.intl.t('pallet.ui.selling.undecided') },
                        { value: 'complete', label: this.intl.t('pallet.ui.selling.wait-for-po') },
                        { value: 'asked', label: this.intl.t('pallet.ui.selling.substitute-offered') },
                        { value: 'partial', label: this.intl.t('pallet.ui.selling.ship-partial') },
                        { value: 'transfer', label: this.intl.t('pallet.ui.selling.transfer-in') },
                        { value: 'second', label: this.intl.t('pallet.ui.selling.second-shipment') },
                    ]),
                    of('covered', this.intl.t('pallet.ui.selling.covered'), [
                        { value: 'po', label: this.intl.t('pallet.ui.selling.by-a-purchase-order') },
                        { value: 'none', label: this.intl.t('pallet.ui.selling.nothing-incoming-2') },
                    ]),
                ],
                packed: [
                    channel,
                    of('delivery', this.intl.t('pallet.ui.selling.delivery-2'), [...delivery, { value: 'none', label: this.intl.t('pallet.ui.selling.not-chosen') }]),
                    days('packed', this.intl.t('pallet.ui.selling.packed')),
                    ...added,
                ],
                shipped: [
                    channel,
                    of('carrier', this.intl.t('pallet.ui.selling.carrier'), carriers),
                    of('delivery_state', this.intl.t('pallet.ui.selling.delivery-2'), [
                        { value: 'in_transit', label: this.intl.t('pallet.ui.selling.in-transit') },
                        { value: 'out_for_delivery', label: this.intl.t('pallet.ui.selling.out-for-delivery') },
                        { value: 'delivered', label: this.intl.t('pallet.ui.selling.delivered') },
                        { value: 'failed', label: this.intl.t('pallet.ui.selling.failed-attempt') },
                        { value: 'none', label: this.intl.t('pallet.ui.selling.not-tracked') },
                    ]),
                    days('shipped', this.intl.t('pallet.ui.selling.shipped')),
                    ...added,
                ],
            }[this.view] ?? [channel, from, days('ship', this.intl.t('pallet.ui.selling.ship-by-2')), ...added]
        );
    }

    /** A short line is never picked for a bulk change: each is decided by itself. */
    get hasNoPicks() {
        return this.isLines;
    }

    get searchPlaceholder() {
        return this.view === 'backordered'
            ? this.intl.t('pallet.ui.selling.search-backorders')
            : this.view === 'shipped'
              ? this.intl.t('pallet.ui.selling.search-orders-tracking')
              : this.intl.t('pallet.ui.selling.search-orders-customers-skus');
    }

    get note() {
        const { meta, rows } = this;
        if (!meta || !rows?.length) {
            return null;
        }
        if (this.isLines) {
            return this.intl.t('pallet.ui.selling.lines-lines-on-orders-orders', {
                lines: rows.length,
                orders: new Set(rows.map((row) => row.order.uuid)).size,
            });
        }
        const shown = this.intl.t('pallet.ui.selling.showing-shown-of-total', { shown: rows.length, total: this.f.num(meta.total) });
        return this.sort === '-created' ? `${shown} · ${this.intl.t('pallet.ui.selling.newest-first')}` : shown;
    }

    /* ── Actions ────────────────────────────────────────────────────────── */

    open = (row) => this.selling.open(this.orderOf(row), this.isLines ? 'lines' : undefined);

    orderOf = (row) => (this.isLines ? row.order : row);

    create = () => this.openRoute('orders.sales-orders.index.new');

    nextOf = (row) =>
        this.isLines
            ? { label: row.decision ? this.intl.t('pallet.ui.selling.change') : this.intl.t('pallet.ui.selling.decide'), isPrimary: !row.decision, run: () => this.change(row) }
            : this.selling.nextStep(row);

    /** A substitute the customer was asked about is answered on the order; every other decision can be taken again. */
    change = (row) => (row.decision?.substitute?.status === 'asked' ? this.selling.open(row.order, 'lines') : this.selling.decide(row.order, row.uuid));

    doNext = (row) => this.nextOf(row).run(row);

    isOpenOrder = (row) => this.selling.isOpen(row);
    canAllocate = (row) => ['to_allocate', 'part_allocated', 'backordered'].includes(row.status);
    canHold = (row) => this.selling.isOpen(row);
    isOnHold = (row) => row.status === 'on_hold';
    isDraft = (row) => row.status === 'draft';
    canEdit = (row) => this.isDraft(row) || this.isOnHold(row) || this.selling.isOpen(row);

    /** The order's, then the wave it goes on. */
    allocateAndWave = (row) => this.selling.allocate(row, { andWave: true });

    get allocatable() {
        return this.pickedRows.filter((row) => this.canAllocate(row));
    }

    get waveable() {
        return this.pickedRows.filter((row) => ['ready', 'part_allocated'].includes(row.status));
    }

    /** Shipping is confirmed order by order, with its cartons and its carrier. */
    get shippable() {
        const [row] = this.pickedRows;
        return this.pickedIds.length === 1 && row.status === 'packed' && row.next?.do === 'ship' && row.delivery ? row : null;
    }

    /** Our own drivers' orders go over together: each becomes an order in Fleet-Ops. */
    get handable() {
        const rows = this.pickedRows.filter((row) => row.status === 'packed' && row.next?.do === 'ship' && row.delivery === 'own_fleet');
        return rows.length > 1 ? rows : [];
    }

    get fleetCount() {
        return this.view === 'packed' ? (this.rows ?? []).filter((row) => row.status === 'packed' && row.delivery === 'own_fleet').length : 0;
    }

    handOver = () => {
        const orders = this.handable;
        this.selling.dialog(
            'hand-over',
            { orders },
            { width: 680, label: this.intl.t('pallet.ui.selling.hand-count-to-fleet-ops', { count: orders.length }), onClose: () => this.clearPicked() }
        );
    };

    /** The packed orders picked, or every one the list shows now, on paper for whoever collects them. */
    manifest = async () => {
        const scope = this.pickedIds.length && !this.pickedAll ? { ids: this.pickedIds } : this.scope;
        const done = await this.act('manifest', () => this.api.download('sales-orders/table/manifest', scope, { fileName: 'manifest.pdf' }));
        done || this.flow.toast({ text: this.error, tone: 'crit' });
    };

    get bulkAdded() {
        return this.added('bulk', this.t, this);
    }

    allocatePicked = async (andWave) => {
        const rows = this.allocatable;
        const answer = await this.act('allocate', () => this.api.post('sales-orders/allocate', { ids: rows.map((row) => row.uuid) }));
        if (!answer) {
            this.flow.toast({ text: this.error, tone: 'crit' });
            return;
        }
        this.clearPicked();
        this.selling.changed();
        this.flow.dialog(
            'sales-order/allocated',
            { answer, onWave: andWave === true && answer.done.some((one) => one.held) ? () => this.wave(answer.done) : null },
            { width: 560, label: this.intl.t('pallet.ui.selling.allocated') }
        );
    };

    allocatePickedAndWave = () => this.allocatePicked(true);
    wave = (orders) => this.selling.wave(orders);
    shipPicked = () => this.selling.ship(this.shippable);
    wavePicked = () => this.wave(this.waveable);

    export = async () => {
        const scope = this.pickedIds.length && !this.pickedAll ? { ids: this.pickedIds } : this.scope;
        const done = await this.act('export', () =>
            this.isLines
                ? this.api.download('sales-orders/short-lines', { ...this.scope, format: 'csv' }, { fileName: 'backorders.csv' })
                : this.api.download('sales-orders/table/export', { ...scope, sort: this.sort }, { fileName: 'sales-orders.csv' })
        );
        done || this.flow.toast({ text: this.error, tone: 'crit' });
    };

    /* ── Buying what is short ───────────────────────────────────────────── */

    get uncovered() {
        return this.isLines ? (this.rows ?? []).filter((row) => row.uncovered > 0) : [];
    }

    /** One draft purchase order for every line nothing is coming for; the supplier is filled in when they share one. */
    buy = () => {
        const only = (values) => (new Set(values).size === 1 ? values[0] : null);
        const lines = new Map();
        this.uncovered.forEach((row) => {
            const key = row.product.uuid;
            const had = lines.get(key);
            lines.set(key, { product_uuid: key, name: row.product.name, sku: row.sku, photo: row.product.photo, quantity: (had?.quantity ?? 0) + row.uncovered });
        });
        createPurchaseOrder(
            this.flow,
            {
                plan: {
                    supplier_uuid: only(this.uncovered.map((row) => row.supplier_uuid)),
                    warehouse_uuid: only(this.uncovered.map((row) => row.warehouse?.uuid)),
                    expected_at: '',
                    lines: [...lines.values()],
                },
            },
            { width: 1180 }
        );
    };

    /** A, R: allocate or reserve for the order of the row in focus. */
    onKey = (event) => {
        const line = event.target.closest?.('tbody > tr');
        const key = event.key?.toLowerCase();
        if (!['a', 'r'].includes(key) || event.target !== line || this.isLines || event.metaKey || event.ctrlKey || event.altKey) {
            return;
        }
        const row = this.rows[[...line.parentNode.children].indexOf(line)];
        if (row && this.canAllocate(row)) {
            event.preventDefault();
            key === 'a' ? this.selling.allocate(row) : this.selling.reserve(row);
        }
    };
}
