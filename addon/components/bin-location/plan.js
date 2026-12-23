import { htmlSafe } from '@ember/template';
import { cached } from '@glimmer/tracking';
import BinLocationFloorComponent from './floor';
import { tracked } from '../../utils/pk-location';

const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });
const round = (value) => Math.round(value * 100) / 100;
const SNAP = 0.5;
const snap = (value) => Math.round(value / SNAP) * SNAP;
const clamp = (value, low, high) => Math.min(high, Math.max(low, value));
const SMALLEST = 0.5;
const ZOOM = [2, 90];
/** Zones that stand beside the docks rather than among the storage. */
const BY_THE_DOCKS = ['staging', 'dock'];

/* The plan laid out from the structure, in metres. */
const RACK = { wide: 2, gap: 0.6, perRow: 24 };
const HEAD = 3;
const PAD = 1;
const BETWEEN = 2.5;
const CELL = 1.1;

/** How tall a zone has to be for its loose locations, `across` to a row. */
const looseHeight = (count, across) => Math.ceil(count / across) * CELL;

/**
 * Where everything stands when nobody has drawn it: zones without racks down the left, zones with racks in the middle
 * with one row of racks per aisle, staging beside them and the docks at the right-hand edge. `only` leaves the rest out.
 */
export function layOut(structure, only = null, at = { x: 0, y: 0 }) {
    const has = (key) => !only || only.has(key);
    const boxes = {};
    const left = [];
    const middle = [];
    const right = [];
    structure.zones.forEach((zone) => {
        const racks = zone.racks.filter((rack) => has(rack.key));
        if (racks.length) {
            middle.push({ zone, racks });
        } else if (has(zone.key)) {
            (BY_THE_DOCKS.includes(zone.type) ? right : left).push(zone);
        }
    });

    // the middle: each zone an area, each aisle a row of racks in it
    let y = 0;
    let wide = 0;
    const blocks = middle.map(({ zone, racks }) => {
        const drawsZone = has(zone.key);
        const rows = [];
        [...new Set(racks.map((rack) => rack.aisle))].sort(inOrder).forEach((aisle) => {
            const inAisle = racks.filter((rack) => rack.aisle === aisle);
            const tall = clamp(Math.max(...inAisle.map((rack) => rack.rows.length)) * 0.9 + 1.2, 4, 12);
            for (let from = 0; from < inAisle.length; from += RACK.perRow) {
                rows.push({ racks: inAisle.slice(from, from + RACK.perRow), tall });
            }
        });
        const width = Math.max(12, 2 * PAD + Math.max(...rows.map((row) => row.racks.length * (RACK.wide + RACK.gap) - RACK.gap)));
        const loose = drawsZone && zone.loose.length ? looseHeight(zone.loose.length, Math.floor((width - 2 * PAD) / CELL)) + 1 : 0;
        let down = drawsZone ? HEAD + BETWEEN + 1.5 : BETWEEN;
        const placed = rows.map((row) => {
            const top = down;
            down += row.tall + BETWEEN;
            return { ...row, top };
        });
        const height = down - BETWEEN + PAD + loose;
        wide = Math.max(wide, width);
        return { zone, drawsZone, placed, width, height };
    });
    const leftWide = left.length ? 10 : 0;
    const middleX = leftWide ? leftWide + 2 : 0;
    blocks.forEach((block) => {
        if (block.drawsZone) {
            boxes[block.zone.key] = { x: middleX, y, w: wide, h: block.height };
        }
        block.placed.forEach((row) =>
            row.racks.forEach((rack, index) => (boxes[rack.key] = { x: middleX + PAD + index * (RACK.wide + RACK.gap), y: y + row.top, w: RACK.wide, h: row.tall }))
        );
        y += block.height + 2;
    });
    const middleTall = Math.max(0, y - 2);

    // the left: zones that are only a floor area
    y = 0;
    left.forEach((zone) => {
        const tall = Math.max(7, HEAD + 2.5 + looseHeight(zone.loose.length, 8));
        boxes[zone.key] = { x: 0, y, w: 10, h: tall };
        y += tall + 2;
    });
    const leftTall = Math.max(0, y - 2);

    // the right: staging as columns the height of the floor, then the docks
    const docks = structure.docks.filter((dock) => has(dock.key));
    const floorTall = Math.max(leftTall, middleTall, right.length || docks.length ? 12 : 0);
    let x = middleX + (blocks.length ? wide + 2 : 0);
    if (right.length) {
        const share = (floorTall - 2 * (right.length - 1)) / right.length;
        y = 0;
        right.forEach((zone) => {
            const tall = Math.max(7, share, HEAD + 2.5 + looseHeight(zone.loose.length, 6));
            boxes[zone.key] = { x, y, w: 8, h: tall };
            y += tall + 2;
        });
        x += 10;
    }
    const perColumn = Math.max(1, Math.floor((Math.max(floorTall, 30) + 1.5) / 7.5));
    docks.forEach((dock, index) => (boxes[dock.key] = { x: x + Math.floor(index / perColumn) * 6.5, y: (index % perColumn) * 7.5, w: 5, h: 6 }));

    Object.values(boxes).forEach((box) => Object.assign(box, { x: round(box.x + at.x), y: round(box.y + at.y), w: round(box.w), h: round(box.h) }));
    return boxes;
}

