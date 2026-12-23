import LocationComponent, { tracked } from '../../utils/pk-location';
import { editZone, printLocationLabels } from '../../utils/pk-open';

const TOKENS = ['aisle', 'rack', 'shelf', 'bin'];
const FIELDS = { aisle: 'aisles', rack: 'racks', shelf: 'shelves', bin: 'bins' };
const MOST_CELLS = 600;

/** "01" to "10" → ["01" … "10"], as the server does it. */
function spread(from, to) {
    const [start, end] = [
        String(from ?? '')
            .trim()
            .toUpperCase(),
        String(to ?? '')
            .trim()
            .toUpperCase(),
    ];
    if (!start || !end || start === end) {
        return start || end ? [start || end] : [];
    }
    if (/^\d+$/.test(start) && /^\d+$/.test(end)) {
        const [low, high] = [Number(start), Number(end)].sort((one, other) => one - other);
        return high - low > 500 ? [] : Array.from({ length: high - low + 1 }, (_, at) => String(low + at).padStart(start.length, '0'));
    }
    if (/^[A-Z]$/.test(start) && /^[A-Z]$/.test(end)) {
        const [low, high] = [start.charCodeAt(0), end.charCodeAt(0)].sort((one, other) => one - other);
        return Array.from({ length: high - low + 1 }, (_, at) => String.fromCharCode(low + at));
    }
    return null;
}

/** Makes many locations from a pattern: `{ warehouse, zone }`. Every name is shown before anything is written. */
export default class BinLocationGenerateComponent extends LocationComponent {
    tokens = TOKENS;

