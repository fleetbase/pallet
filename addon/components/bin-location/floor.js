import { htmlSafe } from '@ember/template';
import LocationComponent, { tracked } from '../../utils/pk-location';
import { blockLocation, moveContents } from '../../utils/pk-open';

const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });
const DAY = 86400000;

/**
 * The floor of one warehouse, drawn from its structure: each aisle is racks across and shelves down, each location a
 * cell coloured by how full it is, how often it is picked, how long since it was counted, or its temperature.
 */
export default class BinLocationFloorComponent extends LocationComponent {
    @tracked body = null;
    @tracked by = 'level';
    @tracked chosen = null;
    @tracked room = null;

    constructor() {
        super(...arguments);
        this.listen(['locations', 'stock'], () => this.load());
    }

    get list() {
        return this.args.list;
    }

    start = () => {
        this.list.prepare();
        this.load();
    };

    load = async () => {
        this.loadError = null;
        const body = await this.read('body', () => this.api.get('bin-locations/floor', { warehouse: this.list.state.warehouse }));
        if (body && !this.isDestroying && !this.body.locations.some((row) => row.uuid === this.chosen)) {
            this.pick([...body.locations].sort((one, other) => (other.level ?? 0) - (one.level ?? 0))[0]);
        } else if (body && !this.isDestroying) {
            this.findRoom();
        }
    };

    get ways() {
        return [
            { id: 'level', label: this.intl.t('pallet.ui.floor.utilisation') },
            { id: 'picks', label: this.intl.t('pallet.ui.floor.picks') },
            { id: 'counted', label: this.intl.t('pallet.ui.floor.since-count') },
            { id: 'cold', label: this.intl.t('pallet.ui.floor.temperature') },
        ];
    }

    /* ── Cells ──────────────────────────────────────────────────────────── */

    get most() {
        return Math.max(1, ...this.body.locations.map((row) => row.picks));
    }

    daysSince = (row) => (row.last_counted_at ? Math.max(0, Math.floor((Date.now() - new Date(String(row.last_counted_at).replace(' ', 'T'))) / DAY)) : null);

    rangeOf(zone) {
        const { min, max } = zone?.range ?? {};
        return zone?.is_cold ? (min !== undefined && max !== undefined ? this.intl.t('pallet.ui.floor.min-to-max-c', { min, max }) : this.intl.t('pallet.ui.floor.controlled')) : null;
    }

    cellOf(row) {
        const blocked = ['blocked', 'maintenance', 'inactive'].includes(row.state);
        const cell = { ...row, isBlocked: blocked, isOn: row.uuid === this.chosen };
        const shade = (heat, text, kind = '') => ({ ...cell, heat: kind, text, style: htmlSafe(`--pk-loc-heat: ${Math.round(Math.min(100, heat))}%`) });
        const done = (value) => ({ ...value, tip: [row.name, value.say].join(' · ') });
        if (this.by === 'picks') {
            return done({ ...shade((row.picks / this.most) * 100, row.picks || ''), say: this.intl.t('pallet.ui.floor.count-picks-in-30-days', { count: row.picks }) });
        }
        if (this.by === 'counted') {
            const days = this.daysSince(row);
            return done(
                days === null
                    ? { ...shade(0, '', 'none'), say: this.intl.t('pallet.ui.floor.never-counted') }
                    : {
                          ...shade((days / this.body.every_days) * 80, days, days > this.body.every_days ? 'late' : ''),
                          say: this.intl.t('pallet.ui.floor.counted-count-days-ago', { count: days }),
                      }
            );
        }
        if (this.by === 'cold') {
            const zone = this.body.zones.find((one) => one.uuid === row.zone?.uuid);
            return done({ ...shade(0, '', zone?.is_cold ? 'cold' : ''), say: this.rangeOf(zone) ?? this.intl.t('pallet.ui.floor.not-controlled') });
        }
        if (blocked) {
            return done({ ...shade(0, '', 'blocked'), say: row.reason ?? this.stateName(row.state) });
        }
        return done(
            row.level === null
                ? { ...shade(0, row.on_hand || '', 'none'), say: this.intl.t('pallet.ui.floor.count-units-no-capacity-set', { count: row.on_hand }) }
                : {
                      ...shade(row.level, row.on_hand ? Math.round(row.level) : '', row.level > 100 ? 'over' : ''),
                      say: this.intl.t('pallet.ui.floor.held-of-capacity', { held: this.f.num(row.on_hand), capacity: this.f.num(row.capacity) }),
                  }
        );
    }