const boundsOf = (boxes) => {
    if (!boxes.length) {
        return null;
    }
    const x = Math.min(...boxes.map((box) => box.x));
    const y = Math.min(...boxes.map((box) => box.y));
    return { x, y, w: Math.max(...boxes.map((box) => box.x + box.w)) - x, h: Math.max(...boxes.map((box) => box.y + box.h)) - y };
};

/**
 * The floor of one warehouse as a plan to scale: zones as areas, racks with their locations in them, and the docks.
 * It is drawn from the structure until somebody draws it; in Edit plan the shapes are moved, sized and saved.
 * Colours, the location picked and what can be done with it are the heat grid's.
 */
export default class BinLocationPlanComponent extends BinLocationFloorComponent {
    /** `view` or `edit` */
    @tracked plan = 'view';
    @tracked tool = 'move';
    /** What is picked: `{ kind: 'zone' | 'rack' | 'dock' | 'loc', ref }` */
    @tracked picked = null;
    /** While editing: every shape's box by key, and the keys that are not part of the drawing. */
    @tracked draft = {};
    @tracked undrawn = [];
    @tracked steps = [];
    @tracked isDirty = false;
    /** Pixels to a metre, and where the plan's corner is in the canvas. */
    @tracked zoom = 10;
    @tracked panX = 24;
    @tracked panY = 24;
    @tracked rubber = null;
    @tracked query = '';
    @tracked isFinding = false;
    @tracked pulse = null;

    canvas = null;
    gesture = null;
    wasDrag = false;
    downOn = null;
    fitted = null;

    setCanvas = (element) => {
        this.canvas = element;
    };

    load = async () => {
        this.loadError = null;
        const body = await this.read('body', () => this.api.get('bin-locations/floor-plan', { warehouse: this.list.state.warehouse }));
        if (!body || this.isDestroying) {
            return;
        }
        if (this.fitted !== (body.warehouse?.uuid ?? 'none')) {
            this.fitted = body.warehouse?.uuid ?? 'none';
            this.leave();
            this.choose(null);
            requestAnimationFrame(() => !this.isDestroying && this.fit());
        } else if (this.picked && !this.structure.byKey.has(this.pickedKey) && !this.one) {
            this.choose(null);
        }
    };

    get isEditing() {
        return this.plan === 'edit';
    }

    get views() {
        return [
            { id: 'floor', label: this.intl.t('pallet.ui.floorplan.heat-grid') },
            { id: 'plan', label: this.intl.t('pallet.ui.floorplan.drawn-plan') },
        ];
    }

    get tools() {
        return [
            { id: 'move', icon: 'move', label: this.intl.t('pallet.ui.floorplan.move-and-resize-any-shape') },
            { id: 'rack', icon: 'grid', label: this.intl.t('pallet.ui.floorplan.racks-only') },
            { id: 'zone', icon: 'layers', label: this.intl.t('pallet.ui.floorplan.zones-only') },
            { id: 'dock', icon: 'door', label: this.intl.t('pallet.ui.floorplan.docks-only') },
            { id: 'draw', icon: 'pencil', label: this.intl.t('pallet.ui.floorplan.draw-the-picked-shape-drag-a') },
            { id: 'remove', icon: 'trash', label: this.intl.t('pallet.ui.floorplan.take-a-shape-out-of-the') },
        ].map((tool) => ({ ...tool, isOn: tool.id === this.tool }));
    }

    /* ── What there is to draw ──────────────────────────────────────────── */

    @cached
    get structure() {
        const { zones = [], locations = [], docks = [] } = this.body ?? {};
        const racks = new Map();
        const loose = new Map();
        locations.forEach((row) => {
            const zone = row.zone?.uuid ?? 'none';
            if (row.rack) {
                const ref = `${zone}|${row.aisle ?? ''}|${row.rack}`;
                racks.set(ref, [...(racks.get(ref) ?? []), row]);
            } else {
                loose.set(zone, [...(loose.get(zone) ?? []), row]);
            }
        });
        const rackList = [...racks].map(([ref, rows]) => ({
            key: `rack:${ref}`,
            kind: 'rack',
            ref,
            zoneRef: ref.split('|')[0],
            aisle: rows[0].aisle ?? '',
            rack: rows[0].rack,
            name: this.rackOf(rows[0]),
            rows: rows.sort((one, other) => inOrder(other.shelf, one.shelf) || inOrder(one.name, other.name)),
        }));
        const hasNone = locations.some((row) => !row.zone);
        const zoneList = [...zones, ...(hasNone ? [{ uuid: 'none', code: this.intl.t('pallet.ui.floorplan.no-zone'), type: null, isNone: true }] : [])].map((zone) => ({
            key: `zone:${zone.uuid}`,
            kind: 'zone',
            ref: zone.uuid,
            zone,
            type: zone.type,
            loose: loose.get(zone.uuid) ?? [],
            racks: rackList.filter((rack) => rack.zoneRef === zone.uuid).sort((one, other) => inOrder(one.aisle, other.aisle) || inOrder(one.rack, other.rack)),
        }));
        const dockList = docks.map((dock) => ({ key: `dock:${dock.uuid}`, kind: 'dock', ref: dock.uuid, dock }));
        const byKey = new Map([...zoneList, ...rackList, ...dockList].map((thing) => [thing.key, thing]));
        return { zones: zoneList, racks: rackList, docks: dockList, byKey };
    }

