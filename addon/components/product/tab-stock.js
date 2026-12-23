import PkComponent, { tracked } from '../../utils/pk-component';
import * as open from '../../utils/pk-open';
import { subDays } from 'date-fns';

const GROUPS = ['receipts', 'fulfilment', 'transfers', 'adjustments', 'holds'];
const PAGE = 25;
const EMPTY_SHOWN = 3;
const FIELDS = ['reorder_point', 'reorder_quantity', 'min_quantity', 'max_quantity'];

/** Where a product’s stock is, whether an amount of it can be had, when to reorder, and every movement of it. */
export default class ProductTabStockComponent extends PkComponent {
    @tracked warehouse = '';
    @tracked places = null;
    @tracked ask = { quantity: 1, warehouse: '' };
    @tracked answer = null;
    @tracked settings = null;
    @tracked ledger = null;
    @tracked rows = [];
    @tracked group = '';
    @tracked days = '';

    constructor() {
        super(...arguments);
        this.read('places', async () => {
            const body = await this.api.get('warehouses', { limit: 200 });
            return (body.warehouses ?? body.data ?? body).map(({ uuid, name, public_id }) => ({ uuid, name, public_id })).sort((one, other) => one.name.localeCompare(other.name));
        });
        this.loadMovements();
        this.listen(['stock', 'adjustments', 'transfers', 'counts', 'products'], this.loadMovements);
    }

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    get stock() {
        return this.doc.stock;
    }

    get hasVariants() {
        return this.stock.rows.some((row) => row.variant);
    }

    get columns() {
        return this.hasVariants ? 10 : 9;
    }

    /* ── Stock rows ─────────────────────────────────────────────────────── */

    /** What is on its way to each warehouse; an order that names none counts in the total alone. */
    incomingAt(uuid) {
        return this.stock.incoming.filter((line) => line.warehouse_uuid === uuid).reduce((sum, line) => sum + line.quantity, 0);
    }

    get stockRows() {
        const seen = new Set();
        return this.stock.rows
            .filter((row) => !this.warehouse || row.warehouse.uuid === this.warehouse)
            .map((row) => {
                const isFirst = !seen.has(row.warehouse.uuid);
                seen.add(row.warehouse.uuid);
                return {
                    ...row,
                    incoming: isFirst ? this.incomingAt(row.warehouse.uuid) : 0,
                    isExpired: Boolean(row.expires_at) && new Date(row.expires_at) < new Date(),
                    isEmpty: !row.on_hand && !row.reserved,
                };
            });
    }

    get empty() {
        const held = new Set(this.stock.rows.map((row) => row.warehouse.uuid));
        return (this.places ?? [])
            .filter((place) => !held.has(place.uuid) && (!this.warehouse || place.uuid === this.warehouse))
            .map((place) => ({ ...place, incoming: this.incomingAt(place.uuid) }))
            .sort((one, other) => other.incoming - one.incoming);
    }

    get emptyShown() {
        return this.empty.filter((place, index) => index < EMPTY_SHOWN || place.incoming);
    }

    get emptyRest() {
        return this.empty.length - this.emptyShown.length;
    }

    get total() {
        const rows = this.stockRows;
        const sum = (key) => rows.reduce((all, row) => all + row[key], 0);
        return {
            onHand: sum('on_hand'),
            reserved: sum('reserved'),
            available: sum('available'),
            lots: new Set(rows.filter((row) => row.lot && row.on_hand).map((row) => row.lot)).size,
            incoming: this.warehouse ? this.incomingAt(this.warehouse) : this.stock.incoming.reduce((all, line) => all + line.quantity, 0),
        };
    }

    get picked() {
        return (this.places ?? []).find((place) => place.uuid === this.warehouse) ?? null;
    }

    putAway = (row) => open.putAway(this.flow, { product: this.product, row, quantity: row.on_hand, warehouse: row.warehouse });
    move = (row) => open.move(this.flow, { product: this.product, row, quantity: row.available, warehouse: row.warehouse });
    transfer = (row) =>
        open.transfer(this.flow, { product: this.product, row: row?.uuid && row.warehouse ? row : null, quantity: row?.available ?? null, from: row?.warehouse ?? this.picked });
    count = (row) => open.planCount(this.flow, { product: this.product, warehouse: row?.warehouse ?? this.picked });
    adjustRow = (row) => this.doc.adjust(row);

    /* ── Can it be had? ─────────────────────────────────────────────────── */

    didPut(field) {
        if (field === 'ask') {
            this.answer = null;
        }
    }

    check = async (event) => {
        event?.preventDefault();
        const quantity = Math.floor(Number(this.ask.quantity));
        if (quantity >= 1) {
            await this.read('answer', () => this.api.get(`products/${this.product.public_id}/availability`, { quantity, warehouse: this.ask.warehouse }));
        }
    };

