import PkComponent, { tracked } from '../../utils/pk-component';
import { blockLocation, editLocation, editZone, generateLocations, mergeLocation, moveContents } from '../../utils/pk-open';

const TONES = { receiving: 'pk-ok', pick: 'pk-info', bulk: 'pk-vio', staging: 'pk-sky', dock: 'pk-neu', quarantine: 'pk-crit', returns: 'pk-warn', storage: 'pk-neu' };
const MOST = 300;

/**
 * How a warehouse is divided: a tree of zones, aisles, racks and locations beside the tables of what is picked in it.
 * Everything is worked out from one read (`warehouses/{id}/structure`), so what a level means is decided in one place.
 * With `@isFloor` it shows the floor alone.
 */
export default class WarehouseTabStructureComponent extends PkComponent {
    @tracked body = null;
    @tracked open = { root: true };
    @tracked scope = {};
    @tracked type = null;
    @tracked state = null;
    @tracked query = '';
    @tracked mode = 'rack';
    @tracked picked = [];
    @tracked most = MOST;

    constructor() {
        super(...arguments);
        // a QR code on a label leads to its location
        const { find } = this.args.doc.args.controller ?? {};
        if (find) {
            this.query = find;
        }
        this.load();
        this.listen(['locations', 'stock'], () => this.load());
    }

    load = () => this.read('body', () => this.api.get(`warehouses/${this.doc.id}/structure`));

    get doc() {
        return this.args.doc;
    }

    /* ── What is there ──────────────────────────────────────────────────── */

    toneOf = (type) => TONES[type] ?? 'pk-neu';

    get all() {
        return this.body.locations.map((place) => {
            const level = place.capacity > 0 ? (place.on_hand / place.capacity) * 100 : null;
            return {
                ...place,
                shelf: place.level,
                level,
                text: this.f.pct(level),
                tone: level > 100 ? 'pk-crit' : level > 90 ? 'pk-warn' : '',
                rackName: place.rack ? [place.aisle, place.rack].filter(Boolean).join('-') : null,
            };
        });
    }

    get live() {
        return this.all.filter((place) => place.state !== 'retired');
    }

    get retired() {
        return this.all.filter((place) => place.state === 'retired');
    }

    get found() {
        const needle = this.query.trim().toLowerCase();
        return this.live.filter((place) => (!this.state || place.state === this.state) && (!needle || `${place.name} ${place.barcode ?? ''}`.toLowerCase().includes(needle)));
    }

    zoneName = (uuid) => {
        const zone = this.body.zones.find((candidate) => candidate.uuid === uuid);
        return zone ? zone.code || zone.name : this.intl.t('pallet.ui.warehousedoc.no-zone');
    };

    get types() {
        const live = this.live;
        return this.body.types
            .map((type) => ({ type, label: this.f.label(type), tone: this.toneOf(type), count: live.filter((place) => place.type === type).length, isOn: this.type === type }))
            .filter((row) => row.count || row.isOn);
    }

    get states() {
        return [
            { id: 'active', label: this.intl.t('pallet.ui.warehousedoc.active') },
            { id: 'empty', label: this.intl.t('pallet.ui.warehousedoc.empty') },
            { id: 'blocked', label: this.intl.t('pallet.ui.warehousedoc.blocked') },
            { id: 'over', label: this.intl.t('pallet.ui.warehousedoc.over-capacity') },
        ];
    }

    stateName = (state) => this.states.find((row) => row.id === state)?.label ?? this.f.label(state);
    stateTone = (state) => ({ active: 'pk-ok pk-dot', over: 'pk-crit', blocked: 'pk-crit pk-dot', empty: 'pk-neu' })[state] ?? 'pk-warn';

    toggleType = (type) => {
        this.type = this.type === type ? null : type;
    };

    /* ── The tree ───────────────────────────────────────────────────────── */

