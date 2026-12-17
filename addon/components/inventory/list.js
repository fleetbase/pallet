import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import { withStock } from '../../utils/pk-stock';
import { editZone, generateLocations, moveContents, openDocument, printLocationLabels, transfer } from '../../utils/pk-open';

const LOT_TONES = { released: 'pk-ok', expiring: 'pk-warn', expired: 'pk-crit', quarantined: 'pk-vio', on_hold: 'pk-warn', recalled: 'pk-crit', depleted: 'pk-neu' };

/**
 * What is on hand: by product, by location or by lot, now or as it was at a past time, with the views that need
 * somebody (unbinned, low, expiring, expired). Low stock and expired stock are views here, not windows of their own.
 */
export default class InventoryListComponent extends withStock(PkListBase) {
    key = 'stock';
    endpoint = 'stock';
    topics = ['stock', 'adjustments', 'transfers', 'counts', 'products', 'locations', 'reservations'];
    defaultSort = 'name';

    @tracked closed = {};
    @tracked hiddenIn = {};
    @tracked past = { date: '', time: '23:59' };

    /* ── What the window shows ──────────────────────────────────────────── */

    get by() {
        return ['location', 'lot'].includes(this.state.by) ? this.state.by : 'product';
    }

    get asOf() {
        return this.by === 'lot' ? '' : this.state.as_of;
    }

    /** Which table is drawn: the low and the expiry views have their own columns. */
    get shape() {
        if (this.by === 'lot') {
            return 'lot';
        }
        if (this.view === 'low') {
            return 'low';
        }
        return ['expiring', 'expired'].includes(this.view) ? 'expiry' : this.by;
    }

    get canPick() {
        return ['low', 'expiry'].includes(this.shape) && !this.asOf;
    }

    get days() {
        return Number(this.state.days) || 30;
    }

    get baseParams() {
        const { warehouse, zeros, empty } = this.state;
        return {
            by: this.shape === 'low' || this.shape === 'expiry' ? null : this.by,
            warehouse,
            zeros: zeros || null,
            empty: this.by === 'location' ? empty || null : null,
            as_of: this.asOf || null,
            days: this.view === 'expiring' ? this.days : null,
        };
    }

    loadRows = this.load;
    /** J and K in a stock row's document walk the rows alone, not the groups they stand in. */
    load = async () => {
        await this.loadRows();
        if (!this.isDestroying) {
            this.api.trail = { ...this.api.trail, stock: (this.rows ?? []).filter((row) => row.kind === 'row').map((row) => row.public_id) };
        }
    };

    /** Each table remembers its own columns. */
    get allColumns() {
        const hidden = this.hiddenIn[this.shape] ?? this.currentUser.getOption?.(`pallet-columns-stock-${this.shape}`, null);
        return this.columns.map((column) => ({ ...column, isHidden: Array.isArray(hidden) ? hidden.includes(column.id) : Boolean(column.hidden) }));
    }

    setHidden = (hidden) => {
        this.hiddenIn = { ...this.hiddenIn, [this.shape]: hidden ?? false };
        this.currentUser.setOption?.(`pallet-columns-stock-${this.shape}`, hidden);
    };

    async loadCounts() {
        this.read('counts', () => this.api.get('stock/counts', { as_of: this.asOf || null, warehouse: this.state.warehouse }));
        if (!this.houses) {
            this.read('houses', async () => (await this.api.get('warehouses', { limit: 100 })).warehouses ?? []);
        }
    }
    @tracked houses = null;

    get isNarrowed() {
        return super.isNarrowed || Boolean(this.state.warehouse);
    }

    clearAll = () => this.go({ q: '', where: '', view: 'all', warehouse: '', days: '' });

