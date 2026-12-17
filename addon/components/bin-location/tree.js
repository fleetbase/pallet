import LocationComponent, { tracked } from '../../utils/pk-location';

const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });

/** One warehouse as one tree: zones, then racks, then locations, each line with what is in it. */
export default class BinLocationTreeComponent extends LocationComponent {
    @tracked body = null;
    @tracked opened = {};
    @tracked query = '';

    constructor() {
        super(...arguments);
        this.listen(['locations', 'stock'], () => this.load());
    }

    start = () => {
        this.args.list.prepare();
        this.load();
    };

    load = () => {
        this.loadError = null;
        return this.read('body', () => this.api.get('bin-locations/floor', { warehouse: this.args.list.state.warehouse }));
    };

    get found() {
        const needle = this.query.trim().toLowerCase();
        return this.body.locations.filter((row) => !needle || `${row.name} ${row.barcode ?? ''}`.toLowerCase().includes(needle));
    }

    isOpen = (id) => Boolean(this.query.trim()) || Boolean(this.opened[id]);

    toggle = (line) => {
        this.opened = { ...this.opened, [line.id]: !line.isOpen };
    };

    setAll = (isOpen) => {
        this.opened = isOpen ? Object.fromEntries(this.build(true).map((line) => [line.id, true])) : {};
    };

    get lines() {
        return this.build(false);
    }

    build(isWhole) {
        const lines = [];
        const isOpen = (id) => isWhole || this.isOpen(id);
        const sums = (rows) => {
            const capacity = rows.reduce((sum, row) => sum + row.capacity, 0);
            const held = rows.reduce((sum, row) => sum + row.on_hand, 0);
            const level = capacity > 0 ? (held / capacity) * 100 : null;
            return {
                count: rows.length,
                capacity,
                held,
                level,
                text: this.f.pct(level === null ? null : Math.round(level)),
                tone: this.levelTone(level),
                blocked: rows.filter((row) => row.state === 'blocked').length,
                over: rows.filter((row) => row.state === 'over').length,
            };
        };
        const leaves = (rows, depth) =>
            rows.forEach((row) =>
                lines.push({
                    id: row.uuid,
                    depth,
                    row,
                    held: row.on_hand,
                    capacity: row.capacity,
                    level: row.level,
                    text: this.f.pct(row.level === null ? null : Math.round(row.level)),
                    tone: this.levelTone(row.level),
                })
            );

        [...this.body.zones, { uuid: null }].forEach((zone) => {
            const rows = this.found.filter((row) => (row.zone?.uuid ?? null) === zone.uuid);
            if (!rows.length && (!zone.uuid || this.query.trim())) {
                return;
            }
            const id = zone.uuid ?? 'none';
            lines.push({ id, depth: 0, zone: zone.uuid ? zone : null, name: this.zoneName(zone.uuid ? zone : null), isBranch: true, isOpen: isOpen(id), ...sums(rows) });
            if (!isOpen(id)) {
                return;
            }
            const racks = [...new Set(rows.map((row) => this.rackOf(row)))].sort(inOrder);
            racks.forEach((rack) => {
                const inside = rows.filter((row) => this.rackOf(row) === rack).sort((one, other) => inOrder(one.name, other.name));
                if (!rack) {
                    leaves(inside, 1);
                    return;
                }
                const rackId = `${id}/${rack}`;
                lines.push({
                    id: rackId,
                    depth: 1,
                    name: inside[0].rack ? this.intl.t('pallet.ui.locations.rack-rack', { rack }) : this.intl.t('pallet.ui.locations.aisle-aisle', { aisle: rack }),
                    isBranch: true,
                    isOpen: isOpen(rackId),
                    ...sums(inside),
                });
                if (isOpen(rackId)) {
                    leaves(inside, 2);
                }
            });
        });
        return lines;
    }

    press = (line, event) => {
        if (event.target.closest('button,a,input')) {
            return;
        }
        if (line.row) {
            this.args.list.open(line.row);
        } else {
            this.toggle(line);
        }
    };
}
