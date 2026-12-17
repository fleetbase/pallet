import PkComponent, { tracked } from '../../utils/pk-component';
import { adjust, move, planCount, putAway, transfer } from '../../utils/pk-open';

const FEW = 100;

/** What a warehouse holds: the rows with what to do about them, how old it is, where it sits, what it is worth. */
export default class WarehouseTabStockComponent extends PkComponent {
    @tracked body = null;
    @tracked summary = null;
    @tracked hint = null;
    @tracked ask = { view: 'all', group: 'rows', zone: null, status: null, as_of: null, query: '', limit: FEW };
    @tracked picked = {};
    #timer = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'locations'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    load = async () => {
        this.read('summary', () => this.api.get(`warehouses/${this.doc.id}/stock-summary`));
        const body = await this.list();
        const loose = body?.rows.find((row) => !row.location && row.public_id);
        if (loose && this.doc.info.figures.locations) {
            this.read('hint', async () => (await this.api.get(`inventories/${loose.public_id}/suggest-location`).catch(() => null)) ?? null);
        }
    };

    list() {
        return this.read('body', () => this.api.get(`warehouses/${this.doc.id}/stock`, this.ask));
    }

    change = (patch) => {
        this.ask = { ...this.ask, limit: FEW, ...patch };
        this.picked = {};
        this.list();
    };

    search = (event) => {
        const { value } = event.target;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.change({ query: value.trim() }), 250);
    };

    setDay = (event) => this.change({ as_of: event.target.value || null });

    more = () => this.change({ limit: this.ask.limit + 200 });

    /* ── What the bar offers ────────────────────────────────────────────── */

    get views() {
        const { views } = this.body;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.warehousedoc.all') },
            { id: 'unbinned', label: this.intl.t('pallet.ui.warehousedoc.unbinned') },
            { id: 'reserved', label: this.intl.t('pallet.ui.warehousedoc.reserved') },
            { id: 'expiring', label: this.intl.t('pallet.ui.warehousedoc.expiring') },
            { id: 'quarantined', label: this.intl.t('pallet.ui.warehousedoc.quarantined') },
            { id: 'over', label: this.intl.t('pallet.ui.warehousedoc.over-capacity') },
            { id: 'negative', label: this.intl.t('pallet.ui.warehousedoc.negative') },
        ].map((view) => ({ ...view, count: views[view.id] }));
    }

    get groups() {
        return [
            { id: 'rows', label: this.intl.t('pallet.ui.warehousedoc.rows') },
            { id: 'product', label: this.intl.t('pallet.ui.warehousedoc.by-product') },
            { id: 'location', label: this.intl.t('pallet.ui.warehousedoc.by-location') },
            { id: 'lot', label: this.intl.t('pallet.ui.warehousedoc.by-lot') },
        ];
    }

    get zones() {
        return this.doc.info.zones.map((zone) => ({ id: zone.uuid, name: zone.code || zone.name }));
    }

    get zoneName() {
        return this.zones.find((zone) => zone.id === this.ask.zone)?.name ?? this.intl.t('pallet.ui.warehousedoc.zone');
    }

    get statuses() {
        return ['active', 'available', 'quarantined', 'damaged', 'expired', 'on_hold'];
    }

    get isRows() {
        return this.ask.group === 'rows';
    }

    /** A grouped line says how much it stands for where one row would name a lot or a location. */
    get rows() {
        const count = (value, one, many) => (value === 1 ? one : this.intl.t('pallet.ui.warehousedoc.count-things', { count: value, things: many }));
        return this.body.rows.map((row) => ({
            ...row,
            title:
                row.group === 'location'
                    ? (row.location?.name ?? this.intl.t('pallet.ui.warehousedoc.unbinned'))
                    : row.group === 'lot' && !row.lot
                      ? this.intl.t('pallet.ui.warehousedoc.no-lot')
                      : row.group === 'lot'
                        ? row.lot
                        : row.variant
                          ? `${row.product}, ${row.variant}`
                          : row.product,
            skuText: row.group === 'location' ? count(row.products, row.sku, this.intl.t('pallet.ui.warehousedoc.products')) : row.sku,
            lotText: row.group && row.group !== 'lot' ? this.intl.t('pallet.ui.warehousedoc.count-lots', { count: row.lots }) : row.lot || '—',
            isLoose: !row.group && !row.location,
            place: row.group ? this.intl.t('pallet.ui.warehousedoc.count-places', { count: row.locations }) : row.location?.name,
        }));
    }

    get hidden() {
        return Math.max(0, this.body.total - this.body.rows.length);
    }

    /* ── Rows picked ────────────────────────────────────────────────────── */

    isPicked = (row) => Boolean(this.picked[row.uuid]);

    togglePick = (row) => {
        const { [row.uuid]: was, ...rest } = this.picked;
        this.picked = was ? rest : { ...this.picked, [row.uuid]: row };
    };

    toggleAll = () => {
        this.picked = this.chosen.length ? {} : Object.fromEntries(this.body.rows.map((row) => [row.uuid, row]));
    };

    get chosen() {
        return Object.values(this.picked);
    }

    get chosenText() {
        const [one] = this.chosen;
        return this.chosen.length === 1
            ? [`${this.f.num(one.on_hand)} × ${one.sku}`, one.lot && this.intl.t('pallet.ui.warehousedoc.lot-lot-2', { lot: one.lot })].filter(Boolean).join(', ')
            : this.intl.t('pallet.ui.warehousedoc.units-units', { units: this.f.num(this.chosen.reduce((sum, row) => sum + row.on_hand, 0)) });
    }

    get loose() {
        return this.chosen.filter((row) => !row.location);
    }

    get placed() {
        return this.chosen.filter((row) => row.location);
    }

    productOf = (row) => ({ uuid: row.product_uuid, public_id: row.product_id, name: row.product, sku: row.sku });

    /** A stock row the way the product document hands it over. */
    asRow = (row) => ({ ...row, warehouse: this.doc.ref });

    putAway = () => putAway(this.flow, { warehouse: this.doc.ref, rows: this.loose });
    move = () => move(this.flow, { product: this.productOf(this.placed[0]), row: this.asRow(this.placed[0]) });
    count = () => planCount(this.flow, { warehouse: this.doc.ref, inventories: this.chosen });
    adjust = () => adjust(this.flow, { product: this.productOf(this.chosen[0]), row: this.asRow(this.chosen[0]) });
    transfer = () => transfer(this.flow, { from: this.doc.ref, rows: this.chosen });

    openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id);

    export = async () => {
        if (
            !(await this.act('export', () => this.api.download(`warehouses/${this.doc.id}/stock`, { ...this.ask, limit: null, format: 'csv' }, { fileName: `${this.doc.title} stock.csv` })))
        ) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /* ── The cards under it ─────────────────────────────────────────────── */

    get suggestion() {
        const best = this.hint?.best;
        return best ? this.intl.t('pallet.ui.warehousedoc.put-away-suggests-name-room-for', { name: best.name, units: this.f.num(best.free) }) : null;
    }

    get ages() {
        const { ages, total } = this.summary;
        return [
            { id: '30', label: this.intl.t('pallet.ui.warehousedoc.n-0-30-days') },
            { id: '90', label: this.intl.t('pallet.ui.warehousedoc.n-31-90-days') },
            { id: '180', label: this.intl.t('pallet.ui.warehousedoc.n-91-180-days') },
            { id: 'over', label: this.intl.t('pallet.ui.warehousedoc.over-180-days'), tone: 'pk-warn' },
        ].map((age) => ({ ...age, units: this.f.num(ages[age.id]), share: total ? (ages[age.id] / total) * 100 : 0 }));
    }

    get sits() {
        const { places } = this.summary;
        const all = Object.values(places).reduce((sum, units) => sum + units, 0);
        return [
            { label: this.intl.t('pallet.ui.warehousedoc.in-a-location'), units: places.located },
            { label: this.intl.t('pallet.ui.warehousedoc.unbinned'), units: places.unbinned, isLoose: places.unbinned > 0 },
            { label: this.intl.t('pallet.ui.warehousedoc.in-transit-out'), units: places.in_transit },
            { label: this.intl.t('pallet.ui.warehousedoc.quarantine'), units: places.quarantine },
        ].map((row) => ({ ...row, text: this.f.num(row.units), share: this.f.pct(all ? (row.units / all) * 100 : 0) }));
    }

    worth = (amounts) =>
        Object.entries(amounts)
            .map(([currency, amount]) => this.f.money(Math.round(amount), currency))
            .join(' + ') || '—';

    openMovements = () => this.doc.goTab('activity');
}