    /** What was saved, by key. */
    @cached
    get saved() {
        return Object.fromEntries((this.body?.plan?.shapes ?? []).map(({ kind, ref, x, y, w, h }) => [`${kind}:${ref}`, { x, y, w, h }]));
    }

    /** Every shape's box: what was drawn, and the rest laid out from the structure below it. */
    @cached
    get boxes() {
        const base = this.isEditing ? this.draft : this.saved;
        const keys = [...this.structure.byKey.keys()];
        const known = Object.fromEntries(keys.filter((key) => base[key]).map((key) => [key, base[key]]));
        const missing = keys.filter((key) => !base[key]);
        if (!missing.length) {
            return known;
        }
        if (missing.length === keys.length) {
            return layOut(this.structure);
        }
        const drawn = boundsOf(Object.values(known));
        return { ...known, ...layOut(this.structure, new Set(missing), { x: drawn.x, y: drawn.y + drawn.h + 3 }) };
    }

    /** The keys laid out from the structure rather than drawn. */
    @cached
    get loose() {
        const keys = [...this.structure.byKey.keys()];
        return new Set(this.isEditing ? keys.filter((key) => !this.draft[key] || this.undrawn.includes(key)) : keys.filter((key) => !this.saved[key]));
    }

    get rubberStyle() {
        return this.boxStyle(this.rubber);
    }

    get hasDrawing() {
        return Boolean(this.body?.plan?.shapes.length);
    }

    /** A plan nobody saved yet can be saved as it is laid out. */
    get canSave() {
        return this.isDirty || !this.hasDrawing;
    }

    get showsLooseKey() {
        return this.isEditing || (!this.isAllAutomatic && this.loose.size > 0);
    }

    get isAllAutomatic() {
        return this.loose.size === this.structure.byKey.size;
    }

    get pickedKey() {
        return this.picked && this.picked.kind !== 'loc' ? `${this.picked.kind}:${this.picked.ref}` : null;
    }

    boxStyle(box, more = '') {
        return htmlSafe(`--pk-fp-x: ${box.x}; --pk-fp-y: ${box.y}; --pk-fp-w: ${box.w}; --pk-fp-h: ${box.h}${more}`);
    }

    /** What the canvas shows. Zoom and pan are not read here: they are two variables on the canvas. */
    @cached
    get drawn() {
        const { boxes, loose, pickedKey } = this;
        const shape = (thing, more) => ({
            key: thing.key,
            kind: thing.kind,
            isLoose: !this.isAllAutomatic && loose.has(thing.key),
            isOn: thing.key === pickedKey,
            isPulse: thing.key === this.pulse,
            hasHandles: this.isEditing && thing.key === pickedKey,
            ...more,
        });
        const zones = this.structure.zones.map((thing) =>
            shape(thing, {
                style: this.boxStyle(boxes[thing.key]),
                name: this.zoneCode(thing.zone.isNone ? null : thing.zone),
                tone: thing.type ?? 'none',
                note: [
                    thing.type ? this.f.label(thing.type) : null,
                    thing.racks.length ? this.intl.t('pallet.ui.floorplan.count-racks', { count: thing.racks.length }) : null,
                    this.f.num(thing.loose.length + thing.racks.reduce((sum, rack) => sum + rack.rows.length, 0)),
                ]
                    .filter((part) => part !== null)
                    .join(' · '),
                cells: thing.loose.map((row) => this.cellOf(row)),
            })
        );
        const racks = this.structure.racks.map((thing) =>
            shape(thing, {
                style: this.boxStyle(boxes[thing.key], `; --pk-fp-n: ${thing.rows.length}`),
                name: thing.rack,
                tip: this.intl.t('pallet.ui.floorplan.rack-name', { name: thing.name }),
                cells: thing.rows.map((row) => this.cellOf(row)),
            })
        );
        const docks = this.structure.docks.map((thing) =>
            shape(thing, {
                style: this.boxStyle(boxes[thing.key]),
                name: thing.dock.number,
                note: this.directionOf(thing.dock.direction),
                isOff: !['available', 'active', 'occupied'].includes(thing.dock.status),
            })
        );
        // an aisle is named over the first of its racks
        const aisles = new Map();
        this.structure.racks.forEach((rack) => {
            const id = `${rack.zoneRef}|${rack.aisle}`;
            const box = boxes[rack.key];
            const at = aisles.get(id);
            if (!at || box.y < at.y - 0.01 || (Math.abs(box.y - at.y) <= 0.01 && box.x < at.x)) {
                aisles.set(id, { x: box.x, y: box.y, rack });
            }
        });
        const labels = [...aisles].map(([id, at]) => {
            const zone = this.structure.byKey.get(`zone:${at.rack.zoneRef}`);
            const type = zone?.type ? this.f.label(zone.type).toLowerCase() : null;
            return {
                id,
                style: htmlSafe(`--pk-fp-x: ${at.x}; --pk-fp-y: ${at.y}`),
                text: [at.rack.aisle ? this.intl.t('pallet.ui.floorplan.aisle-aisle', { aisle: at.rack.aisle }) : this.intl.t('pallet.ui.floorplan.no-aisle'), type]
                    .filter(Boolean)
                    .join(' · '),
            };
        });
        return { shapes: [...zones, ...racks, ...docks], labels };
    }