    get tabs() {
        const tab = (id, label, count) => ({ id, label, count });
        if (this.by === 'lot') {
            const counts = this.meta?.counts ?? {};
            return [
                tab('all', this.intl.t('pallet.ui.stock.all-lots'), counts.all),
                tab('expiring', this.intl.t('pallet.ui.stock.expiring-30-d'), counts.expiring),
                tab('expired', this.intl.t('pallet.ui.stock.expired'), counts.expired),
                tab('quarantined', this.intl.t('pallet.ui.stock.quarantine'), counts.quarantined),
                tab('on_hold', this.intl.t('pallet.ui.stock.on-hold'), counts.on_hold),
                tab('recalled', this.intl.t('pallet.ui.stock.recalled'), counts.recalled),
                tab('depleted', this.intl.t('pallet.ui.stock.depleted'), counts.depleted),
            ];
        }
        const { counts } = this;
        return [
            tab('all', this.intl.t('pallet.ui.stock.all'), counts.all),
            tab('unbinned', this.intl.t('pallet.ui.stock.unbinned'), counts.unbinned),
            ...(this.asOf ? [] : [tab('low', this.intl.t('pallet.ui.stock.low-stock'), counts.low)]),
            tab('expiring', this.intl.t('pallet.ui.stock.expiring'), counts.expiring),
            tab('expired', this.intl.t('pallet.ui.stock.expired'), counts.expired),
            tab('quarantined', this.intl.t('pallet.ui.stock.quarantined'), counts.quarantined),
            tab('reserved', this.intl.t('pallet.ui.stock.reserved'), counts.reserved),
        ];
    }

    get shapes() {
        return [
            { id: 'product', label: this.intl.t('pallet.ui.stock.product') },
            { id: 'location', label: this.intl.t('pallet.ui.stock.location') },
            { id: 'lot', label: this.intl.t('pallet.ui.stock.lot') },
        ];
    }

    goBy = (by) => {
        const keeps = by !== 'lot' && this.by !== 'lot' && !['low', 'expiring', 'expired'].includes(this.view);
        this.go({ by: by === 'product' ? '' : by, view: keeps ? this.view : 'all', sort: '' });
        this.loadCounts();
    };

    get horizons() {
        return [{ id: 'expired', label: this.intl.t('pallet.ui.stock.expired') }, ...[7, 30, 90].map((days) => ({ id: days, label: this.intl.t('pallet.ui.stock.days-d', { days }) }))].map(
            (one) => ({ ...one, isOn: one.id === 'expired' ? this.view === 'expired' : this.view === 'expiring' && this.days === one.id })
        );
    }

    goHorizon = (one) => this.go(one.id === 'expired' ? { view: 'expired', days: '' } : { view: 'expiring', days: one.id });

    get house() {
        return (this.houses ?? []).find((row) => [row.public_id, row.uuid].includes(this.state.warehouse)) ?? null;
    }
    goHouse = (row) => {
        this.go({ warehouse: row?.public_id ?? '' });
        this.loadCounts();
    };
    toggleState = (key) => this.go({ [key]: this.state[key] ? '' : '1' });

    /* ── As of ──────────────────────────────────────────────────────────── */

    get asOfLabel() {
        return this.asOf ? this.intl.t('pallet.ui.stock.as-of-when', { when: this.asOfTime }) : this.intl.t('pallet.ui.stock.as-of-now');
    }

    get asOfTime() {
        return `${this.f.fullDate(this.asOf)}, ${this.f.time(this.asOf)}`;
    }

    get quickTimes() {
        const end = new Date();
        end.setDate(0);
        end.setHours(23, 59, 0, 0);
        const last = this.counts.last_count;
        return [
            { label: this.intl.t('pallet.ui.stock.end-of-yesterday'), at: this.endOfDay },
            { label: this.intl.t('pallet.ui.stock.month-end-date', { date: this.f.date(end) }), at: end.toISOString() },
            ...(last
                ? [
                      {
                          label: this.intl.t('pallet.ui.stock.last-count-date', { date: this.f.when(last) }),
                          at: new Date(last.includes('T') ? last : `${last.replace(' ', 'T')}Z`).toISOString(),
                      },
                  ]
                : []),
        ];
    }

    goTime = (at) => {
        this.go({ as_of: at ?? '', view: at && this.view === 'low' ? 'all' : this.view });
        this.loadCounts();
    };

    goPast = (close) => {
        const { date, time } = this.past;
        if (date) {
            this.goTime(new Date(`${date}T${time || '23:59'}`).toISOString());
            close();
        }
    };

    pickTime = (at, close) => {
        this.goTime(at);
        close();
    };