    /** The visible lines of the tree, top to bottom. A search or a status opens every branch that has a match. */
    get lines() {
        const isFinding = Boolean(this.query.trim() || this.state);
        const lines = [];
        const isOpen = (id) => isFinding || Boolean(this.open[id]);
        const add = (id, label, icon, places, depth, scope, more = {}) => {
            lines.push({
                id,
                label,
                icon,
                depth,
                scope,
                count: places.length,
                isOpen: isOpen(id),
                isBranch: true,
                isBlocked: places.some((place) => place.state === 'blocked'),
                isOn: JSON.stringify(scope) === JSON.stringify(this.scope),
                ...more,
            });
            return isOpen(id);
        };
        const by = (places, key) =>
            [...places.reduce((groups, place) => groups.set(place[key] ?? '', [...(groups.get(place[key] ?? '') ?? []), place]), new Map())].sort(([one], [other]) =>
                String(one).localeCompare(String(other), 'en', { numeric: true })
            );
        const leaves = (places, depth) =>
            places.slice(0, 60).forEach((place) =>
                lines.push({
                    id: place.uuid,
                    label: place.name,
                    icon: 'list',
                    depth,
                    place,
                    isMono: true,
                    note: place.level > 100 ? place.text : place.rack && place.shelf ? this.intl.t('pallet.ui.warehousedoc.shelf-level', { level: place.shelf }) : null,
                    isOver: place.level > 100,
                    isBlocked: place.state === 'blocked',
                })
            );

        if (!add('root', this.doc.record.name, 'warehouse', this.found, 0, {})) {
            return lines;
        }
        const zones = [
            ...this.body.zones.map((zone) => ({
                id: zone.uuid,
                label: zone.code && zone.name ? `${zone.code} · ${zone.name}` : zone.code || zone.name,
                places: this.found.filter((place) => place.zone === zone.uuid),
            })),
            { id: 'none', label: this.intl.t('pallet.ui.warehousedoc.no-zone'), places: this.found.filter((place) => !place.zone) },
        ];
        zones
            .filter((zone) => zone.places.length || (!isFinding && zone.id !== 'none'))
            .forEach((zone) => {
                if (!add(zone.id, zone.label, 'layers', zone.places, 1, { zone: zone.id })) {
                    return;
                }
                by(zone.places, 'aisle').forEach(([aisle, inAisle]) => {
                    if (!aisle) {
                        leaves(inAisle, 2);
                        return;
                    }
                    if (!add(`${zone.id}/${aisle}`, this.intl.t('pallet.ui.warehousedoc.aisle-aisle', { aisle }), 'swap', inAisle, 2, { zone: zone.id, aisle })) {
                        return;
                    }
                    by(inAisle, 'rack').forEach(([rack, inRack]) => {
                        if (!rack) {
                            leaves(inRack, 3);
                        } else if (
                            add(`${zone.id}/${aisle}/${rack}`, this.intl.t('pallet.ui.warehousedoc.rack-rack', { rack: `${aisle}-${rack}` }), 'grid', inRack, 3, {
                                zone: zone.id,
                                aisle,
                                rack,
                            })
                        ) {
                            leaves(inRack, 4);
                        }
                    });
                });
            });
        return lines;
    }

    press = (line) => {
        if (line.place) {
            this.editPlace(line.place);
            return;
        }
        const isSame = line.isOn;
        this.scope = line.scope;
        this.open = { ...this.open, [line.id]: isSame ? !line.isOpen : true };
        this.picked = [];
    };

    toggle = (line) => {
        this.open = { ...this.open, [line.id]: !line.isOpen };
    };

    showRetired = () => {
        this.scope = this.scope.retired ? {} : { retired: true };
        this.picked = [];
    };

    /* ── Zones ──────────────────────────────────────────────────────────── */

    get zones() {
        const live = this.live;
        return this.body.zones.map((zone) => {
            const inside = live.filter((place) => place.zone === zone.uuid);
            const used = inside.reduce((sum, place) => sum + place.on_hand, 0);
            const level = zone.capacity > 0 ? (used / zone.capacity) * 100 : null;
            return { ...zone, places: inside.length, used, level, text: this.f.pct(level), tone: level > 100 ? 'pk-crit' : level > 90 ? 'pk-warn' : '', isOn: this.scope.zone === zone.uuid };
        });
    }