    directionOf = (direction) => ({ inbound: this.intl.t('pallet.ui.floorplan.in'), outbound: this.intl.t('pallet.ui.floorplan.out') })[direction] ?? this.intl.t('pallet.ui.floorplan.both');

    get counts() {
        const { zones, racks, docks, byKey } = this.structure;
        return {
            zones: zones.filter((zone) => !zone.zone.isNone).length,
            racks: racks.length,
            docks: docks.length,
            locations: this.body.locations.length,
            shapes: byKey.size,
            drawn: byKey.size - this.loose.size,
        };
    }

    /** One line under the canvas that says what the plan is. */
    get says() {
        const { plan } = this.body;
        if (this.isAllAutomatic) {
            return this.intl.t('pallet.ui.floorplan.laid-out-automatically-from-zone-aisle');
        }
        const when = plan.saved_at ? this.f.when(plan.saved_at) : null;
        const drawn =
            plan.saved_by && when
                ? this.intl.t('pallet.ui.floorplan.drawn-plan-saved-when-by-name', { when, name: plan.saved_by })
                : when
                  ? this.intl.t('pallet.ui.floorplan.drawn-plan-saved-when', { when })
                  : this.intl.t('pallet.ui.floorplan.drawn-plan-2');
        return this.loose.size ? `${drawn} ${this.intl.t('pallet.ui.floorplan.count-shapes-are-not-drawn-yet', { count: this.loose.size })}` : drawn;
    }

    /** The same line while the plan is being edited. */
    get editSays() {
        if (this.isDirty) {
            return this.intl.t('pallet.ui.floorplan.changes-not-saved-yet');
        }
        return this.hasDrawing ? this.intl.t('pallet.ui.floorplan.nothing-changed-yet') : this.intl.t('pallet.ui.floorplan.saving-keeps-this-layout-as');
    }

    /* ── Zoom and pan ───────────────────────────────────────────────────── */

    get canvasStyle() {
        return htmlSafe(`--pk-fp-z: ${this.zoom}px; --pk-fp-zn: ${this.zoom}; --pk-fp-px: ${this.panX}px; --pk-fp-py: ${this.panY}px`);
    }

    get zoomText() {
        return this.intl.t('pallet.ui.floorplan.count-px-to-a-metre', { count: Math.round(this.zoom) });
    }

    get scale() {
        const metres = [1, 2, 5, 10, 20, 50, 100, 200].find((step) => step * this.zoom >= 48) ?? 500;
        return { text: this.intl.t('pallet.ui.floorplan.count-m', { count: metres }), style: htmlSafe(`width: ${Math.round(metres * this.zoom)}px`) };
    }

    zoomAt(x, y, zoom) {
        const next = clamp(zoom, ...ZOOM);
        this.panX = x - ((x - this.panX) / this.zoom) * next;
        this.panY = y - ((y - this.panY) / this.zoom) * next;
        this.zoom = next;
    }

    zoomBy = (factor) => {
        const { width = 0, height = 0 } = this.canvas?.getBoundingClientRect() ?? {};
        this.zoomAt(width / 2, height / 2, this.zoom * factor);
    };

    fit = () => {
        const bounds = boundsOf(Object.values(this.boxes));
        const { width = 0, height = 0 } = this.canvas?.getBoundingClientRect() ?? {};
        if (!bounds || !width || !height) {
            return;
        }
        const zoom = clamp(Math.min((width - 56) / bounds.w, (height - 72) / bounds.h), ZOOM[0], 28);
        this.zoom = zoom;
        this.panX = (width - bounds.w * zoom) / 2 - bounds.x * zoom;
        this.panY = Math.max(28, (height - bounds.h * zoom) / 2) - bounds.y * zoom;
    };

    wheel = (event) => {
        event.preventDefault();
        const frame = this.canvas.getBoundingClientRect();
        this.zoomAt(event.clientX - frame.left, event.clientY - frame.top, this.zoom * Math.exp(-clamp(event.deltaY, -50, 50) * 0.006));
    };

    /** Brings a box to the middle of the canvas, close enough to read. */
    show(box, zoom) {
        const { width = 0, height = 0 } = this.canvas?.getBoundingClientRect() ?? {};
        this.zoom = clamp(Math.max(this.zoom, zoom), ...ZOOM);
        this.panX = width / 2 - (box.x + box.w / 2) * this.zoom;
        this.panY = height / 2 - (box.y + box.h / 2) * this.zoom;
    }

