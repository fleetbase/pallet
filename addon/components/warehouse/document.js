import { next } from '@ember/runloop';
import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { canOpen, editWarehouse, makeDefaultWarehouse, openDocument, planCount, putAway, transfer } from '../../utils/pk-open';

const TABS = ['overview', 'structure', 'floor', 'docks', 'stock', 'flow', 'rules', 'labels', 'staff', 'activity'];

/** One warehouse, whole: what is wrong with it, how it is divided, what it holds, what is due, and how it is run. */
export default class WarehouseDocumentComponent extends PkDocBase {
    icon = 'warehouse';
    topic = 'warehouses';
    alsoOn = ['stock', 'locations'];
    listRoute = 'facilities.warehouses.index';
    route = 'facilities.warehouses.index.details';

    /** Everything the overview and the figures show: `figures`, `rail`, `zones`, `sums`, `queues`, `can`. */
    @tracked info = null;

    constructor() {
        super(...arguments);
        if (this.args.edit) {
            // after this render: a sheet cannot open while the page that shows them is being drawn
            next(() => !this.isDestroying && this.edit());
        }
    }

    async load() {
        const info = await this.read('info', () => this.api.get(`warehouses/${this.id}/document`));
        if (info && !this.isDestroying) {
            this.record = info.warehouse;
        }
    }

    /** The open section is in the URL, so a link or the back button brings it back. */
    get tab() {
        const { tab } = this.args.controller ?? {};
        return TABS.includes(tab) ? tab : 'overview';
    }

    /** Set by a section with something unsaved: while it returns true, leaving asks first. */
    guard = null;

    goTab = async (tab) => {
        if (
            tab !== this.tab &&
            this.guard?.() &&
            !(await this.flow.confirm({
                title: this.intl.t('pallet.ui.warehousedoc.leave-without-saving'),
                body: this.intl.t('pallet.ui.warehousedoc.the-changes-to-the-rules-are'),
                accept: this.intl.t('pallet.ui.warehousedoc.leave'),
                cancel: this.intl.t('pallet.ui.warehousedoc.stay'),
                danger: true,
            }))
        ) {
            return;
        }
        this.args.controller.tab = tab === 'overview' ? '' : tab;
    };

    /* ── Head ───────────────────────────────────────────────────────────── */

    get isActive() {
        return this.record?.status === 'active';
    }

    statusTone = (status) => (status === 'maintenance' ? 'pk-warn' : status === 'closed' ? 'pk-neu' : this.f.tone(status));