    get legend() {
        return {
            level: [
                { label: this.intl.t('pallet.ui.floor.empty'), heat: 0 },
                { label: this.intl.t('pallet.ui.floor.under-60'), heat: 40 },
                { label: '60–84', heat: 72 },
                { label: '85+', heat: 96 },
                { label: this.intl.t('pallet.ui.floor.over'), kind: 'over' },
                { label: this.intl.t('pallet.ui.floor.blocked'), kind: 'blocked' },
                { label: this.intl.t('pallet.ui.floor.no-capacity'), kind: 'none' },
            ],
            picks: [
                { label: this.intl.t('pallet.ui.floor.none-in-30-days'), heat: 0 },
                { label: this.intl.t('pallet.ui.floor.some'), heat: 40 },
                { label: this.intl.t('pallet.ui.floor.most-count', { count: this.f.num(this.most) }), heat: 100 },
            ],
            counted: [
                { label: this.intl.t('pallet.ui.floor.today'), heat: 0 },
                { label: this.intl.t('pallet.ui.floor.within-days-days', { days: this.body.every_days }), heat: 60 },
                { label: this.intl.t('pallet.ui.floor.longer'), kind: 'late', heat: 100 },
                { label: this.intl.t('pallet.ui.floor.never-counted'), kind: 'none' },
            ],
            cold: [
                { label: this.intl.t('pallet.ui.floor.controlled-zone'), kind: 'cold' },
                { label: this.intl.t('pallet.ui.floor.not-controlled'), heat: 0 },
            ],
        }[this.by].map((row) => ({ ...row, style: htmlSafe(`--pk-loc-heat: ${row.heat ?? 0}%`) }));
    }

    /* ── The drawing ────────────────────────────────────────────────────── */

    levelOf(rows) {
        const capacity = rows.reduce((sum, row) => sum + row.capacity, 0);
        return capacity > 0 ? (rows.reduce((sum, row) => sum + row.on_hand, 0) / capacity) * 100 : null;
    }

    get parts() {
        const zones = [...this.body.zones, { uuid: null, name: this.intl.t('pallet.ui.floor.no-zone') }];
        const aisles = [];
        const tiles = [];
        zones.forEach((zone) => {
            const rows = this.body.locations.filter((row) => (row.zone?.uuid ?? null) === zone.uuid);
            const racked = rows.filter((row) => row.rack && row.shelf);
            const loose = rows.filter((row) => !row.rack || !row.shelf);
            [...new Set(racked.map((row) => row.aisle))].sort(inOrder).forEach((aisle) =>
                aisles.push(
                    this.aisleOf(
                        zone,
                        aisle,
                        racked.filter((row) => row.aisle === aisle)
                    )
                )
            );
            if (loose.length || (!rows.length && zone.uuid)) {
                const level = this.levelOf(loose);
                tiles.push({
                    id: zone.uuid ?? 'none',
                    zone,
                    code: this.zoneCode(zone.uuid ? zone : null),
                    units: this.intl.t('pallet.ui.floor.count-locations-units-units', { count: loose.length, units: loose.reduce((sum, row) => sum + row.on_hand, 0) }),
                    level,
                    tone: this.levelTone(level),
                    text: this.f.pct(level === null ? null : Math.round(level)),
                    cold: this.by === 'cold' ? (this.rangeOf(zone) ?? this.intl.t('pallet.ui.floor.not-controlled')) : null,
                    cells: loose.slice(0, 40).map((row) => this.cellOf(row)),
                });
            }
        });
        return { aisles, tiles };
    }

