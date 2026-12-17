import PkComponent, { tracked } from '../../utils/pk-component';
import { getOwner } from '@ember/application';
import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';
import { editWarehouse, putAway } from '../../utils/pk-open';

/** The warehouses list beside a map of them: what each holds, its backlog as a ring, and what is on its way. */
export default class WarehouseMapComponent extends PkComponent {
    @tracked info = null;
    @tracked view = 'all';
    @tracked status = '';
    @tracked query = this.args.list.state.q ?? '';
    @tracked pinned = null;
    @tracked layers = { warehouses: true, backlog: true, transfers: true, suppliers: false };

    constructor() {
        super(...arguments);
        registerThemedTileLayer(getOwner(this));
        this.load();
        this.listen(['warehouses', 'stock', 'locations'], () => this.load());
    }

    load = async () => {
        const info = await this.read('info', () => this.api.get('warehouses/map'));
        if (info && !this.isDestroying) {
            this.fit();
        }
    };

    /* ── The list ───────────────────────────────────────────────────────── */

    get all() {
        return this.info?.warehouses ?? [];
    }

    get missing() {
        return this.all.filter((row) => !row.point);
    }

    get missingNames() {
        return new Intl.ListFormat('en').format(this.missing.map((row) => row.name));
    }

    get tabs() {
        return [
            { id: 'all', label: this.intl.t('pallet.ui.warehouses.all'), count: this.all.length },
            { id: 'placed', label: this.intl.t('pallet.ui.warehouses.on-map'), count: this.all.length - this.missing.length },
            { id: 'missing', label: this.intl.t('pallet.ui.warehouses.not-placed'), count: this.missing.length },
        ];
    }

    get statuses() {
        return ['active', 'maintenance', 'inactive', 'closed'];
    }

    get rows() {
        const needle = this.query.trim().toLowerCase();
        return this.all.filter(
            (row) => (this.view === 'all' || Boolean(row.point) === (this.view === 'placed')) && (!this.status || row.status === this.status) && row.name.toLowerCase().includes(needle)
        );
    }

    /* ── The map ────────────────────────────────────────────────────────── */

    get layerList() {
        return [
            { id: 'warehouses', label: this.intl.t('pallet.ui.warehouses.warehouses') },
            { id: 'backlog', label: this.intl.t('pallet.ui.warehouses.unbinned-backlog-as-a-ring') },
            { id: 'transfers', label: this.intl.t('pallet.ui.warehouses.transfers-in-transit') },
            { id: 'suppliers', label: this.intl.t('pallet.ui.warehouses.open-pos-by-supplier') },
        ].map((layer) => ({ ...layer, isOn: this.layers[layer.id] }));
    }

    toggleLayer = (id) => {
        this.layers = { ...this.layers, [id]: !this.layers[id] };
    };

    get placed() {
        return this.rows.filter((row) => row.point);
    }

    pointOf(uuid) {
        return this.all.find((row) => row.uuid === uuid)?.point ?? null;
    }

    get pins() {
        return this.placed.map((row) => ({
            ...row,
            at: [row.point.lat, row.point.lng],
            icon: this.iconFor(row),
            ring: row.unbinned ? 18 + Math.min(34, Math.sqrt(row.unbinned) * 1.6) : 0,
        }));
    }

    /** The marker is a small card, so the numbers can be read without opening anything. Text only: names come from people. */
    iconFor(row) {
        const card = document.createElement('span');
        card.className = `pk-wh-marker ${this.pinned === row.uuid ? 'is-on' : ''}`;
        const name = document.createElement('b');
        name.textContent = row.name;
        const note = document.createElement('i');
        note.textContent = row.unbinned
            ? this.intl.t('pallet.ui.warehouses.held-on-hand-loose-unbinned', { held: this.f.num(row.on_hand), loose: this.f.num(row.unbinned) })
            : this.intl.t('pallet.ui.warehouses.held-on-hand', { held: this.f.num(row.on_hand) });
        card.append(name, note);
        return window.L?.divIcon({ html: card, className: 'pk-wh-marker-box', iconSize: null, iconAnchor: [0, 0] });
    }

    get lines() {
        return (this.info?.transfers ?? [])
            .map((move) => ({ ...move, from: this.pointOf(move.from), to: this.pointOf(move.to) }))
            .filter((move) => move.from && move.to)
            .map((move) => ({ ...move, path: [move.from, move.to].map((point) => [point.lat, point.lng]) }));
    }

    get suppliers() {
        return (this.info?.suppliers ?? [])
            .filter((row) => row.point)
            .map((row) => ({
                ...row,
                at: [row.point.lat, row.point.lng],
                to: this.pointOf(row.warehouse),
                note: this.intl.t('pallet.ui.warehouses.name-count-open-pos', { name: row.name, count: row.orders }),
            }))
            .map((row) => ({ ...row, path: row.to ? [row.at, [row.to.lat, row.to.lng]] : null }));
    }

    get hiddenSuppliers() {
        return (this.info?.suppliers ?? []).filter((row) => !row.point).length;
    }

    get pin() {
        return this.all.find((row) => row.uuid === this.pinned && row.point) ?? null;
    }

    ready = ({ target }) => {
        this.leaflet = target;
        // the window is still settling into place when the map first measures it
        setTimeout(() => !this.isDestroying && (target.invalidateSize(), this.fit()), 250);
    };

    fit() {
        const points = this.placed.map((row) => [row.point.lat, row.point.lng]);
        if (this.leaflet && points.length) {
            this.leaflet.fitBounds(points, { padding: [90, 90], maxZoom: 12, animate: false });
        }
    }

    choose = (row) => {
        if (!row.point) {
            this.open(row);
            return;
        }
        this.pinned = row.uuid;
        this.leaflet?.panTo([row.point.lat, row.point.lng]);
    };

    unpin = () => {
        this.pinned = null;
    };

    open = (row) => this.openRoute('facilities.warehouses.index.details', row.public_id);
    floor = (row) => this.openRoute('facilities.warehouses.index.details', row.public_id, { queryParams: { tab: 'floor' } });
    putAway = (row) => putAway(this.flow, { warehouse: row });
    addAddress = (row) => editWarehouse(this.flow, { id: row.public_id, focus: 'address' });
}