    /* ── Picking ────────────────────────────────────────────────────────── */

    choose(picked) {
        this.picked = picked;
        this.pick(picked?.kind === 'loc' ? this.body?.locations.find((row) => row.uuid === picked.ref) : null);
    }

    chooseKey = (key) => {
        const thing = this.structure.byKey.get(key);
        this.choose(thing ? { kind: thing.kind, ref: thing.ref } : null);
    };

    chooseLocation = (row) => this.choose({ kind: 'loc', ref: row.uuid });

    /** The shape the picked location is in. */
    keyOf(row) {
        const zone = row.zone?.uuid ?? 'none';
        return row.rack ? `rack:${zone}|${row.aisle ?? ''}|${row.rack}` : `zone:${zone}`;
    }

    /** What is picked, as the side panel says it. */
    get about() {
        const thing = this.pickedKey ? this.structure.byKey.get(this.pickedKey) : null;
        if (!thing) {
            return null;
        }
        const box = this.boxes[thing.key];
        const isLoose = this.loose.has(thing.key);
        const rows = thing.kind === 'zone' ? [...thing.loose, ...thing.racks.flatMap((rack) => rack.rows)] : (thing.rows ?? []);
        const level = this.levelOf(rows);
        const zone = thing.kind === 'rack' ? this.structure.byKey.get(`zone:${thing.zoneRef}`) : thing;
        return {
            ...thing,
            box,
            isLoose,
            title: thing.kind === 'zone' ? this.zoneCode(thing.zone.isNone ? null : thing.zone) : thing.kind === 'rack' ? thing.name : thing.dock.number,
            shape: isLoose
                ? this.intl.t('pallet.ui.floorplan.placed-automatically')
                : this.intl.t('pallet.ui.floorplan.rectangle-wide-deep-m', { wide: this.f.num(box.w), deep: this.f.num(box.h) }),
            racks:
                thing.kind === 'zone' && thing.racks.length
                    ? this.intl.t('pallet.ui.floorplan.drawn-of-count', { drawn: thing.racks.filter((rack) => !this.loose.has(rack.key)).length, count: thing.racks.length })
                    : null,
            count: rows.length,
            level,
            tone: this.levelTone(level),
            text: this.f.pct(level === null ? null : Math.round(level)),
            cold: thing.kind === 'zone' ? this.rangeOf(thing.zone) : null,
            zoneName: thing.kind === 'rack' ? this.zoneCode(zone?.zone && !zone.zone.isNone ? zone.zone : null) : null,
            zoneKey: thing.kind === 'rack' ? zone?.key : null,
            shelves: thing.kind === 'rack' ? new Set(thing.rows.map((row) => row.shelf)).size : null,
            rows:
                thing.kind === 'rack'
                    ? thing.rows.map((row) => ({
                          row,
                          name: row.name,
                          text: row.state === 'blocked' ? this.stateName('blocked') : row.level === null ? this.f.num(row.on_hand) : this.f.pct(Math.round(row.level)),
                          tone: row.state === 'blocked' || row.level > 100 ? 'pk-t-crit' : '',
                      }))
                    : [],
            direction: thing.kind === 'dock' ? this.directionOf(thing.dock.direction) : null,
        };
    }

    /** The rack or zone the picked location stands in. */
    get home() {
        const thing = this.one ? this.structure.byKey.get(this.keyOf(this.one)) : null;
        return thing
            ? { key: thing.key, name: thing.kind === 'rack' ? this.intl.t('pallet.ui.floorplan.rack-name', { name: thing.name }) : this.zoneCode(thing.zone.isNone ? null : thing.zone) }
            : null;
    }

    openZone = () => this.list.openZone(this.about.zone);
    openDocks = () => this.openRoute('facilities.warehouses.index.details', this.body.warehouse.public_id, { queryParams: { tab: 'docks' } });

    /* ── Finding ────────────────────────────────────────────────────────── */

    get matches() {
        const query = this.query.trim().toLowerCase();
        if (!query) {
            return [];
        }
        const fits = (...words) =>
            words.some((word) =>
                String(word ?? '')
                    .toLowerCase()
                    .includes(query)
            );
        const { zones, racks, docks } = this.structure;
        return [
            ...zones
                .filter((zone) => fits(zone.zone.code, zone.zone.name))
                .map((zone) => ({ id: zone.key, key: zone.key, name: this.zoneCode(zone.zone.isNone ? null : zone.zone), note: this.intl.t('pallet.ui.floorplan.zone') })),
            ...racks.filter((rack) => fits(rack.name)).map((rack) => ({ id: rack.key, key: rack.key, name: rack.name, note: this.intl.t('pallet.ui.floorplan.rack') })),
            ...docks.filter((dock) => fits(dock.dock.number)).map((dock) => ({ id: dock.key, key: dock.key, name: dock.dock.number, note: this.intl.t('pallet.ui.floorplan.dock') })),
            ...this.body.locations.filter((row) => fits(row.name, row.barcode)).map((row) => ({ id: row.uuid, row, name: row.name, note: this.intl.t('pallet.ui.floorplan.location') })),
        ]
            .sort(
                (one, other) =>
                    Number(other.name.toLowerCase() === query) - Number(one.name.toLowerCase() === query) ||
                    Number(other.name.toLowerCase().startsWith(query)) - Number(one.name.toLowerCase().startsWith(query))
            )
            .slice(0, 8);
    }