    aisleOf(zone, aisle, rows) {
        const racks = [...new Set(rows.map((row) => row.rack))].sort(inOrder);
        const shelves = [...new Set(rows.map((row) => row.shelf))].sort(inOrder).reverse();
        const level = this.levelOf(rows);
        return {
            id: `${zone.uuid}/${aisle}`,
            name: [this.zoneCode(zone.uuid ? zone : null), aisle && this.intl.t('pallet.ui.floor.aisle-aisle', { aisle })].filter(Boolean).join(' · '),
            note: [this.intl.t('pallet.ui.floor.count-locations', { count: rows.length }), level === null ? null : this.f.pct(Math.round(level))].filter(Boolean).join(' · '),
            top: this.intl.t('pallet.ui.floor.shelf-shelf-at-the-top', { shelf: shelves[0] }),
            style: htmlSafe(`grid-template-columns: auto repeat(${racks.length}, minmax(44px, 62px))`),
            racks: racks.map((rack) => this.rackOf({ aisle, rack })),
            shelves: shelves.map((shelf) => ({
                shelf,
                // a shelf can be divided into several bins
                cells: racks.map((rack) => ({ id: `${rack}/${shelf}`, places: rows.filter((row) => row.rack === rack && row.shelf === shelf).map((row) => this.cellOf(row)) })),
            })),
        };
    }

    /* ── The location picked ────────────────────────────────────────────── */

    get one() {
        return this.body?.locations.find((row) => row.uuid === this.chosen) ?? null;
    }

    /** What would have to leave: what is over, or everything when it is blocked. */
    get spill() {
        const { one } = this;
        if (!one?.on_hand) {
            return 0;
        }
        return one.state === 'blocked' ? one.on_hand : one.capacity > 0 ? Math.max(0, Math.ceil(one.on_hand - one.capacity)) : 0;
    }

    get roomText() {
        return (this.room ?? [])
            .map((row) =>
                row.empty ? this.intl.t('pallet.ui.floor.name-empty', { name: row.name }) : this.intl.t('pallet.ui.floor.name-free-free', { name: row.name, free: this.f.num(row.free) })
            )
            .join(', ');
    }

    pick = (row) => {
        this.chosen = row?.uuid ?? null;
        this.findRoom();
    };

    findRoom() {
        const quantity = this.spill;
        this.room = null;
        if (quantity) {
            this.read('room', async () => (await this.api.get('bin-locations/room', { near: this.chosen, quantity, limit: 2 })).locations);
        }
    }

    open = () => this.list.open(this.one);
    move = () => moveContents(this.flow, { location: this.refOf(this.one), warehouse: this.body.warehouse, to: this.room[0], quantity: this.spill }, {});
    block = () => blockLocation(this.flow, { location: this.refOf(this.one), warehouse: this.body.warehouse });

    /** The racks of this view: the fullest, and those with the most empty locations. */
    get view() {
        const racks = new Map();
        this.body.locations.forEach((row) => row.rack && racks.set(this.rackOf(row), [...(racks.get(this.rackOf(row)) ?? []), row]));
        const list = [...racks].map(([name, rows]) => ({ name, level: this.levelOf(rows), empty: rows.filter((row) => row.state === 'empty').length }));
        return {
            hot: list
                .filter((rack) => rack.level >= 85)
                .sort((one, other) => other.level - one.level)
                .slice(0, 3)
                .map((rack) => rack.name)
                .join(', '),
            empty: this.body.locations.filter((row) => row.state === 'empty').length,
            target: list
                .filter((rack) => rack.empty)
                .sort((one, other) => other.empty - one.empty || inOrder(one.name, other.name))
                .slice(0, 2)
                .map((rack) => rack.name)
                .join(', '),
        };
    }

    showEmpty = () => this.list.go({ mode: '', view: 'empty', zone: '', aisle: '', rack: '' });
}