    get result() {
        const { answer, f } = this;
        if (!answer) {
            return null;
        }

        const { quantity, available, shortfall, allocation, warehouse, others } = answer;
        const num = f.num;
        if (answer.result === 'enough') {
            const picks = allocation.map((row) =>
                row.lot
                    ? this.intl.t('pallet.ui.producttabs.count-from-lot-lot-at-warehouse', { count: num(row.take), lot: row.lot, warehouse: row.warehouse })
                    : this.intl.t('pallet.ui.producttabs.count-at-warehouse', { count: num(row.take), warehouse: row.warehouse })
            );
            return {
                kind: 'enough',
                tone: 'pk-ok',
                icon: 'check',
                title: this.intl.t('pallet.ui.producttabs.yes-count-of-total-available', { count: num(quantity), total: num(available) }),
                text: this.intl.t('pallet.ui.producttabs.picked-in-expiry-order-picks-left', { picks: picks.slice(0, 3).join(', '), left: available - quantity }),
            };
        }

        const [other] = others;
        if (warehouse && !answer.stocked) {
            return {
                kind: 'none',
                tone: '',
                icon: 'info',
                title: this.intl.t('pallet.ui.producttabs.nothing-stocked-at-warehouse', { warehouse: warehouse.name }),
                text: other
                    ? this.intl.t('pallet.ui.producttabs.this-product-has-never-been-received', { other: other.name, count: num(other.available) })
                    : this.intl.t('pallet.ui.producttabs.this-product-has-never-been-received-2'),
                from: other,
                quantity: other ? Math.min(quantity, other.available) : 0,
            };
        }

        if (answer.result === 'elsewhere') {
            return {
                kind: 'elsewhere',
                tone: 'pk-warn',
                icon: 'swap',
                title: this.intl.t('pallet.ui.producttabs.not-at-warehouse', { warehouse: warehouse.name }),
                text: this.intl.t('pallet.ui.producttabs.count-available-there-others', {
                    count: num(available),
                    others: others.map((place) => this.intl.t('pallet.ui.producttabs.count-more-at-warehouse', { count: num(place.available), warehouse: place.name })).join(', '),
                }),
                from: other,
                quantity: Math.min(shortfall, other.available),
                reserve: available,
            };
        }

        const covered = answer.incoming.reduce((sum, line) => sum + line.quantity, 0);
        return {
            kind: 'short',
            tone: 'pk-crit',
            icon: 'warning',
            title: this.intl.t('pallet.ui.producttabs.short-by-count', { count: num(shortfall) }),
            text: covered
                ? this.intl.t('pallet.ui.producttabs.available-available-now-incoming-on-open', { available: num(available), incoming: num(covered) })
                : this.intl.t('pallet.ui.producttabs.available-available-across-count-warehouses-no', { available: num(available), count: answer.places }),
            covered,
        };
    }

    get checked() {
        return (this.places ?? []).find((place) => place.uuid === this.ask.warehouse) ?? null;
    }

    transferFrom = () => open.transfer(this.flow, { product: this.product, quantity: this.result.quantity, from: this.result.from, to: this.checked });
    reserve = (quantity, backorder = 0) => open.hold(this.flow, { product: this.product, quantity, backorder, warehouse: this.checked });
    order = () => open.createPurchaseOrder(this.flow, { product: this.product, quantity: this.answer.shortfall, warehouse: this.checked });

    get supplier() {
        return this.product.supplier?.name;
    }

    /* ── Every quantity ─────────────────────────────────────────────────── */

    get quantities() {
        const { product, stock, doc } = this;
        return [
            { label: this.intl.t('pallet.ui.producttabs.on-hand'), value: product.total_stock },
            { label: this.intl.t('pallet.ui.producttabs.reserved'), value: product.reserved_stock },
            { label: this.intl.t('pallet.ui.producttabs.available'), value: product.available_stock },
            { label: this.intl.t('pallet.ui.producttabs.incoming'), value: doc.insight.incoming.units, title: this.intl.t('pallet.ui.producttabs.open-purchase-order-lines') },
            { label: this.intl.t('pallet.ui.producttabs.in-transit'), value: stock.totals.in_transit, title: this.intl.t('pallet.ui.producttabs.on-its-way-between-warehouses') },
            { label: this.intl.t('pallet.ui.producttabs.quarantined'), value: stock.totals.quarantined, tone: stock.totals.quarantined ? 'pk-t-warn' : '' },
            { label: this.intl.t('pallet.ui.producttabs.unbinned'), value: doc.unbinned, tone: doc.unbinned ? 'pk-t-warn' : '' },
            { label: this.intl.t('pallet.ui.producttabs.damaged'), value: stock.totals.damaged, tone: stock.totals.damaged ? 'pk-t-crit' : '' },
            { label: this.intl.t('pallet.ui.producttabs.on-order-so'), value: stock.totals.on_order, title: this.intl.t('pallet.ui.producttabs.ordered-by-customers-and-not-shipped') },
        ];
    }