    get endOfDay() {
        const at = new Date();
        at.setDate(at.getDate() - 1);
        at.setHours(23, 59, 0, 0);
        return at.toISOString();
    }

    get today() {
        return new Date().toISOString().slice(0, 10);
    }

    /** What the ledger cannot say about the time chosen. */
    get gapNote() {
        const { ledger } = this.counts;
        if (!this.asOf || !ledger) {
            return null;
        }
        if (ledger.first && this.asOf < ledger.first) {
            return this.intl.t('pallet.ui.stock.the-ledger-starts-on-date-nothing', { date: this.f.fullDate(ledger.first) });
        }
        return ledger.without_balance && ledger.until && this.asOf < ledger.until
            ? this.intl.t('pallet.ui.stock.count-movements-up-to-date-kept', {
                  count: ledger.without_balance,
                  date: this.f.fullDate(ledger.until),
              })
            : null;
    }

    /* ── Columns ────────────────────────────────────────────────────────── */

    get columns() {
        const num = (key) => (row) => ({ text: row[key] === null || row[key] === undefined ? '—' : this.f.num(row[key]), muted: !row[key] });
        const text =
            (key, more = {}) =>
            (row) => ({ text: row[key] || '—', muted: !row[key], ...more });
        const sku = { id: 'sku', label: this.intl.t('pallet.ui.stock.sku'), cell: text('sku', { mono: true }) };
        const product = {
            id: 'product',
            label: this.intl.t('pallet.ui.stock.product'),
            cell: (row) => ({ text: row.variant ? `${row.product} · ${row.variant}` : row.product, strong: true }),
        };
        const warehouse = { id: 'warehouse', label: this.intl.t('pallet.ui.stock.warehouse'), cell: text('warehouse') };
        const location = { id: 'location', label: this.intl.t('pallet.ui.stock.location'), cell: (row) => ({ text: this.placeOf(row), mono: Boolean(row.location), muted: !row.location }) };
        const lot = { id: 'lot', label: this.intl.t('pallet.ui.stock.lot'), cell: text('lot', { mono: true }) };
        const expiry = { id: 'expiry', label: this.intl.t('pallet.ui.stock.expiry'), cell: (row) => ({ text: row.expires ? this.f.date(row.expires) : '—', muted: !row.expires }) };
        const value = { id: 'value', label: this.intl.t('pallet.ui.stock.value'), align: 'r', cell: (row) => ({ text: this.money(row.value, row.currency), muted: row.value === null }) };
        const status = { id: 'status', label: this.intl.t('pallet.ui.stock.status'), cell: this.stateCell };

        return {
            product: [
                // a variant's own SKU stands under the product, which leaves the SKU column as narrow as the products' own
                { ...product, sort: 'name', cell: (row) => ({ text: row.variant ? row.sku : '', mono: true, muted: true }) },
                { ...sku, sort: 'sku', cell: () => ({ text: '' }) },
                warehouse,
                { id: 'zone', label: this.intl.t('pallet.ui.stock.zone'), hidden: true, cell: text('zone') },
                location,
                lot,
                expiry,
                { id: 'on_hand', label: this.intl.t('pallet.ui.stock.on-hand'), align: 'r', sort: 'on_hand', cell: num('on_hand') },
                { id: 'reserved', label: this.intl.t('pallet.ui.stock.reserved'), align: 'r', sort: 'reserved', cell: num('reserved') },
                { id: 'quarantined', label: this.intl.t('pallet.ui.stock.quarantined'), align: 'r', hidden: true, cell: num('quarantined') },
                { id: 'available', label: this.intl.t('pallet.ui.stock.available'), align: 'r', sort: 'available', cell: num('available') },
                { ...value, hidden: true },
                { id: 'received', label: this.intl.t('pallet.ui.stock.received'), hidden: true, cell: (row) => ({ text: this.f.date(row.received_at) }) },
                status,
            ],
            location: [
                { id: 'place', label: this.intl.t('pallet.ui.stock.zone-and-location'), cell: () => ({ text: '' }) },
                {
                    id: 'fill',
                    label: this.intl.t('pallet.ui.stock.fill'),
                    cell: (row) =>
                        !row.is_first || !row.place.uuid
                            ? { text: row.is_first ? '—' : '', muted: true }
                            : { bar: row.fill ?? 0, barTone: row.fill > 100 ? 'pk-crit' : row.fill > 90 ? 'pk-warn' : '', text: `${this.f.num(row.load)}/${this.f.num(row.place.capacity)}` },
                },
                { ...product, cell: (row) => (row.kind === 'empty' ? { text: this.intl.t('pallet.ui.stock.empty'), muted: true } : product.cell(row)) },
                sku,
                lot,
                { ...expiry, hidden: true },
                { id: 'on_hand', label: this.intl.t('pallet.ui.stock.on-hand'), align: 'r', cell: num('on_hand') },
                { id: 'reserved', label: this.intl.t('pallet.ui.stock.reserved'), align: 'r', hidden: true, cell: num('reserved') },
                { id: 'available', label: this.intl.t('pallet.ui.stock.available'), align: 'r', cell: num('available') },
                status,
            ],
            low: [
                product,
                sku,
                { ...warehouse, cell: (row) => ({ text: row.warehouse ?? this.intl.t('pallet.ui.stock.no-stock-yet'), muted: !row.warehouse }) },
                { id: 'on_hand', label: this.intl.t('pallet.ui.stock.on-hand'), align: 'r', cell: num('on_hand') },
                { id: 'reserved', label: this.intl.t('pallet.ui.stock.reserved'), align: 'r', cell: num('reserved') },
                { id: 'available', label: this.intl.t('pallet.ui.stock.available'), align: 'r', cell: num('available') },
                { id: 'point', label: this.intl.t('pallet.ui.stock.reorder-point'), align: 'r', cell: num('reorder_point') },
                { id: 'max', label: this.intl.t('pallet.ui.stock.max'), align: 'r', cell: num('max') },
                {
                    id: 'short',
                    label: this.intl.t('pallet.ui.stock.short'),
                    align: 'r',
                    cell: (row) => ({ text: row.short ? this.f.signed(-row.short) : '0', class: row.short ? 'pk-t-crit' : 'pk-muted' }),
                },
                { id: 'incoming', label: this.intl.t('pallet.ui.stock.incoming'), align: 'r', cell: num('incoming') },
                { id: 'suggestion', label: this.intl.t('pallet.ui.stock.suggestion'), isAct: true },
                { id: 'source', label: this.intl.t('pallet.ui.stock.source'), cell: (row) => this.sourceOf(row) },
            ],
            expiry: [
                product,
                sku,
                warehouse,
                location,
                lot,
                { ...expiry, cell: (row) => ({ text: this.f.fullDate(row.expires) }) },
                {
                    id: 'when',
                    label: this.intl.t('pallet.ui.stock.when'),
                    cell: (row) => ({
                        text: row.days < 0 ? this.intl.t('pallet.ui.stock.days-d-ago', { days: -row.days }) : this.intl.t('pallet.ui.stock.in-days-d', { days: row.days }),
                        class: row.days < 0 ? 'pk-t-crit' : 'pk-t-warn',
                    }),
                },
                { id: 'on_hand', label: this.intl.t('pallet.ui.stock.qty'), align: 'r', cell: num('on_hand') },
                { id: 'reserved', label: this.intl.t('pallet.ui.stock.reserved'), align: 'r', cell: num('reserved') },
                value,
                {
                    id: 'state',
                    label: this.intl.t('pallet.ui.stock.state'),
                    cell: (row) =>
                        row.state === 'expired'
                            ? { text: this.intl.t('pallet.ui.stock.expired-blocked'), tone: 'pk-crit' }
                            : row.reserved
                              ? { text: this.intl.t('pallet.ui.stock.expiring-count-reserved', { count: this.f.num(row.reserved) }), tone: 'pk-warn' }
                              : { text: this.stateName(row), tone: 'pk-warn' },
                },
            ],
            lot: [
                { ...lot, cell: text('lot', { mono: true, strong: true }) },
                { id: 'supplier_lot', label: this.intl.t('pallet.ui.stock.supplier-lot'), hidden: true, cell: text('supplier_lot', { mono: true }) },
                { ...product, cell: text('product') },
                sku,
                { id: 'made', label: this.intl.t('pallet.ui.stock.made'), cell: (row) => ({ text: this.f.date(row.made), muted: !row.made }) },
                { ...expiry, cell: (row) => ({ text: row.expires ? this.f.date(row.expires) : this.intl.t('pallet.ui.stock.none'), muted: !row.expires }) },
                {
                    id: 'days',
                    label: this.intl.t('pallet.ui.stock.days-left'),
                    align: 'r',
                    cell: (row) => ({
                        text: row.days === null ? '—' : row.days < 0 ? `−${-row.days}` : row.days,
                        class: row.days === null ? 'pk-muted' : row.days < 0 ? 'pk-t-crit' : row.days <= 30 ? 'pk-t-warn' : '',
                    }),
                },
                { id: 'received', label: this.intl.t('pallet.ui.stock.received'), align: 'r', cell: num('received') },
                { id: 'on_hand', label: this.intl.t('pallet.ui.stock.on-hand'), align: 'r', cell: num('on_hand') },
                {
                    id: 'where',
                    label: this.intl.t('pallet.ui.stock.where-largest'),
                    cell: (row) => ({
                        text: row.where ? `${row.where.warehouse} · ${row.where.location ?? this.intl.t('pallet.ui.stock.unbinned')}${row.where.more ? ` +${row.where.more}` : ''}` : '—',
                        muted: !row.where,
                    }),
                },
                { ...status, cell: (row) => ({ text: this.lotState(row.state), tone: LOT_TONES[row.state] }) },
            ],
        }[this.shape];
    }