    search = (event) => {
        this.query = event.target.value;
        this.isFinding = true;
    };

    searchKey = (event) => {
        if (event.key === 'Enter' && this.matches.length) {
            this.jump(this.matches[0]);
        } else if (event.key === 'Escape') {
            this.isFinding = false;
        }
    };

    closeSearch = () => {
        this.isFinding = false;
    };

    jump = (match) => {
        const key = match.key ?? this.keyOf(match.row);
        if (match.row) {
            this.chooseLocation(match.row);
        } else {
            this.chooseKey(key);
        }
        this.show(this.boxes[key], match.row ? 22 : 9);
        this.isFinding = false;
        this.query = '';
        this.pulse = key;
        setTimeout(() => !this.isDestroying && this.pulse === key && (this.pulse = null), 1800);
    };

    /* ── Editing ────────────────────────────────────────────────────────── */

    get editNote() {
        return this.body?.refusal ?? null;
    }

    setPlan = async (plan) => {
        if (plan === this.plan) {
            return;
        }
        if (plan === 'edit') {
            const loose = [...this.loose];
            this.draft = { ...this.boxes };
            this.undrawn = this.isAllAutomatic ? [] : loose;
            this.steps = [];
            this.isDirty = false;
            this.tool = 'move';
            this.error = null;
            if (this.picked?.kind === 'loc') {
                this.choose(null);
            }
            this.plan = 'edit';
            this.refit();
        } else if (
            !this.isDirty ||
            (await this.flow.confirm({
                title: this.intl.t('pallet.ui.floorplan.leave-without-saving-the-plan'),
                body: this.intl.t('pallet.ui.floorplan.what-you-moved-since-the-last'),
                accept: this.intl.t('pallet.ui.floorplan.leave'),
                danger: true,
            }))
        ) {
            this.leave();
            this.refit();
        }
    };

    /** The canvas changes width with the tools beside it. */
    refit() {
        requestAnimationFrame(() => !this.isDestroying && this.fit());
    }

    leave() {
        this.plan = 'view';
        this.draft = {};
        this.undrawn = [];
        this.steps = [];
        this.isDirty = false;
        this.rubber = null;
        this.error = null;
    }

    setTool = (tool) => {
        this.tool = tool;
    };

    /** Puts boxes into the drawing, remembering what was there for Undo. */
    commit(boxes, undrawn = this.undrawn.filter((key) => !boxes[key])) {
        this.steps = [...this.steps.slice(-39), { draft: this.draft, undrawn: this.undrawn }];
        this.draft = { ...this.draft, ...boxes };
        this.undrawn = undrawn;
        this.isDirty = true;
        this.error = null;
    }

    undo = () => {
        const last = this.steps[this.steps.length - 1];
        if (last) {
            this.draft = last.draft;
            this.undrawn = last.undrawn;
            this.steps = this.steps.slice(0, -1);
            this.isDirty = true;
        }
    };

    /** Takes a shape out of the drawing: after a save it is laid out from the structure again. */
    undraw = (key = this.pickedKey) => {
        if (key && !this.undrawn.includes(key)) {
            this.commit({}, [...this.undrawn, key]);
        }
    };

    /** Width and depth change places. */
    turn = () => {
        const box = this.draft[this.pickedKey];
        if (box) {
            this.commit({ [this.pickedKey]: { ...box, w: box.h, h: box.w } });
        }
    };

    setSide = (side, event) => {
        const box = this.draft[this.pickedKey];
        const value = Number(event.target.value);
        if (box && event.target.value !== '' && Number.isFinite(value)) {
            this.commit({ [this.pickedKey]: { ...box, [side]: round(side === 'w' || side === 'h' ? clamp(value, SMALLEST, 1000) : clamp(value, -2000, 2000)) } });
        }
    };

    layOutAgain = async () => {
        if (
            await this.flow.confirm({
                title: this.intl.t('pallet.ui.floorplan.lay-the-whole-plan-out-again'),
                body: this.intl.t('pallet.ui.floorplan.every-shape-goes-back-to-where'),
                accept: this.intl.t('pallet.ui.floorplan.lay-out-again'),
            })
        ) {
            this.commit(layOut(this.structure), []);
            requestAnimationFrame(() => !this.isDestroying && this.fit());
        }
    };