    pickZone = (zone) => {
        this.scope = { zone: zone.uuid };
        this.open = { ...this.open, [zone.uuid]: true };
        this.picked = [];
    };

    /* ── Locations ──────────────────────────────────────────────────────── */

    get places() {
        const { zone, aisle, rack, retired } = this.scope;
        const from = retired ? this.retired : this.found;
        return from.filter(
            (place) =>
                (!zone || (zone === 'none' ? !place.zone : place.zone === zone)) &&
                (!aisle || place.aisle === aisle) &&
                (!rack || place.rack === rack) &&
                (!this.type || place.type === this.type)
        );
    }

    get where() {
        const { zone, aisle, rack, retired } = this.scope;
        if (retired) {
            return this.intl.t('pallet.ui.warehousedoc.retired-locations');
        }
        return zone
            ? this.intl.t('pallet.ui.warehousedoc.locations-in-where', {
                  where: [
                      zone === 'none' ? this.intl.t('pallet.ui.warehousedoc.no-zone') : this.zoneName(zone),
                      aisle && this.intl.t('pallet.ui.warehousedoc.aisle-aisle', { aisle }),
                      rack && this.intl.t('pallet.ui.warehousedoc.rack-rack', { rack: `${aisle}-${rack}` }),
                  ]
                      .filter(Boolean)
                      .join(' › '),
              })
            : this.intl.t('pallet.ui.warehousedoc.locations');
    }

    get shown() {
        return this.places.slice(0, this.most);
    }

    /** The table's lines: in the by-rack view each rack has a line with its sums over its own locations. */
    get rows() {
        if (this.mode === 'flat') {
            return this.shown.map((place) => ({ id: place.uuid, place }));
        }
        const racks = this.shown.reduce((groups, place) => {
            const key = place.rackName ?? '';
            return groups.set(key, [...(groups.get(key) ?? []), place]);
        }, new Map());
        return [...racks].flatMap(([name, places]) => {
            const sum = (key) => places.reduce((total, place) => total + place[key], 0);
            const [capacity, held] = [sum('capacity'), sum('on_hand')];
            const level = capacity > 0 ? (held / capacity) * 100 : null;
            const odd = [
                [this.intl.t('pallet.ui.warehousedoc.blocked-2'), places.filter((place) => place.state === 'blocked').length],
                [this.intl.t('pallet.ui.warehousedoc.over'), places.filter((place) => place.state === 'over').length],
            ].filter(([, count]) => count);
            return [
                {
                    id: `rack-${name}`,
                    isRack: true,
                    name: name ? this.intl.t('pallet.ui.warehousedoc.rack-rack', { rack: name }) : this.intl.t('pallet.ui.warehousedoc.no-rack'),
                    note: [places.length, ...odd.map(([word, count]) => `${count} ${word}`)].join(' · '),
                    capacity,
                    held,
                    level,
                    text: this.f.pct(level),
                },
                ...places.map((place) => ({ id: place.uuid, place })),
            ];
        });
    }

    get modes() {
        return [
            { id: 'rack', label: this.intl.t('pallet.ui.warehousedoc.by-rack') },
            { id: 'flat', label: this.intl.t('pallet.ui.warehousedoc.flat') },
            { id: 'floor', label: this.intl.t('pallet.ui.warehousedoc.floor') },
        ];
    }

    get isOnFloor() {
        return this.args.isFloor || this.mode === 'floor';
    }