    /* ── Reorder settings ───────────────────────────────────────────────── */

    get reorder() {
        const known = new Map(this.stock.settings.map((row) => [row.warehouse_uuid, row]));
        return [...known.values()].sort((one, other) => other.available - one.available);
    }

    get reorderNote() {
        const point = this.stock.defaults.reorder_point;
        return point ? this.intl.t('pallet.ui.producttabs.this-product-shows-in-low-stock', { point: this.f.num(point) }) : this.intl.t('pallet.ui.producttabs.with-a-point-of-40-this');
    }

    /** Reorder rows to add: the warehouses that have no row of their own yet. */
    get addable() {
        const taken = new Set(Object.keys(this.settings ?? {}));
        return (this.places ?? []).filter((place) => !taken.has(place.uuid));
    }

    get drafts() {
        return Object.entries(this.settings ?? {})
            .filter(([key]) => key !== 'all')
            .map(([uuid, row]) => ({ uuid, ...row }));
    }

    editSettings = () => {
        const rows = Object.fromEntries(this.reorder.map((row) => [row.warehouse_uuid, row]));
        this.error = null;
        this.settings = { all: { ...this.stock.defaults }, ...rows };
    };

    addPlace = (place) => {
        this.settings = { ...this.settings, [place.uuid]: { warehouse_uuid: place.uuid, name: place.name } };
    };

    cancelSettings = () => {
        this.settings = null;
        this.error = null;
    };

    setSetting = (key, field, event) => {
        const value = event.target.value === '' ? null : Math.max(0, parseInt(event.target.value, 10) || 0);
        this.settings = { ...this.settings, [key]: { ...this.settings[key], [field]: value } };
    };

    saveSettings = async (event) => {
        event?.preventDefault();
        const { settings, stock, product } = this;
        const before = Object.fromEntries(stock.settings.map((row) => [row.warehouse_uuid, row]));
        const isChanged = (key) => FIELDS.some((field) => (settings[key][field] ?? null) !== (before[key]?.[field] ?? null));

        const isDone = await this.act('settings', async () => {
            for (const key of Object.keys(settings).filter((candidate) => candidate !== 'all' && isChanged(candidate))) {
                const values = Object.fromEntries(FIELDS.map((field) => [field, settings[key][field] ?? null]));
                await this.api.put(`products/${product.public_id}/warehouse-settings`, { warehouse_uuid: key, ...values });
            }
            const { reorder_point, reorder_quantity } = settings.all;
            if ((reorder_point ?? null) !== stock.defaults.reorder_point || (reorder_quantity ?? null) !== stock.defaults.reorder_quantity) {
                await this.api.put(`products/${product.uuid}`, { product: { reorder_point, reorder_quantity } });
            }
        });

        if (isDone) {
            this.settings = null;
            this.api.changed('products', 'stock');
            this.flow.toast(this.intl.t('pallet.ui.producttabs.reorder-settings-saved'));
        }
    };

    /* ── Lots and holds ─────────────────────────────────────────────────── */

    get lots() {
        return this.stock.lots.map((lot) => {
            const isExpired = Boolean(lot.expires_at) && new Date(lot.expires_at) < new Date();
            const isOff = lot.recorded !== lot.on_hand;
            return {
                ...lot,
                isOff,
                where: lot.warehouses.join(', '),
                status: isExpired
                    ? { text: this.intl.t('pallet.ui.producttabs.expired'), tone: 'pk-crit' }
                    : lot.quarantined
                      ? { text: this.intl.t('pallet.ui.producttabs.quarantined'), tone: 'pk-warn' }
                      : isOff
                        ? { text: this.intl.t('pallet.ui.producttabs.check'), tone: 'pk-warn' }
                        : { text: this.intl.t('pallet.ui.producttabs.ok'), tone: 'pk-ok' },
            };
        });
    }

    get lotNote() {
        const off = this.lots.find((lot) => lot.isOff);
        const loose = this.stock.rows.filter((row) => !row.lot).reduce((sum, row) => sum + row.on_hand, 0);
        return [
            off && this.intl.t('pallet.ui.producttabs.the-record-of-lot-lot-says', { lot: off.number, recorded: this.f.num(off.recorded), held: this.f.num(off.on_hand) }),
            this.lots.length && loose && this.intl.t('pallet.ui.producttabs.count-units-carry-no-lot', { count: loose }),
        ]
            .filter(Boolean)
            .join(' ');
    }

    traceLots = () => this.openRoute('inventory.batches');

    get holds() {
        return this.stock.holds.slice(0, 8);
    }

    get activeHolds() {
        return this.stock.holds.filter((hold) => hold.status === 'active').length;
    }