    lotState(state) {
        return {
            released: this.intl.t('pallet.ui.stock.released'),
            expiring: this.intl.t('pallet.ui.stock.expiring'),
            expired: this.intl.t('pallet.ui.stock.expired'),
            quarantined: this.intl.t('pallet.ui.stock.quarantine'),
            on_hold: this.intl.t('pallet.ui.stock.on-hold'),
            recalled: this.intl.t('pallet.ui.stock.recalled'),
            depleted: this.intl.t('pallet.ui.stock.depleted'),
        }[state];
    }

    sourceOf(row) {
        if (row.suggestion === 'covered') {
            return { text: row.coming[0].number, mono: true };
        }
        return row.suggestion === 'transfer'
            ? { text: this.intl.t('pallet.ui.stock.name-has-count', { name: row.giver.name, count: this.f.num(row.giver.available) }) }
            : { text: row.supplier?.name ?? this.intl.t('pallet.ui.stock.no-supplier-set'), muted: !row.supplier };
    }

    suggestionOf = (row) =>
        ({ order: this.intl.t('pallet.ui.stock.create-po'), covered: this.intl.t('pallet.ui.stock.covered-by-po'), transfer: this.intl.t('pallet.ui.stock.transfer') })[
            row.suggestion === 'covered' && row.coming[0]?.kind === 'transfer' ? 'transfer' : row.suggestion
        ];