    save = async () => {
        const shapes = [...this.structure.byKey.values()]
            .filter((thing) => this.draft[thing.key] && !this.undrawn.includes(thing.key))
            .map((thing) => ({ kind: thing.kind, ref: thing.ref, ...this.draft[thing.key] }));
        const saved = await this.act('save', () => this.api.put(`warehouses/${this.body.warehouse.uuid}/floor-plan`, { shapes }));
        if (saved && !this.isDestroying) {
            this.leave();
            await this.load();
            this.refit();
            this.flow.toast({
                text: saved.dropped ? this.intl.t('pallet.ui.floorplan.floor-plan-saved-count-shapes-left', { count: saved.dropped }) : this.intl.t('pallet.ui.floorplan.floor-plan-saved'),
            });
        }
    };

    removeDrawing = async () => {
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.floorplan.delete-the-drawn-plan'),
            body: this.intl.t('pallet.ui.floorplan.the-floor-of-name-goes-back', { name: this.body.warehouse.name }),
            accept: this.intl.t('pallet.ui.floorplan.delete-the-drawing'),
            danger: true,
            icon: 'trash',
        });
        if (sure && (await this.act('remove', () => this.api.delete(`warehouses/${this.body.warehouse.uuid}/floor-plan`))) && !this.isDestroying) {
            this.leave();
            await this.load();
            this.fit();
            this.flow.toast({ text: this.intl.t('pallet.ui.floorplan.drawn-plan-deleted') });
        }
    };

    /* ── The pointer ────────────────────────────────────────────────────── */

    elementOf(key) {
        return this.canvas?.querySelector(`[data-key="${CSS.escape(key)}"]`) ?? null;
    }

    /** The topmost shape under the pointer that the tool takes. */
    shapeAt(event) {
        const kinds = { rack: ['rack'], zone: ['zone'], dock: ['dock'] }[this.tool] ?? ['dock', 'rack', 'zone'];
        const under = document.elementsFromPoint(event.clientX, event.clientY).map((element) => element.closest?.('[data-key]'));
        return under.find((element) => element && this.canvas.contains(element) && kinds.includes(element.dataset.kind))?.dataset.key ?? null;
    }

    toPlan(event) {
        const frame = this.canvas.getBoundingClientRect();
        return { x: (event.clientX - frame.left - this.panX) / this.zoom, y: (event.clientY - frame.top - this.panY) / this.zoom };
    }

    down = (event) => {
        if (event.button !== 0 || event.target.closest('[data-fp-ui]')) {
            return;
        }
        this.wasDrag = false;
        this.downOn = event.target.closest('[data-key]') ? 'shape' : 'floor';
        const gesture = { kind: 'pan', id: event.pointerId, x: event.clientX, y: event.clientY, panX: this.panX, panY: this.panY, moved: false };
        if (this.isEditing) {
            const handle = event.target.closest('[data-handle]')?.dataset.handle;
            const key = handle ? this.pickedKey : this.shapeAt(event);
            if (this.tool === 'draw' && this.pickedKey && !handle) {
                Object.assign(gesture, { kind: 'draw', key: this.pickedKey, from: this.toPlan(event) });
            } else if (key && this.tool === 'remove') {
                this.chooseKey(key);
                this.undraw(key);
                return;
            } else if (key) {
                if (key !== this.pickedKey) {
                    this.chooseKey(key);
                }
                const box = this.boxes[key];
                const thing = this.structure.byKey.get(key);
                // a zone takes the racks standing in it along
                const inside = (other) =>
                    other.x + other.w / 2 >= box.x && other.x + other.w / 2 <= box.x + box.w && other.y + other.h / 2 >= box.y && other.y + other.h / 2 <= box.y + box.h;
                const along = !handle && thing.kind === 'zone' ? thing.racks.filter((rack) => inside(this.boxes[rack.key])).map((rack) => rack.key) : [];
                Object.assign(gesture, {
                    kind: handle ? 'size' : 'move',
                    handle,
                    keys: [key, ...along],
                    boxes: Object.fromEntries([key, ...along].map((one) => [one, this.boxes[one]])),
                    now: null,
                });
            }
        }
        this.gesture = gesture;
    };

    moved = (event) => {
        const gesture = this.gesture;
        if (!gesture || event.pointerId !== gesture.id) {
            return;
        }
        const [dx, dy] = [event.clientX - gesture.x, event.clientY - gesture.y];
        if (!gesture.moved && Math.hypot(dx, dy) < 4) {
            return;
        }
        if (!gesture.moved) {
            gesture.moved = true;
            this.wasDrag = true;
            try {
                this.canvas.setPointerCapture(gesture.id);
            } catch {
                // the pointer has gone already
            }
        }
        if (gesture.kind === 'pan') {
            this.panX = gesture.panX + dx;
            this.panY = gesture.panY + dy;
        } else if (gesture.kind === 'draw') {
            const to = this.toPlan(event);
            const [x, y] = [snap(Math.min(gesture.from.x, to.x)), snap(Math.min(gesture.from.y, to.y))];
            this.rubber = { x, y, w: Math.max(SMALLEST, snap(Math.max(gesture.from.x, to.x)) - x), h: Math.max(SMALLEST, snap(Math.max(gesture.from.y, to.y)) - y) };
        } else {
            const [mx, my] = [snap(dx / this.zoom), snap(dy / this.zoom)];
            gesture.now = Object.fromEntries(
                gesture.keys.map((key) => [
                    key,
                    gesture.kind === 'move'
                        ? { ...gesture.boxes[key], x: round(gesture.boxes[key].x + mx), y: round(gesture.boxes[key].y + my) }
                        : this.sized(gesture.boxes[key], gesture.handle, mx, my),
                ])
            );
            // the shapes follow the pointer themselves; the drawing takes them when it lets go
            Object.entries(gesture.now).forEach(([key, box]) => {
                const element = this.elementOf(key);
                ['x', 'y', 'w', 'h'].forEach((side) => element?.style.setProperty(`--pk-fp-${side}`, box[side]));
            });
        }
    };

    sized(box, handle, mx, my) {
        let { x, y, w, h } = box;
        if (handle.includes('e')) {
            w = Math.max(SMALLEST, w + mx);
        }
        if (handle.includes('s')) {
            h = Math.max(SMALLEST, h + my);
        }
        if (handle.includes('w')) {
            const by = Math.min(mx, w - SMALLEST);
            x += by;
            w -= by;
        }
        if (handle.includes('n')) {
            const by = Math.min(my, h - SMALLEST);
            y += by;
            h -= by;
        }
        return { x: round(x), y: round(y), w: round(w), h: round(h) };
    }

    up = (event) => {
        const gesture = this.gesture;
        if (!gesture || event.pointerId !== gesture.id) {
            return;
        }
        this.gesture = null;
        if (this.canvas.hasPointerCapture?.(gesture.id)) {
            this.canvas.releasePointerCapture(gesture.id);
        }
        if (gesture.kind === 'draw' && this.rubber) {
            this.commit({ [gesture.key]: this.rubber });
            this.rubber = null;
            this.tool = 'move';
        } else if (gesture.now && event.type !== 'pointercancel') {
            this.commit(gesture.now);
        } else if (gesture.now) {
            gesture.keys.forEach((key) => ['x', 'y', 'w', 'h'].forEach((side) => this.elementOf(key)?.style.setProperty(`--pk-fp-${side}`, gesture.boxes[key][side])));
        }
    };

    clicked = (event) => {
        if (this.wasDrag || event.target.closest('[data-fp-ui]')) {
            this.wasDrag = false;
            return;
        }
        if (this.isEditing) {
            if (this.downOn === 'floor' && !event.target.closest('[data-key]') && this.tool !== 'draw') {
                this.choose(null);
            }
            return;
        }
        const cell = event.target.closest('[data-loc]');
        const row = cell && this.body.locations.find((one) => one.uuid === cell.dataset.loc);
        if (row) {
            this.chooseLocation(row);
        } else {
            this.chooseKey(event.target.closest('[data-key]')?.dataset.key);
        }
    };

    opened = (event) => {
        if (this.isEditing) {
            return;
        }
        const cell = event.target.closest('[data-loc]');
        const row = cell && this.body.locations.find((one) => one.uuid === cell.dataset.loc);
        const thing = this.structure.byKey.get(event.target.closest('[data-key]')?.dataset.key);
        if (row) {
            this.list.open(row);
        } else if (thing?.kind === 'zone' && !thing.zone.isNone) {
            this.list.openZone(thing.zone);
        }
    };

    pressed = (event) => {
        if (event.target.closest('input, textarea, select')) {
            return;
        }
        const { key } = event;
        const arrows = { ArrowLeft: [-SNAP, 0], ArrowRight: [SNAP, 0], ArrowUp: [0, -SNAP], ArrowDown: [0, SNAP] };
        if (key === '+' || key === '=') {
            this.zoomBy(1.25);
        } else if (key === '-') {
            this.zoomBy(0.8);
        } else if (key === '0') {
            this.fit();
        } else if (key === 'Escape') {
            this.choose(null);
        } else if (this.isEditing && (event.metaKey || event.ctrlKey) && key.toLowerCase() === 'z') {
            this.undo();
        } else if (this.isEditing && this.pickedKey && arrows[key]) {
            const box = this.draft[this.pickedKey];
            this.commit({ [this.pickedKey]: { ...box, x: round(box.x + arrows[key][0]), y: round(box.y + arrows[key][1]) } });
        } else if (this.isEditing && this.pickedKey && (key === 'Delete' || key === 'Backspace')) {
            this.undraw();
        } else {
            return;
        }
        event.preventDefault();
    };

    /** The shapes that are not in the drawing, to pick and draw. */
    get waiting() {
        return this.undrawn
            .map((key) => this.structure.byKey.get(key))
            .filter(Boolean)
            .map((thing) => ({
                key: thing.key,
                isOn: thing.key === this.pickedKey,
                name: thing.kind === 'zone' ? this.zoneCode(thing.zone.isNone ? null : thing.zone) : thing.kind === 'rack' ? thing.name : thing.dock.number,
                note: { zone: this.intl.t('pallet.ui.floorplan.zone'), rack: this.intl.t('pallet.ui.floorplan.rack'), dock: this.intl.t('pallet.ui.floorplan.dock') }[thing.kind],
            }));
    }

    goView = (view) => this.list.goMode(view);
}
