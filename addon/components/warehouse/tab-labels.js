import PkComponent, { tracked } from '../../utils/pk-component';
import { next } from '@ember/runloop';
import { printPages } from '../../utils/pk-print';

const MONTH = 30 * 86400000;
const MOST = 500;
const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });

/** The label on every location, the signs over zones and docks, and what was printed: drawn here, printed by the browser. */
export default class WarehouseTabLabelsComponent extends PkComponent {
    @tracked body = null;
    @tracked structure = null;
    @tracked codes = {};
    @tracked scope = 'all';
    @tracked rack = '';
    @tracked aisle = '';
    @tracked zone = '';
    @tracked range = { from: '', to: '' };
    @tracked copies = 1;
    @tracked order = 'walk';
    @tracked skips = true;
    /** What is being drawn for the printer right now: `{ items, width, height }`. */
    @tracked sheet = null;

    constructor() {
        super(...arguments);
        if (this.args.doc.labelled.length) {
            this.scope = 'selected';
        }
        this.load();
        this.listen(['locations', 'docks'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    get path() {
        return `warehouses/${this.doc.id}`;
    }

    load = async () => {
        await Promise.all([this.read('body', () => this.api.get(`${this.path}/labels`)), this.read('structure', () => this.api.get(`${this.path}/structure`))]);
        if (!this.isDestroying && this.structure && !this.zone) {
            this.zone = this.structure.zones[0]?.uuid ?? '';
            this.aisle = this.aisles[0] ?? '';
            this.rack = this.racks[0] ?? '';
            this.range = { from: this.places[0]?.name ?? '', to: this.places.at(-1)?.name ?? '' };
        }
        this.loadCodes(this.batch.slice(0, 4));
    };

    /* ── The template ───────────────────────────────────────────────────── */

    get settings() {
        return this.body.settings;
    }

    get templates() {
        return [
            { id: '100x50', name: this.intl.t('pallet.ui.warehousedoc.location-100-50-mm'), width: 100, height: 50 },
            { id: '70x40', name: this.intl.t('pallet.ui.warehousedoc.location-70-40-mm'), width: 70, height: 40 },
            { id: '150x100', name: this.intl.t('pallet.ui.warehousedoc.location-150-100-mm'), width: 150, height: 100 },
            { id: '50x25', name: this.intl.t('pallet.ui.warehousedoc.location-50-25-mm'), width: 50, height: 25 },
        ];
    }

    get template() {
        return this.templates.find((one) => one.id === this.settings.template) ?? this.templates[0];
    }

    get size() {
        return this.intl.t('pallet.ui.warehousedoc.width-height-mm', { width: this.template.width, height: this.template.height });
    }

    get arrows() {
        return [
            { id: 0, label: this.intl.t('pallet.ui.warehousedoc.no-arrow') },
            ...[1, 2, 3, 4].map((id) => ({
                id,
                label: id === 1 ? this.intl.t('pallet.ui.warehousedoc.up-for-shelf-01') : this.intl.t('pallet.ui.warehousedoc.up-for-shelves-01-0to', { to: id }),
            })),
        ];
    }

    get shows() {
        return [
            { id: 'zone', label: this.intl.t('pallet.ui.warehousedoc.zone') },
            { id: 'shelf', label: this.intl.t('pallet.ui.warehousedoc.shelf') },
            { id: 'type', label: this.intl.t('pallet.ui.warehousedoc.type') },
            { id: 'warehouse', label: this.intl.t('pallet.ui.warehousedoc.warehouse-code') },
            { id: 'qr', label: this.intl.t('pallet.ui.warehousedoc.qr-to-open-in-the-console') },
        ].map((row) => ({ ...row, isOn: this.settings.show.includes(row.id) }));
    }

    get bare() {
        return this.places.filter((place) => !place.barcode).length;
    }

    save = async (values) => {
        const was = this.body;
        this.body = { ...was, settings: { ...was.settings, ...values } };
        const body = await this.act('settings', () => this.api.put(`${this.path}/settings/labels`, values));
        if (body) {
            this.body = { ...this.body, settings: body.settings };
            this.loadCodes(this.batch.slice(0, 4));
        } else if (!this.isDestroying) {
            this.body = was;
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    setTemplate = (event) => this.save({ template: event.target.value });
    setBarcode = (event) => this.save({ barcode: event.target.value });
    setArrow = (event) => this.save({ arrow_up_to: Number(event.target.value) });
    toggleShow = (row) => this.save({ show: row.isOn ? this.settings.show.filter((id) => id !== row.id) : [...this.settings.show, row.id] });

    /** A QR code is worked out by the server, a few locations at a time. */
    async loadCodes(places) {
        const missing = places.filter((place) => !this.codes[place.uuid]);
        if (!this.settings?.show.includes('qr') || !missing.length) {
            return;
        }
        const found = {};
        for (let at = 0; at < missing.length; at += 50) {
            const body = await this.api.get(`${this.path}/qr`, { ids: missing.slice(at, at + 50).map((place) => place.uuid), origin: window.location.origin });
            Object.assign(found, body.codes);
        }
        if (!this.isDestroying) {
            this.codes = { ...this.codes, ...found };
        }
    }

    draw = (place) => {
        const { show, arrow_up_to: upTo, barcode } = this.settings;
        const has = (id) => show.includes(id);
        const zone = this.structure.zones.find((candidate) => candidate.uuid === place.zone);
        const shelf = Number.parseInt(place.level, 10);
        const arrow = upTo && shelf ? (shelf <= upTo ? ' ↑' : ' ↓') : '';
        return {
            id: place.uuid,
            code: place.name,
            top: [
                has('warehouse') && this.doc.record.code,
                has('zone') && zone && (this.template.width >= 100 && zone.code && zone.name ? `${zone.code} · ${zone.name}` : zone.code || zone.name),
                has('type') && zone?.name !== this.f.label(place.type) && this.f.label(place.type),
            ]
                .filter(Boolean)
                .join(' · '),
            corner: has('shelf') && place.level ? this.intl.t('pallet.ui.warehousedoc.shelf-shelf', { shelf: place.level }) + arrow : arrow.trim(),
            value: barcode === 'none' ? null : place.barcode || place.name,
            qr: has('qr') ? this.codes[place.uuid] : null,
        };
    };

    /* ── What to print ──────────────────────────────────────────────────── */

    get places() {
        return (this.structure?.locations ?? [])
            .filter((place) => place.state !== 'retired')
            .map((place) => ({ ...place, rackName: place.rack ? [place.aisle, place.rack].filter(Boolean).join('-') : '' }));
    }

    get aisles() {
        return [...new Set(this.places.map((place) => place.aisle).filter(Boolean))].sort(inOrder);
    }

    get racks() {
        return [...new Set(this.places.map((place) => place.rackName).filter(Boolean))].sort(inOrder);
    }

    within(scope) {
        const { from, to } = this.range;
        const fits = {
            selected: (place) => this.doc.labelled.includes(place.uuid),
            rack: (place) => place.rackName === this.rack,
            aisle: (place) => place.aisle === this.aisle,
            zone: (place) => place.zone === this.zone,
            range: (place) => inOrder(place.name, from) >= 0 && inOrder(place.name, to) <= 0,
            all: () => true,
        }[scope];
        return this.places.filter(fits);
    }

    get scopes() {
        const { racks, aisles } = this;
        const zones = this.structure.zones.map((zone) => ({ id: zone.uuid, label: zone.code || zone.name }));
        const plain = (list) => list.map((id) => ({ id, label: id }));
        return [
            this.doc.labelled.length && { id: 'selected', label: this.intl.t('pallet.ui.warehousedoc.selected-locations') },
            racks.length && { id: 'rack', label: this.intl.t('pallet.ui.warehousedoc.rack'), options: plain(racks), value: this.rack },
            aisles.length && { id: 'aisle', label: this.intl.t('pallet.ui.warehousedoc.aisle'), options: plain(aisles), value: this.aisle },
            zones.length && { id: 'zone', label: this.intl.t('pallet.ui.warehousedoc.zone'), options: zones, value: this.zone },
            this.places.length > 1 && { id: 'range', label: this.intl.t('pallet.ui.warehousedoc.a-range'), isRange: true },
            { id: 'all', label: this.intl.t('pallet.ui.warehousedoc.every-location') },
        ]
            .filter(Boolean)
            .map((row) => ({ ...row, count: this.within(row.id).length, isOn: row.id === this.scope }));
    }

    setPart = (id, event) => {
        this[id] = event.target.value;
        this.scope = id;
    };

    setRange = (key, event) => {
        this.range = { ...this.range, [key]: event.target.value.trim() };
        this.scope = 'range';
    };

    isRecent = (place) => Boolean(place.last_printed_at) && Date.now() - new Date(place.last_printed_at) < MONTH;

    get recent() {
        return this.within(this.scope).filter(this.isRecent).length;
    }

    get orders() {
        return [
            { id: 'walk', label: this.intl.t('pallet.ui.warehousedoc.walk-order-rack-then-shelf') },
            { id: 'shelf', label: this.intl.t('pallet.ui.warehousedoc.shelf-by-shelf-along-the-aisle') },
        ];
    }

    sorted(places) {
        const by = this.order === 'shelf' ? ['zone', 'aisle', 'level', 'rack', 'name'] : ['zone', 'aisle', 'rack', 'level', 'name'];
        return [...places].sort((one, other) => by.reduce((result, key) => result || inOrder(one[key], other[key]), 0));
    }

    /** The locations that would come out, in the order they would. */
    get batch() {
        if (!this.structure) {
            return [];
        }
        return this.sorted(this.within(this.scope).filter((place) => !this.skips || !this.isRecent(place)));
    }

    get times() {
        return Math.min(20, Math.max(1, Number(this.copies) || 1));
    }

    get total() {
        return this.batch.length * this.times;
    }

    get isTooMany() {
        return this.total > MOST;
    }

    get first() {
        const [place] = this.batch.length ? this.batch : this.places;
        return place ? this.draw(place) : null;
    }

    get firsts() {
        return this.batch.slice(0, 4).map(this.draw);
    }

    get scopeName() {
        return {
            selected: this.intl.t('pallet.ui.warehousedoc.selected-locations'),
            rack: this.intl.t('pallet.ui.warehousedoc.rack-name', { name: this.rack }),
            aisle: this.intl.t('pallet.ui.warehousedoc.aisle-name', { name: this.aisle }),
            zone: this.intl.t('pallet.ui.warehousedoc.zone-name', { name: this.structure.zones.find((zone) => zone.uuid === this.zone)?.code ?? '' }),
            range: this.intl.t('pallet.ui.warehousedoc.from-to-to', this.range),
            all: this.intl.t('pallet.ui.warehousedoc.every-location'),
        }[this.scope];
    }

    get summary() {
        return [
            this.scopeName,
            this.size,
            this.orders
                .find((row) => row.id === this.order)
                .label.split(':')[0]
                .toLowerCase(),
        ].join(' · ');
    }

    /* ── Printing ───────────────────────────────────────────────────────── */

    setSheet = (element) => {
        this.element = element;
    };

    async print({ kind, title, items, width, height, copies = 1, locations = [], request = {} }) {
        if (this.sheet || !items.length) {
            return;
        }
        this.sheet = { items: items.flatMap((item) => Array.from({ length: copies }, (_, copy) => ({ ...item, key: `${item.id}-${copy}` }))), width, height };
        await new Promise((resolve) => next(resolve));
        await printPages([...this.element.querySelectorAll('svg')], { width, height, title });
        const labels = this.sheet.items.length;
        this.sheet = null;
        const job = await this.act('job', () =>
            this.api.post(`${this.path}/print-jobs`, { kind, title, labels, locations, request: { ...request, copies, template: `${width}x${height}` } })
        );
        if (!job) {
            this.flow.toast({ text: this.error, tone: 'crit' });
            return;
        }
        this.load();
        this.flow.toast({
            text: this.intl.t('pallet.ui.warehousedoc.count-labels-sent-to-the-print', { count: labels }),
            action: { label: this.intl.t('pallet.ui.warehousedoc.not-printed'), fn: () => this.mark(job.uuid, 'failed') },
        });
    }

    mark = async (job, status) => {
        await this.act('mark', () => this.api.patch(`${this.path}/print-jobs/${job}`, { status }));
        this.load();
    };

    printLocations = async (places, title, copies) => {
        await this.act('codes', () => this.loadCodes(places));
        const { width, height } = this.template;
        return this.print({
            kind: 'locations',
            title,
            items: places.map(this.draw),
            width,
            height,
            copies,
            locations: places.map((place) => place.uuid),
            request: { locations: places.map((place) => place.uuid) },
        });
    };

    printBatch = () => this.printLocations(this.batch, this.scopeName, this.times);

    get signs() {
        const { docks, pallets } = this.body;
        const { zones } = this.structure;
        return [
            {
                id: 'zones',
                label: this.intl.t('pallet.ui.warehousedoc.zone-signs'),
                size: 'A4',
                width: 297,
                height: 210,
                items: zones.map((zone) => ({ id: zone.uuid, code: zone.code || zone.name, top: this.doc.record.name, corner: this.f.label(zone.type), sub: zone.code ? zone.name : null })),
            },
            {
                id: 'docks',
                label: this.intl.t('pallet.ui.warehousedoc.dock-door-signs'),
                size: 'A3',
                width: 420,
                height: 297,
                items: docks.map((dock) => ({
                    id: dock.uuid,
                    code: dock.number,
                    top: this.doc.record.name,
                    corner: {
                        inbound: this.intl.t('pallet.ui.warehousedoc.inbound'),
                        outbound: this.intl.t('pallet.ui.warehousedoc.outbound'),
                        both: this.intl.t('pallet.ui.warehousedoc.in-and-out'),
                    }[dock.direction],
                    sub: dock.pallets ? this.intl.t('pallet.ui.warehousedoc.at-most-count-pallets', { count: dock.pallets }) : null,
                })),
            },
            {
                id: 'pallets',
                label: this.intl.t('pallet.ui.warehousedoc.pallet-plates'),
                size: '100 × 150',
                width: 100,
                height: 150,
                isChoice: true,
                items: pallets.map((pallet) => ({
                    id: pallet.id,
                    code: pallet.sku || pallet.id,
                    top: this.doc.record.name,
                    corner: this.f.date(pallet.at),
                    lines: [
                        pallet.name,
                        this.intl.t('pallet.ui.warehousedoc.count-units', { count: this.f.num(pallet.quantity) }),
                        pallet.lot && this.intl.t('pallet.ui.warehousedoc.lot-lot', { lot: pallet.lot }),
                        pallet.reference,
                    ].filter(Boolean),
                    value: pallet.id,
                    note: `${this.f.num(pallet.quantity)} · ${this.f.date(pallet.at)}`,
                })),
            },
        ].map((sign) => ({ ...sign, count: sign.items.length }));
    }

    printSign = (sign, item) => {
        const items = item ? [item] : sign.items;
        return this.print({
            kind: sign.id,
            title: item ? `${sign.label} ${item.code}` : sign.label,
            items,
            width: sign.width,
            height: sign.height,
            request: { items: items.map((one) => one.id) },
        });
    };

    /* ── What was printed ───────────────────────────────────────────────── */

    get jobs() {
        return this.body.jobs.map((job) => ({
            ...job,
            text: {
                printed: this.intl.t('pallet.ui.warehousedoc.printed'),
                failed: this.intl.t('pallet.ui.warehousedoc.failed'),
                cancelled: this.intl.t('pallet.ui.warehousedoc.cancelled'),
            }[job.status],
            tone: { printed: 'pk-ok', failed: 'pk-crit', cancelled: 'pk-neu' }[job.status],
        }));
    }

    again = (job) => {
        const copies = job.request?.copies ?? 1;
        if (job.kind === 'locations') {
            const ids = job.request?.locations ?? [];
            return this.printLocations(this.sorted(this.places.filter((place) => ids.includes(place.uuid))), job.title, copies);
        }
        const sign = this.signs.find((one) => one.id === job.kind);
        const ids = job.request?.items ?? [];
        const items = sign.items.filter((item) => ids.includes(item.id));
        return this.print({ kind: job.kind, title: job.title, items, width: sign.width, height: sign.height, request: { items: ids } });
    };
}