    suggest = (row) => {
        if (row.suggestion === 'covered') {
            openDocument(this, row.coming[0]);
        } else if (row.suggestion === 'transfer') {
            transfer(this.flow, {
                product: this.itemFor(row),
                quantity: row.short || row.order,
                from: row.giver,
                to: { uuid: row.warehouse_uuid, public_id: row.warehouse_id, name: row.warehouse },
            });
        } else {
            this.replenish([row]);
        }
    };

    itemFor = (row) => ({ uuid: row.product_uuid, public_id: row.product_id, name: row.product, sku: row.sku, currency: row.currency });

    /* ── Rows ───────────────────────────────────────────────────────────── */

    /** Groups can be folded; the rows under one go with it. */
    get lines() {
        let isClosed = false;
        return (this.rows ?? []).filter((row) => {
            if (row.kind === 'group') {
                isClosed = Boolean(this.closed[row.uuid]);
                return true;
            }
            return !isClosed;
        });
    }

    isClosed = (row) => Boolean(this.closed[row.uuid]);
    fold = (row) => {
        this.closed = { ...this.closed, [row.uuid]: !this.closed[row.uuid] };
    };

    groupCell = (column, row) =>
        ({
            product: { text: row.product, strong: true, icon: row.is_kit ? 'kit' : 'box' },
            sku: { text: row.sku ?? '', mono: true },
            warehouse: { text: `${this.intl.t('pallet.ui.stock.count-rows', { count: row.rows })} · ${this.intl.t('pallet.ui.stock.count-warehouses', { count: row.places })}`, muted: true },
            on_hand: { text: this.f.num(row.on_hand), strong: true },
            reserved: { text: this.f.num(row.reserved), strong: Boolean(row.reserved), muted: !row.reserved },
            available: { text: this.f.num(row.available), strong: true },
        })[column.id] ?? { text: '' };

