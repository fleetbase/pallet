import { adjust, hold, move, openDocument, planCount, putAway, quarantine, transfer } from './pk-open';

const TONES = { in_stock: 'pk-ok', low: 'pk-warn', unbinned: 'pk-neu', expiring: 'pk-warn', expired: 'pk-crit', quarantined: 'pk-vio', empty: 'pk-neu', no_zone: 'pk-warn' };
const TYPE_TONES = {
    received: 'pk-ok',
    fulfilled: 'pk-info',
    fulfilled_reserved: 'pk-info',
    transferred: 'pk-sky',
    transfer_in: 'pk-sky',
    transfer_out: 'pk-sky',
    put_away: 'pk-neu',
    moved: 'pk-neu',
    reserved: 'pk-vio',
    released: 'pk-vio',
    adjusted: 'pk-warn',
};

/** What a change to stock makes other screens read again. */
export const STOCK_TOPICS = ['stock', 'locations', 'products'];

/** How stock rows and their movements are named and coloured, and what can be done to one, for the stock screens. */
export const withStock = (Base) =>
    class extends Base {
        stateName = (row) =>
            ({
                in_stock: this.intl.t('pallet.ui.stock.in-stock'),
                low: this.intl.t('pallet.ui.stock.low-stock'),
                unbinned: this.intl.t('pallet.ui.stock.unbinned'),
                expired: this.intl.t('pallet.ui.stock.expired'),
                quarantined: this.intl.t('pallet.ui.stock.quarantined'),
                empty: this.intl.t('pallet.ui.stock.empty'),
                no_zone: this.intl.t('pallet.ui.stock.needs-a-zone'),
                expiring: this.intl.t('pallet.ui.stock.expires-in-days-d', { days: Math.max(0, row.days ?? 0) }),
            })[row.state] ?? this.f.label(row.state);

        stateCell = (row) => ({ text: this.stateName(row), tone: TONES[row.state] ?? 'pk-neu' });

        placeOf = (row) => row.location ?? this.intl.t('pallet.ui.stock.unbinned');

        typeName = (row) =>
            ({
                received: this.intl.t('pallet.ui.stock.received'),
                fulfilled: this.intl.t('pallet.ui.stock.fulfilled'),
                fulfilled_reserved: this.intl.t('pallet.ui.stock.fulfilled'),
                transferred: row.quantity < 0 ? this.intl.t('pallet.ui.stock.transfer-out') : this.intl.t('pallet.ui.stock.transfer-in'),
                transfer_in: this.intl.t('pallet.ui.stock.transfer-in'),
                transfer_out: this.intl.t('pallet.ui.stock.transfer-out'),
                put_away: this.intl.t('pallet.ui.stock.put-away'),
                moved: this.intl.t('pallet.ui.stock.moved'),
                reserved: this.intl.t('pallet.ui.stock.reserved'),
                released: this.intl.t('pallet.ui.stock.released'),
                kit_consumed: this.intl.t('pallet.ui.stock.used-in-a-kit'),
                kit_assembled: this.intl.t('pallet.ui.stock.kit-built'),
                kit_disassembled: this.intl.t('pallet.ui.stock.kit-broken'),
                kit_returned: this.intl.t('pallet.ui.stock.back-from-a-kit'),
                adjusted: row.sub === 'count' ? this.intl.t('pallet.ui.stock.counted') : this.intl.t('pallet.ui.stock.adjusted'),
            })[row.type] ?? this.f.label(row.type);

        typeTone = (row) => TYPE_TONES[row.type] ?? 'pk-neu';

        changeTone = (value) => (value < 0 ? 'pk-t-crit' : value > 0 ? 'pk-t-ok' : 'pk-muted');

        money = (value, currency) => (value === null || value === undefined ? '—' : `${value < 0 ? '−' : ''}${this.f.money(Math.abs(value), currency)}`);

        /** A list row as the flows of other areas take one. */
        asRow = (row) => ({
            ...row,
            warehouse: { uuid: row.warehouse_uuid, public_id: row.warehouse_id, name: row.warehouse },
            location: row.location_uuid ? { uuid: row.location_uuid, name: row.location } : null,
        });

        /** The variants of a product are only read when a flow may need them. */
        itemOf = async (row) => (row.item?.has_variants ? ((await this.api.get(`stock/${row.uuid}`).catch(() => null))?.stock.product_row ?? row.item) : row.item);

        adjustRow = async (row, preset) => adjust(this.flow, { product: await this.itemOf(row), row: this.asRow(row), preset });
        putAwayRow = (row) => putAway(this.flow, { product: row.item, row: this.asRow(row), warehouse: this.asRow(row).warehouse });
        moveRow = (row) => move(this.flow, { product: row.item, row: this.asRow(row) });
        transferRow = (row) => transfer(this.flow, { product: row.item, quantity: row.available, from: this.asRow(row).warehouse });
        countRow = (row) => planCount(this.flow, { product: row.item, warehouse: this.asRow(row).warehouse, row: this.asRow(row) });
        holdRow = (row) => hold(this.flow, { product: row.item, quantity: row.available, warehouse: this.asRow(row).warehouse });
        quarantineRow = (row) => quarantine(this.flow, { row }, { label: this.intl.t('pallet.ui.lots.put-in-quality-control') });
        thresholds = (rows) =>
            this.flow.dialog(
                'inventory/reorder',
                { rows: [rows].flat() },
                { width: 480, label: this.intl.t('pallet.ui.stock.reorder-point'), onClose: (saved) => saved && this.clearPicked?.() }
            );
        writeOff = (rows) =>
            this.flow.sheet('inventory/write-off', { rows: [rows].flat() }, { width: 720, label: this.intl.t('pallet.ui.stock.write-off'), onClose: (done) => done && this.clearPicked?.() });
        startAdjust = () => this.flow.sheet('inventory/find', {}, { width: 640, label: this.intl.t('pallet.ui.stock.adjust-stock') });

        openStock = (row) => this.openRoute('inventory.index.details', row.public_id ?? row.row_id);
        openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id);
        openLink = (link) => openDocument(this, link);
        openMovements = (query = {}) => this.openRoute('inventory.movements', { queryParams: { row: '', product: '', view: 'all', q: '', pair: '', open: '', page: 1, ...query } });
    };