    get staleHolds() {
        return this.doc.staleHolds;
    }

    release = async (holds) => {
        const units = holds.reduce((sum, hold) => sum + hold.quantity, 0);
        const areStale = holds.every((hold) => hold.stale);
        const isSure = await this.flow.confirm({
            icon: 'lock',
            title: this.intl.t('pallet.ui.producttabs.count-release-holds', { count: holds.length }),
            body: areStale ? this.intl.t('pallet.ui.producttabs.the-order-behind-it-is-finished') : this.intl.t('pallet.ui.producttabs.units-units-become-available-to-other', { units }),
            accept: this.intl.t('pallet.ui.producttabs.release'),
        });
        if (!isSure) {
            return;
        }

        const isDone = await this.act('release', async () => {
            for (const hold of holds) {
                await this.api.post(`inventory-reservations/${hold.id}/release`);
            }
        });
        this.api.changed('stock', 'reservations', 'products');
        this.flow.toast(isDone ? this.intl.t('pallet.ui.producttabs.count-holds-released', { count: holds.length }) : { text: this.error, tone: 'crit' });
    };

    /* ── Movements ──────────────────────────────────────────────────────── */

    get range() {
        return this.days ? { from: subDays(new Date(), Number(this.days)).toISOString() } : {};
    }

    loadMovements = async () => {
        const body = await this.read('ledger', () => this.api.get(`products/${this.doc.id}/movements`, { type: this.group, ...this.range, limit: PAGE }));
        if (body && this.ledger === body) {
            this.rows = body.movements;
        }
    };

    more = () =>
        this.act('more', async () => {
            const body = await this.api.get(`products/${this.doc.id}/movements`, { type: this.group, ...this.range, limit: PAGE, page: Math.floor(this.rows.length / PAGE) + 1 });
            const known = new Set(this.rows.map((row) => row.id));
            this.rows = [...this.rows, ...body.movements.filter((row) => !known.has(row.id))];
        });

    get groups() {
        const { counts = {}, all = 0 } = this.ledger ?? {};
        const names = {
            receipts: this.intl.t('pallet.ui.producttabs.receipts'),
            fulfilment: this.intl.t('pallet.ui.producttabs.fulfilment'),
            transfers: this.intl.t('pallet.ui.producttabs.transfers'),
            adjustments: this.intl.t('pallet.ui.producttabs.adjustments'),
            holds: this.intl.t('pallet.ui.producttabs.holds'),
        };
        return [{ id: '', label: this.intl.t('pallet.ui.producttabs.all'), count: all }, ...GROUPS.map((id) => ({ id, label: names[id], count: counts[id] ?? 0 }))];
    }

    get movements() {
        const names = {
            received: this.intl.t('pallet.ui.producttabs.received'),
            fulfilled: this.intl.t('pallet.ui.producttabs.fulfilled'),
            fulfilled_reserved: this.intl.t('pallet.ui.producttabs.fulfilled'),
            transfer_in: this.intl.t('pallet.ui.producttabs.transfer-in'),
            transfer_out: this.intl.t('pallet.ui.producttabs.transfer-out'),
            reserved: this.intl.t('pallet.ui.producttabs.reserved'),
            released: this.intl.t('pallet.ui.producttabs.released'),
        };
        const tones = { receipts: 'pk-ok', fulfilment: 'pk-info', transfers: 'pk-sky', holds: 'pk-vio', adjustments: 'pk-neu' };
        return this.rows.map((row) => {
            const isHold = row.group === 'holds';
            const transfer = row.type === 'transferred' ? (row.quantity > 0 ? names.transfer_in : names.transfer_out) : null;
            const name = transfer ?? names[row.type] ?? this.f.label(row.type);
            return {
                ...row,
                name: row.sub && row.group === 'adjustments' ? `${name} · ${this.f.label(row.sub).toLowerCase()}` : name,
                tone: tones[row.group],
                isHold,
                quantityTone: isHold ? 'pk-muted' : row.quantity > 0 ? 'pk-t-ok' : row.quantity < 0 ? 'pk-t-crit' : '',
                note: row.reference ?? (row.reason ? this.f.label(row.reason) : null),
            };
        });
    }

    get canMore() {
        return this.ledger && this.rows.length < this.ledger.total;
    }

    showGroup = (group) => {
        this.group = group;
        this.loadMovements();
    };

    showRange = (event) => {
        this.days = event.target.value;
        this.loadMovements();
    };

    openLink = (row) => open.openDocument(this, row.link);

    exportCsv = async () => {
        const isDone = await this.act('export', () =>
            this.api.download(
                `products/${this.doc.id}/movements`,
                { type: this.group, ...this.range, format: 'csv' },
                { fileName: `${this.product.sku || this.product.public_id}-movements.csv` }
            )
        );
        if (!isDone) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