    houseNote = (row) =>
        row.locations
            ? `${this.intl.t('pallet.ui.stock.count-locations', { count: row.locations })} · ${this.intl.t('pallet.ui.stock.count-zones', { count: row.zones })}`
            : this.intl.t('pallet.ui.stock.no-locations-in-this-view');

    open(row) {
        if (row.kind === 'row') {
            this.openStock(row);
        } else if (row.kind === 'lot') {
            this.openLot(row);
        } else if (row.kind === 'low' || (row.kind === 'group' && row.product_id)) {
            this.openProduct(row);
        } else if (row.kind === 'empty') {
            this.openLocation(row.place);
        }
    }

    openLot = (row) => openDocument(this, { kind: 'lot', id: row.public_id }) ?? this.go({ by: '', q: row.lot, view: 'all' });
    openLocation = (place) => this.openRoute('facilities.locations.index.details', place.public_id);
    addLocations = (row) => generateLocations(this.flow, { warehouse: { uuid: row.warehouse_uuid ?? row.uuid.slice(2), public_id: row.warehouse_id } });
    emptyPlace = (row) => moveContents(this.flow, { location: { uuid: row.place.uuid, public_id: row.place.public_id, name: row.place.name }, warehouse: this.asRow(row).warehouse });
    printPlaces = () => printLocationLabels(this.flow, { warehouse: this.house, locations: (this.rows ?? []).filter((row) => row.place?.uuid && row.is_first).map((row) => row.place) });
    newZone = (row) => editZone(this.flow, { warehouse: { uuid: row.warehouse_uuid, public_id: row.warehouse_id, name: row.warehouse } });

    /* ── What the window does ───────────────────────────────────────────── */

    replenish = (rows = this.pickedRows) =>
        this.flow.sheet('inventory/replenish', { rows }, { width: 720, label: this.intl.t('pallet.ui.stock.replenish'), onClose: (done) => done && this.clearPicked() });
    transferPicked = () => {
        const [first] = this.pickedRows;
        const rows = this.pickedRows.map((row) => (row.kind === 'low' ? { ...row, quantity: row.short || row.order } : { ...this.asRow(row), product: row.item, quantity: row.available }));
        transfer(
            this.flow,
            first.kind === 'low'
                ? { rows, product: this.itemFor(first), quantity: first.short || first.order, from: first.giver, to: { uuid: first.warehouse_uuid, name: first.warehouse } }
                : { rows, product: first.item, quantity: first.available, from: this.asRow(first).warehouse }
        );
    };
    putAwayAll = () => this.openRoute('inventory.put-away');
    reconcile = () => this.openRoute('inventory.reconcile');

    export = async () => {
        const scope = { ...this.params, sort: null, page: null, limit: null };
        if (!(await this.act('export', () => this.api.download('stock/export', scope, { fileName: 'stock.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    get currency() {
        const named = (this.rows ?? []).find((row) => row.currency ?? row.item?.currency);
        return named?.currency ?? named?.item?.currency;
    }

    get totals() {
        return this.meta?.totals ?? null;
    }

    get note() {
        return {
            product: this.intl.t('pallet.ui.stock.available-on-hand-reserved-quarantined-expired'),
            location: this.intl.t('pallet.ui.stock.unbinned-stock-is-last-in-each'),
            low: this.intl.t('pallet.ui.stock.low-available-at-or-below-the'),
            expiry: this.intl.t('pallet.ui.stock.expired-stock-is-not-in-available'),
            lot: this.intl.t('pallet.ui.stock.earliest-expiry-first-then-oldest-received'),
        }[this.shape];
    }
}