    /** The floor: each zone a block, each rack a column, each location a tile darker the fuller it is. */
    get floor() {
        const zones = new Map();
        this.places.forEach((place) => {
            const zone = place.zone ?? 'none';
            const racks = zones.get(zone) ?? new Map();
            const key = place.rackName ?? place.aisle ?? '';
            racks.set(key, [
                ...(racks.get(key) ?? []),
                {
                    ...place,
                    heat: place.state === 'blocked' ? 'x' : place.level === null ? (place.on_hand ? 'n' : '0') : place.level > 100 ? 'o' : String(Math.min(4, Math.ceil(place.level / 25))),
                    tip: place.capacity
                        ? this.intl.t('pallet.ui.warehousedoc.name-held-of-capacity', { name: place.name, held: this.f.num(place.on_hand), capacity: this.f.num(place.capacity) })
                        : this.intl.t('pallet.ui.warehousedoc.name-held-units-no-capacity', { name: place.name, held: this.f.num(place.on_hand) }),
                },
            ]);
            zones.set(zone, racks);
        });
        return [...zones].map(([id, racks]) => ({
            id,
            name: id === 'none' ? this.intl.t('pallet.ui.warehousedoc.no-zone') : this.zoneName(id),
            type: this.body.zones.find((zone) => zone.uuid === id)?.type,
            racks: [...racks].map(([name, places]) => ({
                name: name || this.intl.t('pallet.ui.warehousedoc.loose'),
                places: places.sort((one, other) => other.name.localeCompare(one.name, 'en', { numeric: true })),
            })),
        }));
    }

    get legend() {
        return [
            { heat: '0', label: this.intl.t('pallet.ui.warehousedoc.empty') },
            { heat: '1', label: this.intl.t('pallet.ui.warehousedoc.to-25') },
            { heat: '2', label: this.intl.t('pallet.ui.warehousedoc.to-50') },
            { heat: '3', label: this.intl.t('pallet.ui.warehousedoc.to-75') },
            { heat: '4', label: this.intl.t('pallet.ui.warehousedoc.to-100') },
            { heat: 'o', label: this.intl.t('pallet.ui.warehousedoc.over-2') },
            { heat: 'x', label: this.intl.t('pallet.ui.warehousedoc.blocked') },
            { heat: 'n', label: this.intl.t('pallet.ui.warehousedoc.no-capacity') },
        ];
    }

    /* ── Picking locations ──────────────────────────────────────────────── */

    togglePick = (place) => {
        this.picked = this.picked.includes(place.uuid) ? this.picked.filter((uuid) => uuid !== place.uuid) : [...this.picked, place.uuid];
    };

    toggleAll = () => {
        this.picked = this.picked.length ? [] : this.shown.map((place) => place.uuid);
    };

    get chosen() {
        return this.all.filter((place) => this.picked.includes(place.uuid));
    }

    get chosenNames() {
        const names = this.chosen.map((place) => place.name);
        return names.length > 3 ? this.intl.t('pallet.ui.warehousedoc.names-and-count-more', { names: names.slice(0, 3).join(', '), count: names.length - 3 }) : names.join(', ');
    }

    get one() {
        return this.chosen.length === 1 ? this.chosen[0] : null;
    }

    get areBlocked() {
        return this.chosen.length > 0 && this.chosen.every((place) => place.state === 'blocked');
    }

    get areRetired() {
        return this.chosen.length > 0 && this.chosen.every((place) => place.state === 'retired');
    }

    asPlace = (place) => ({ uuid: place.uuid, public_id: place.public_id, name: place.name, bin_number: place.name });

    newZone = () => editZone(this.flow, { warehouse: this.doc.ref });
    openZone = (zone) => editZone(this.flow, { warehouse: this.doc.ref, zone });
    generate = () => generateLocations(this.flow, { warehouse: this.doc.ref, zone: this.body.zones.find((zone) => zone.uuid === this.scope.zone) });
    editPlace = (place) => editLocation(this.flow, { warehouse: this.doc.ref, location: this.asPlace(place) });
    block = () => blockLocation(this.flow, { location: this.asPlace(this.chosen[0]), locations: this.chosen.map(this.asPlace), warehouse: this.doc.ref });
    move = () => moveContents(this.flow, { location: this.asPlace(this.one), warehouse: this.doc.ref });
    merge = () => mergeLocation(this.flow, { location: this.asPlace(this.one), warehouse: this.doc.ref });
    print = () => this.doc.printLabels(this.chosen);

    ask = (change) =>
        this.flow.dialog(
            'warehouse/places',
            { warehouse: this.doc.ref, change, places: this.chosen, unit: this.body.unit },
            { width: 560, label: this.intl.t('pallet.ui.warehousedoc.change-locations'), onClose: (done) => done && !this.isDestroying && (this.picked = []) }
        );

    more = () => {
        this.most += MOST;
    };
}