    get badges() {
        const { record, info } = this;
        if (!record) {
            return [];
        }
        const { unbinned, blocked } = info.figures;
        return [
            { text: this.f.label(record.status), tone: this.statusTone(record.status), dot: true },
            { text: this.f.label(record.type), tone: 'pk-neu' },
            record.is_default && { text: this.intl.t('pallet.ui.warehousedoc.default'), tone: 'pk-vio' },
            record.is_3pl && { text: this.intl.t('pallet.ui.warehousedoc.third-party'), tone: 'pk-sky' },
            unbinned > 0 && { text: this.intl.t('pallet.ui.warehousedoc.units-unbinned', { units: this.f.num(unbinned) }), tone: 'pk-warn' },
            blocked > 0 && { text: this.intl.t('pallet.ui.warehousedoc.count-blocked', { count: blocked }), tone: 'pk-crit' },
        ].filter(Boolean);
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: record.public_id, mono: true, copy: true },
                  { text: record.code || this.intl.t('pallet.ui.warehousedoc.no-code'), mono: Boolean(record.code) },
                  { text: record.timezone || this.intl.t('pallet.ui.warehousedoc.no-time-zone') },
              ]
            : [];
    }

    get actions() {
        const { record, info } = this;
        if (!record) {
            return [];
        }
        const { unbinned, locations } = info.figures;
        return [
            {
                label: this.intl.t('pallet.ui.warehousedoc.print-labels'),
                icon: 'printer',
                run: this.printLabels,
                disabled: !locations,
                note: locations ? null : this.intl.t('pallet.ui.warehousedoc.it-has-no-locations-yet'),
            },
            { label: this.intl.t('pallet.ui.warehousedoc.edit'), icon: 'pencil', run: () => this.edit() },
            unbinned > 0 && { label: this.intl.t('pallet.ui.warehousedoc.put-away-units', { units: this.f.num(unbinned) }), icon: 'download', primary: true, run: () => this.putAway() },
        ].filter(Boolean);
    }

    get menu() {
        const { record } = this;
        if (!record) {
            return [];
        }
        return [
            {
                label: this.intl.t('pallet.ui.warehousedoc.set-as-default'),
                icon: 'star',
                run: this.makeDefault,
                disabled: record.is_default || !this.isActive,
                note: record.is_default ? this.intl.t('pallet.ui.warehousedoc.the-default-now') : this.isActive ? null : this.intl.t('pallet.ui.warehousedoc.not-active'),
            },
            { label: this.intl.t('pallet.ui.warehousedoc.plan-a-count'), icon: 'clipboard', run: this.count },
            {
                label: this.intl.t('pallet.ui.warehousedoc.transfer-stock'),
                icon: 'swap',
                run: this.transfer,
                disabled: !this.info.figures.on_hand,
                note: this.info.figures.on_hand ? null : this.intl.t('pallet.ui.warehousedoc.nothing-here'),
            },
            { rule: true },
            this.isActive
                ? { label: this.intl.t('pallet.ui.warehousedoc.set-to-maintenance'), icon: 'ban', run: () => this.setStatus('maintenance') }
                : { label: this.intl.t('pallet.ui.warehousedoc.set-active'), icon: 'play', run: () => this.setStatus('active') },
            { label: this.intl.t('pallet.ui.warehousedoc.delete'), icon: 'trash', danger: true, run: this.remove },
        ];
    }

    /* ── Rail and figures ───────────────────────────────────────────────── */

    get rail() {
        const { rail } = this.info;
        const item = (id, label, icon, count) => ({ id, label, icon, count, isOn: this.tab === id, run: () => this.goTab(id) });
        return [
            {
                label: this.intl.t('pallet.ui.warehousedoc.warehouse'),
                items: [
                    item('overview', this.intl.t('pallet.ui.warehousedoc.overview'), 'warehouse'),
                    item('structure', this.intl.t('pallet.ui.warehousedoc.structure'), 'tree', rail.structure),
                    item('floor', this.intl.t('pallet.ui.warehousedoc.floor'), 'grid'),
                    item('docks', this.intl.t('pallet.ui.warehousedoc.docks-and-staging'), 'door', rail.docks),
                ],
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.stock'),
                items: [
                    item('stock', this.intl.t('pallet.ui.warehousedoc.stock-held-here'), 'box', rail.stock),
                    item('flow', this.intl.t('pallet.ui.warehousedoc.inbound-outbound'), 'swap', rail.flow),
                ],
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.setup'),
                items: [
                    item('rules', this.intl.t('pallet.ui.warehousedoc.rules'), 'sliders'),
                    item('labels', this.intl.t('pallet.ui.warehousedoc.labels'), 'printer'),
                    item('staff', this.intl.t('pallet.ui.warehousedoc.staff-and-access'), 'users'),
                ],
            },
            { label: this.intl.t('pallet.ui.warehousedoc.records'), items: [item('activity', this.intl.t('pallet.ui.warehousedoc.activity'), 'clock', rail.activity)] },
        ];
    }

    get strip() {
        const { figures: f } = this.info;
        const incoming = f.inbound_orders + f.inbound_transfers;
        const leaving = f.outbound_orders + f.outbound_transfers;
        return [
            { label: this.intl.t('pallet.ui.warehousedoc.on-hand'), value: this.f.num(f.on_hand), note: this.intl.t('pallet.ui.warehousedoc.count-stock-rows', { count: f.stock_rows }) },
            {
                label: this.intl.t('pallet.ui.warehousedoc.available'),
                value: this.f.num(f.available),
                note: f.on_hand === f.available ? this.intl.t('pallet.ui.warehousedoc.nothing-held') : this.intl.t('pallet.ui.warehousedoc.after-holds'),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.reserved'),
                value: this.f.num(f.reserved),
                note: f.reserved && f.held_orders ? this.intl.t('pallet.ui.warehousedoc.count-orders', { count: f.held_orders }) : this.intl.t('pallet.ui.warehousedoc.no-holds'),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.unbinned'),
                value: this.f.num(f.unbinned),
                note: f.unbinned ? this.intl.t('pallet.ui.warehousedoc.to-put-away') : this.intl.t('pallet.ui.warehousedoc.all-in-a-location'),
                tone: f.unbinned ? 'pk-t-warn' : '',
            },
            { label: this.intl.t('pallet.ui.warehousedoc.locations'), value: this.f.num(f.locations), note: this.intl.t('pallet.ui.warehousedoc.count-zones', { count: f.zones }) },
            {
                label: this.intl.t('pallet.ui.warehousedoc.utilisation'),
                value: this.f.pct(f.utilization),
                note: f.capacity ? this.intl.t('pallet.ui.warehousedoc.of-capacity', { capacity: this.f.num(f.capacity) }) : this.intl.t('pallet.ui.warehousedoc.no-capacity-set'),
                tone: f.utilization > 100 ? 'pk-t-crit' : '',
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.inbound'),
                value: this.f.num(incoming),
                note: !incoming
                    ? this.intl.t('pallet.ui.warehousedoc.nothing-due')
                    : f.inbound_empty
                      ? this.intl.t('pallet.ui.warehousedoc.count-pos-have-no-lines', { count: f.inbound_empty })
                      : this.intl.t('pallet.ui.warehousedoc.open-orders'),
            },
            {
                label: this.intl.t('pallet.ui.warehousedoc.outbound'),
                value: this.f.num(leaving),
                note: leaving ? this.intl.t('pallet.ui.warehousedoc.open-orders') : this.intl.t('pallet.ui.warehousedoc.nothing-to-ship'),
            },
        ];
    }

    /* ── What its actions open ──────────────────────────────────────────── */

    /** The warehouse as other flows take it. */
    get ref() {
        const { uuid, public_id, name, code, timezone } = this.record;
        return { uuid, public_id, name, code, timezone };
    }

    edit = (focus) => editWarehouse(this.flow, { id: this.id, focus });
    putAway = (rows) => putAway(this.flow, { warehouse: this.ref, rows });
    /** Locations picked elsewhere in the document to print labels for. */
    labelled = [];

    printLabels = (locations) => {
        this.labelled = Array.isArray(locations) ? locations.map((place) => place.uuid) : [];
        this.goTab('labels');
    };
    makeDefault = () => makeDefaultWarehouse(this.flow, { warehouse: this.ref });
    count = () => planCount(this.flow, { warehouse: this.ref });
    transfer = () => transfer(this.flow, { from: this.ref });
    remove = () =>
        this.flow.dialog('warehouse/delete', { warehouse: this.ref }, { width: 560, label: this.intl.t('pallet.ui.warehousedoc.delete-warehouse'), onClose: (gone) => gone && this.close() });

    setStatus = async (status) => {
        if (await this.act('status', () => this.api.post(`warehouses/${this.id}/status`, { status }))) {
            this.api.changed('warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.name-is-status', { name: this.record.name, status: this.f.label(status).toLowerCase() }));
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /** Opens the document a `link` of a movement or an event names. */
    follow = (link) => openDocument(this, link);
    canFollow = canOpen;

    /** What a ledger row is called: its type, with the way it went for a transfer. */
    movementName = ({ type, quantity }) =>
        ({
            received: this.intl.t('pallet.ui.warehousedoc.receipt'),
            transferred: quantity < 0 ? this.intl.t('pallet.ui.warehousedoc.transfer-out') : this.intl.t('pallet.ui.warehousedoc.transfer-in'),
            put_away: this.intl.t('pallet.ui.warehousedoc.put-away'),
            moved: this.intl.t('pallet.ui.warehousedoc.move'),
            picked: this.intl.t('pallet.ui.warehousedoc.pick'),
            shipped: this.intl.t('pallet.ui.warehousedoc.shipped'),
            fulfilled: this.intl.t('pallet.ui.warehousedoc.shipped'),
            reserved: this.intl.t('pallet.ui.warehousedoc.hold'),
            released: this.intl.t('pallet.ui.warehousedoc.hold-released'),
            adjusted: this.intl.t('pallet.ui.warehousedoc.adjustment'),
            adjustment: this.intl.t('pallet.ui.warehousedoc.adjustment'),
            counted: this.intl.t('pallet.ui.warehousedoc.count'),
        })[type] ?? this.f.label(type);
}