    @tracked step = 0;
    @tracked warehouses = null;
    @tracked warehouse = this.args.args.warehouse ?? null;
    @tracked zone = this.args.args.zone ?? null;
    @tracked draft = this.blank();
    @tracked plan = null;
    @tracked skip = [];
    @tracked shows = 'grid';
    @tracked most = 6;
    #field = null;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.step === 1
                ? {
                      title: this.intl.t('pallet.ui.locationflows.leave-without-creating'),
                      body: this.intl.t('pallet.ui.locationflows.nothing-has-been-created-yet'),
                      accept: this.intl.t('pallet.ui.locationflows.leave'),
                      cancel: this.intl.t('pallet.ui.locationflows.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    blank() {
        const { zone } = this.args.args;
        return {
            pattern: '{aisle}-{rack}-{shelf}',
            from_aisle: 'A',
            to_aisle: 'A',
            from_rack: '01',
            to_rack: '10',
            from_shelf: '01',
            to_shelf: '05',
            from_bin: '1',
            to_bin: '1',
            type: zone?.type && this.types.includes(zone.type) ? zone.type : 'pick',
            capacity: 120,
            max_weight: null,
            length: null,
            width: null,
            height: null,
            priority_by: 'shelf',
            barcode: '{code}',
            status: 'active',
            is_pickable: !zone?.type || ['pick', 'storage'].includes(zone.type),
            is_replenishable: zone?.type === 'pick',
            prints: false,
        };
    }

    load = async () => {
        const body = await this.read('warehouses', async () => (await this.api.get('bin-locations/tree')).warehouses);
        if (body && !this.isDestroying && !this.warehouse) {
            this.warehouse = body.find((one) => one.is_default) ?? body[0];
        }
    };

    get steps() {
        return [this.intl.t('pallet.ui.locationflows.pattern'), this.intl.t('pallet.ui.locationflows.preview'), this.intl.t('pallet.ui.locationflows.done')];
    }

    get sub() {
        return this.intl.t('pallet.ui.locationflows.name-existing-locations-are-never-changed', { name: this.warehouse?.name ?? '' });
    }

    /* ── Where ──────────────────────────────────────────────────────────── */

    get zones() {
        return this.warehouses?.find((one) => one.uuid === this.warehouse?.uuid)?.zones ?? [];
    }

    nameOfZone = (zone) => this.zoneName(zone);
    metaOfZone = (zone) => this.f.label(zone.type);

    pickWarehouse = (warehouse) => {
        this.warehouse = warehouse;
        this.zone = null;
    };

    pickZone = (zone) => {
        this.zone = zone;
        if (zone?.type && this.types.includes(zone.type)) {
            this.draft = { ...this.draft, type: zone.type, is_pickable: ['pick', 'storage'].includes(zone.type), is_replenishable: zone.type === 'pick' };
        }
    };

    newZone = () =>
        editZone(
            this.flow,
            { warehouse: this.warehouse },
            {
                onClose: (made) => {
                    if (made?.uuid && !this.isDestroying) {
                        this.load();
                        this.pickZone(made);
                    }
                },
            }
        );

    /* ── The pattern ────────────────────────────────────────────────────── */

    setField = (element) => {
        this.#field = element;
    };

    addToken = (token) => {
        const { pattern } = this.draft;
        const at = this.#field?.selectionStart ?? pattern.length;
        const piece = `{${token}}`;
        this.put('draft', 'pattern', `${pattern.slice(0, at)}${piece}${pattern.slice(at)}`);
        this.#field?.focus();
    };

    values(token) {
        return spread(this.draft[`from_${token}`], this.draft[`to_${token}`]) ?? [this.draft[`from_${token}`]];
    }

    get ranges() {
        const names = {
            aisle: this.intl.t('pallet.ui.locationflows.aisle'),
            rack: this.intl.t('pallet.ui.locationflows.rack'),
            shelf: this.intl.t('pallet.ui.locationflows.shelf'),
            bin: this.intl.t('pallet.ui.locationflows.bins-per-shelf'),
        };
        return TOKENS.map((token) => {
            const isUsed = this.draft.pattern.includes(`{${token}}`);
            const isOdd = spread(this.draft[`from_${token}`], this.draft[`to_${token}`]) === null;
            return {
                token,
                name: names[token],
                from: `from_${token}`,
                to: `to_${token}`,
                fromValue: this.draft[`from_${token}`],
                toValue: this.draft[`to_${token}`],
                isOdd,
                note: isOdd
                    ? this.intl.t('pallet.ui.locationflows.not-a-range')
                    : isUsed
                      ? this.intl.t('pallet.ui.locationflows.count-values', { count: this.values(token).length })
                      : this.intl.t('pallet.ui.locationflows.no-token', { token: `{${token}}` }),
            };
        });
    }

    get count() {
        return TOKENS.reduce((total, token) => total * (this.draft.pattern.includes(`{${token}}`) ? this.values(token).length : 1), 1);
    }

    get example() {
        const name = (pick) => TOKENS.reduce((text, token) => text.replaceAll(`{${token}}`, pick(this.values(token)) ?? ''), this.draft.pattern);
        const [first, last] = [name((list) => list[0]), name((list) => list[list.length - 1])];
        return first === last ? first : `${first} … ${last}`;
    }

    get barcodes() {
        return [
            { id: '{code}', label: this.intl.t('pallet.ui.locationflows.same-as-the-code') },
            { id: this.warehouseCode, label: this.intl.t('pallet.ui.locationflows.warehouse-code-then-the-code') },
            { id: '', label: this.intl.t('pallet.ui.locationflows.none-for-now') },
        ].filter((one) => one.id !== null);
    }

    get warehouseCode() {
        const code = this.warehouses?.find((one) => one.uuid === this.warehouse?.uuid)?.code;
        return code ? `${code}-{code}` : null;
    }

    get isReady() {
        return Boolean(this.warehouse && this.zone && this.count && !this.ranges.some((range) => range.isOdd));
    }

    get input() {
        const { draft } = this;
        const size = { length: draft.length, width: draft.width, height: draft.height };
        const ranges = Object.fromEntries(
            TOKENS.map((token) => {
                const [from, to] = [draft[`from_${token}`], draft[`to_${token}`]];
                return [FIELDS[token], draft.pattern.includes(`{${token}}`) || token !== 'bin' ? (from === to ? from : `${from}-${to}`) : ''];
            })
        );
        return {
            warehouse: this.warehouse.uuid,
            zone: this.zone?.uuid ?? null,
            pattern: draft.pattern,
            ...ranges,
            barcode: draft.barcode || null,
            priority_by: draft.priority_by === 'shelf' ? 'shelf' : null,
            skip: this.skip,
            defaults: {
                type: draft.type,
                status: draft.status,
                capacity: draft.capacity,
                max_weight: draft.max_weight,
                dimensions: Object.values(size).some(Boolean) ? { ...size, unit: 'mm' } : null,
                is_pickable: draft.is_pickable,
                is_replenishable: draft.is_replenishable,
                ...(draft.priority_by === 'shelf' ? {} : { priority: draft.priority_by }),
            },
        };
    }

    preview = async () => {
        const plan = await this.act('preview', () => this.api.post('bin-locations/bulk', { ...this.input, dry_run: true }));
        if (plan) {
            this.plan = plan;
            this.step = 1;
            this.shows = plan.locations.length > MOST_CELLS ? 'list' : this.shows;
        }
    };

    back = () => {
        this.step = 0;
        this.error = null;
    };

    /* ── The preview ────────────────────────────────────────────────────── */

    get totals() {
        const { summary, locations } = this.plan;
        return { all: locations.length, fresh: summary.new, there: summary.move + summary.skip + summary.same, clash: summary.clash, moves: summary.move };
    }

    /** One block per aisle: racks across, the top shelf first. */
    get grid() {
        const aisles = new Map();
        this.plan.locations.forEach((row) => aisles.set(row.aisle ?? '', [...(aisles.get(row.aisle ?? '') ?? []), row]));
        return [...aisles].map(([aisle, rows]) => {
            const racks = [...new Set(rows.map((row) => row.rack))];
            const shelves = [...new Set(rows.map((row) => row.shelf))].reverse();
            return {
                id: aisle,
                name: aisles.size > 1 ? this.intl.t('pallet.ui.locationflows.aisle-aisle', { aisle }) : null,
                note: racks[0] ? this.intl.t('pallet.ui.locationflows.racks-first-last-across-shelf-top', { first: racks[0], last: racks[racks.length - 1], top: shelves[0] ?? '—' }) : null,
                lines: shelves.map((shelf) => ({
                    id: shelf ?? '',
                    cells: racks
                        .flatMap((rack) => rows.filter((row) => row.rack === rack && row.shelf === shelf))
                        .map((row) => ({ ...row, text: [row.rack, row.shelf, this.draft.pattern.includes('{bin}') ? row.bin : null].filter(Boolean).join('-') || row.name })),
                })),
            };
        });
    }

    get rows() {
        const order = { clash: 0, move: 1, skip: 1, same: 2, new: 3 };
        const zone = this.zoneCode(this.plan.zone);
        const all = this.plan.locations
            .map((row, index) => ({ ...row, index }))
            .sort((one, other) => order[one.state] - order[other.state] || one.index - other.index)
            .map((row) => {
                const isThere = ['move', 'skip', 'same'].includes(row.state);
                const becomes = row.state === 'move' ? (row.becomes ?? {}) : {};
                return {
                    ...row,
                    isThere,
                    canChoose: row.state === 'move' || row.state === 'skip',
                    badge:
                        { new: this.intl.t('pallet.ui.locationflows.new'), clash: this.intl.t('pallet.ui.locationflows.clash') }[row.state] ?? this.intl.t('pallet.ui.locationflows.exists'),
                    tone: { new: 'pk-info', clash: 'pk-crit' }[row.state] ?? 'pk-warn',
                    from: isThere ? (row.zone ?? this.intl.t('pallet.ui.locationflows.no-zone')) : null,
                    to: zone,
                    isMoving: row.state === 'move',
                    typeWas: isThere ? this.f.label(row.type) : null,
                    typeIs: this.f.label(becomes.type ?? (isThere ? row.type : this.draft.type)),
                    roomWas: isThere ? this.f.num(row.capacity) : null,
                    roomIs: this.f.num(becomes.capacity ?? (isThere ? row.capacity : this.draft.capacity)),
                };
            });
        return {
            shown: all.slice(0, this.shows === 'list' ? Math.max(this.most, 100) : this.most),
            left: Math.max(0, all.length - (this.shows === 'list' ? Math.max(this.most, 100) : this.most)),
        };
    }

    showMore = () => {
        this.most = Math.max(this.most, 100) + 200;
        this.shows = 'list';
    };

    choose = (row, isIn) => {
        this.skip = isIn ? this.skip.filter((uuid) => uuid !== row.uuid) : [...new Set([...this.skip, row.uuid])];
        this.preview();
    };

    skipAll = (entry) => {
        this.skip = [...new Set([...this.skip, ...entry.uuids])];
        this.preview();
    };

    get writes() {
        const { fresh, moves } = this.totals;
        return [
            this.intl.t('pallet.ui.locationflows.count-new-locations', { count: fresh }),
            moves && this.intl.t('pallet.ui.locationflows.count-locations-move-in-zone-position', { count: moves }),
            this.intl.t('pallet.ui.locationflows.n-1-entry-in-the-activity'),
            this.intl.t('pallet.ui.locationflows.no-stock-moves'),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get isStuck() {
        const { fresh, moves, clash } = this.totals;
        return clash > 0 || fresh + moves === 0;
    }

    confirm = async () => {
        const made = await this.act('create', () => this.api.post('bin-locations/bulk', this.input));
        if (!made) {
            return;
        }
        const zone = this.zoneCode(made.zone);
        this.told(
            made.created
                ? this.intl.t('pallet.ui.locationflows.count-locations-created-in-zone', { count: made.created, zone })
                : this.intl.t('pallet.ui.locationflows.count-locations-moved-into-zone', { count: made.moved, zone }),
            made.change_set
        );
        if (this.draft.prints) {
            printLocationLabels(this.flow, { warehouse: this.warehouse, locations: [], scope: { warehouse: this.warehouse.public_id, zone: this.zone.public_id, view: 'created' } });
        }
        this.args.close(made);
    };
}
