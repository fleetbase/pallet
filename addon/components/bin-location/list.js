import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import { undone, withLocations } from '../../utils/pk-location';
import {
    blockLocation,
    editCapacity,
    editLocation,
    editZone,
    generateLocations,
    mergeLocation,
    moveContents,
    openLocationCard,
    printLocationLabels,
    retireLocation,
    unblockLocation,
} from '../../utils/pk-open';

const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });

/**
 * The zones and locations window: a tree of warehouses, zones, aisles and racks beside the locations in what is chosen,
 * as a table grouped by rack, as one tree, or as the floor (`mode`). What is chosen is in the URL.
 */
export default class BinLocationListComponent extends withLocations(PkListBase) {
    key = 'locations';
    endpoint = 'bin-locations/table';
    topics = ['locations', 'stock', 'warehouses'];
    defaultSort = 'place';

    @tracked tree = null;
    @tracked opened = {};
    @tracked find = '';
    /** What the last flow did, shown over the table until it is dismissed: `{ kind, … }`. */
    @tracked notice = null;

    /** The tabs count what is in the open part of the tree, so they are read with the rows. */
    loadRows = this.load;
    load = () => {
        this.read('counts', () => this.api.get('bin-locations/counts', this.baseParams));
        return this.loadRows();
    };

    async loadCounts() {
        this.read('tree', () => this.api.get('bin-locations/tree'));
    }

    /** The table is drawn again each time the view comes back to it; it listens once. */
    start = () => {
        this.load();
        this.loadCounts();
        this.hear();
    };

    /** For the tree and the floor, which read their own locations. */
    prepare = () => {
        this.read('counts', () => this.api.get('bin-locations/counts', this.baseParams));
        this.loadCounts();
        this.hear();
    };

    hear() {
        if (!this.isListening) {
            this.isListening = true;
            this.listen(this.topics, () => this.refresh());
        }
    }

    get baseParams() {
        const { warehouse, zone, aisle, rack, type } = this.state;
        return { warehouse, zone, aisle, rack, type };
    }

    get isNarrowed() {
        const { q, zone, aisle, rack, type } = this.state;
        return Boolean(q || zone || aisle || rack || type || this.view !== 'all');
    }

    clearAll = () => this.go({ q: '', view: 'all', zone: '', aisle: '', rack: '', type: '' });

    /* ── Where the window is ────────────────────────────────────────────── */

    get warehouse() {
        return this.counts.warehouse ?? null;
    }

    get unit() {
        return this.unitName(this.counts.unit);
    }

    get branch() {
        return this.tree?.warehouses.find((row) => row.uuid === this.warehouse?.uuid) ?? null;
    }

    get zones() {
        return this.branch?.zones ?? [];
    }

    get zone() {
        return this.zones.find((zone) => zone.public_id === this.state.zone) ?? null;
    }

    get mode() {
        return this.state.mode || 'table';
    }

    get modes() {
        return [
            { id: 'table', label: this.intl.t('pallet.ui.locations.table') },
            { id: 'tree', label: this.intl.t('pallet.ui.locations.tree') },
            { id: 'floor', label: this.intl.t('pallet.ui.locations.floor') },
        ];
    }

    goMode = (mode) => this.go({ mode: mode === 'table' ? '' : mode });

    goWarehouse = (warehouse) => {
        this.opened = { ...this.opened, [warehouse.uuid]: true };
        this.go({ warehouse: warehouse.public_id, zone: '', aisle: '', rack: '', view: 'all' });
    };
    goZone = (zone) => this.go({ zone, aisle: '', rack: '' });
    goType = (type) => this.go({ type });

    /* ── The tree ───────────────────────────────────────────────────────── */

    isOpen(id, natural) {
        return Boolean(this.find.trim()) || (this.opened[id] ?? natural);
    }

    /** The lines of the tree, top to bottom, for the warehouse the window is on and then the others. */
    get lines() {
        if (!this.tree) {
            return [];
        }
        const [here, others] = [this.branch, this.tree.warehouses.filter((row) => row !== this.branch)];
        return [...(here ? this.linesOf(here, true) : []), ...(others.length ? [{ id: 'rule', isRule: true }] : []), ...others.flatMap((row) => this.linesOf(row, false))];
    }

    linesOf(warehouse, isHere) {
        const { zone, aisle, rack } = this.state;
        const at = warehouse.public_id;
        const needle = this.find.trim().toLowerCase();
        const fits = (...words) =>
            !needle ||
            words.some((word) =>
                String(word ?? '')
                    .toLowerCase()
                    .includes(needle)
            );
        const isTop = isHere && this.mode === 'table';
        const lines = [];
        const add = (line) => lines.push({ ...line, isBranch: line.isBranch !== false, isOpen: this.isOpen(line.id, line.natural) });
        const top = {
            id: warehouse.uuid,
            label: warehouse.name,
            icon: 'warehouse',
            depth: 0,
            count: warehouse.count,
            natural: isHere,
            isStrong: isHere,
            isOn: isTop && !zone && this.view !== 'retired',
            run: () => this.goWarehouse(warehouse),
        };
        add(top);
        if (!this.isOpen(top.id, top.natural)) {
            return lines;
        }

        const go = (patch) => () => this.go({ warehouse: at, zone: '', aisle: '', rack: '', view: this.view === 'retired' ? 'all' : this.view, ...patch });
        warehouse.zones.forEach((row) => {
            const id = `${warehouse.uuid}/${row.uuid}`;
            const racks = row.aisles.flatMap((entry) => entry.racks.map((one) => ({ ...one, aisle: entry.aisle, name: this.rackOf({ aisle: entry.aisle, rack: one.rack }) })));
            const hits = racks.filter((one) => fits(one.name));
            if (!fits(row.code, row.name, this.f.label(row.type)) && !hits.length) {
                return;
            }
            const isIn = isHere && zone === row.public_id;
            add({
                id,
                label: [row.code || row.name, this.f.label(row.type)].join(' · '),
                icon: 'layers',
                depth: 1,
                count: row.count,
                natural: isIn,
                isBranch: racks.length > 0,
                isOn: isTop && isIn && !aisle && !rack,
                zone: row,
                run: go({ zone: row.public_id }),
            });
            if (!racks.length || !this.isOpen(id, isIn)) {
                return;
            }
            row.aisles.forEach((entry) => {
                const inside = needle ? hits.filter((one) => one.aisle === entry.aisle) : racks.filter((one) => one.aisle === entry.aisle);
                const aisleId = `${id}/${entry.aisle ?? ''}`;
                const isDeep = Boolean(entry.aisle);
                if (isDeep) {
                    add({
                        id: aisleId,
                        label: this.intl.t('pallet.ui.locations.aisle-aisle', { aisle: entry.aisle }),
                        icon: 'swap',
                        depth: 2,
                        count: entry.count,
                        natural: row.aisles.length === 1 || (isIn && aisle === entry.aisle),
                        isBranch: inside.length > 0,
                        isOn: isTop && isIn && aisle === entry.aisle && !rack,
                        run: go({ zone: row.public_id, aisle: entry.aisle }),
                    });
                    if (!this.isOpen(aisleId, row.aisles.length === 1 || (isIn && aisle === entry.aisle))) {
                        return;
                    }
                }
                inside.forEach((one) =>
                    add({
                        id: `${aisleId}/${one.rack}`,
                        label: one.name,
                        icon: 'grid',
                        depth: isDeep ? 3 : 2,
                        count: one.count,
                        isBranch: false,
                        isOn: isTop && isIn && (aisle || null) === entry.aisle && rack === one.rack,
                        run: go({ zone: row.public_id, aisle: entry.aisle ?? '', rack: one.rack }),
                    })
                );
            });
        });
        if (needle) {
            return lines;
        }
        if (warehouse.no_zone) {
            add({
                id: `${warehouse.uuid}/none`,
                label: this.intl.t('pallet.ui.locations.no-zone'),
                icon: 'layers',
                depth: 1,
                count: warehouse.no_zone,
                isBranch: false,
                isOn: isTop && zone === 'none',
                run: go({ zone: 'none' }),
            });
        }
        if (isHere || warehouse.unbinned) {
            add({
                id: `${warehouse.uuid}/loose`,
                label: this.intl.t('pallet.ui.locations.unbinned-units'),
                icon: 'warning',
                depth: 1,
                count: this.f.num(warehouse.unbinned),
                isBranch: false,
                run: () => this.openRoute('facilities.warehouses.index.details', at, { queryParams: { tab: 'stock' } }),
            });
        }
        if (isHere || warehouse.retired) {
            add({
                id: `${warehouse.uuid}/retired`,
                label: this.intl.t('pallet.ui.locations.retired'),
                icon: 'archive',
                depth: 1,
                count: warehouse.retired,
                isBranch: false,
                isOn: isTop && this.view === 'retired',
                run: go({ view: 'retired' }),
            });
        }
        return lines;
    }

    toggle = (line) => {
        this.opened = { ...this.opened, [line.id]: !line.isOpen };
    };

    /* ── Tabs, columns and rows ─────────────────────────────────────────── */

    get tabs() {
        const { views = {}, bulk } = this.counts;
        const tab = (id, label, count) => ({ id, label, count });
        return [
            ...(bulk ? [tab('created', this.intl.t('pallet.ui.locations.created-just-now'), bulk.created + bulk.moved)] : []),
            tab('all', this.intl.t('pallet.ui.locations.all'), views.all),
            ...this.types.filter((type) => views[`type:${type}`] || this.view === type).map((type) => tab(type, this.f.label(type), views[`type:${type}`] ?? 0)),
            tab('blocked', this.intl.t('pallet.ui.locations.blocked'), views.blocked),
            tab('over', this.intl.t('pallet.ui.locations.over-capacity'), views.over),
            tab('empty', this.intl.t('pallet.ui.locations.empty'), views.empty),
            tab('incomplete', this.intl.t('pallet.ui.locations.incomplete'), views.incomplete),
            ...(views.retired || this.view === 'retired' ? [tab('retired', this.intl.t('pallet.ui.locations.retired'), views.retired)] : []),
        ];
    }

    get columns() {
        const num = (key) => (row) => ({ text: row[key] === null ? '—' : this.f.num(row[key]), muted: row[key] === null });
        const text = (key) => (row) => ({ text: row[key] || '—', muted: !row[key] });
        return [
            { id: 'name', label: this.intl.t('pallet.ui.locations.location'), sort: 'name', cell: (row) => ({ text: row.name, mono: true, strong: true }) },
            { id: 'zone', label: this.intl.t('pallet.ui.locations.zone'), sort: 'place', cell: (row) => ({ text: this.zoneCode(row.zone), muted: !row.zone }) },
            { id: 'rack', label: this.intl.t('pallet.ui.locations.rack'), cell: text('rack') },
            { id: 'shelf', label: this.intl.t('pallet.ui.locations.shelf'), cell: text('shelf') },
            { id: 'type', label: this.intl.t('pallet.ui.locations.type'), sort: 'type', cell: (row) => ({ text: this.f.label(row.type), tone: this.typeTone(row.type) }) },
            {
                id: 'capacity',
                label: this.intl.t('pallet.ui.locations.capacity'),
                align: 'r',
                sort: 'capacity',
                cell: (row) => (row.capacity ? { text: this.f.num(row.capacity) } : { text: '—', muted: true }),
            },
            { id: 'on_hand', label: this.intl.t('pallet.ui.locations.on-hand'), align: 'r', sort: 'on_hand', cell: num('on_hand') },
            {
                id: 'level',
                label: this.intl.t('pallet.ui.locations.utilisation'),
                sort: 'level',
                cell: (row) =>
                    row.state === 'blocked'
                        ? { text: this.intl.t('pallet.ui.locations.blocked'), muted: true }
                        : row.level === null || row.retired_at
                          ? { text: row.retired_at ? '—' : this.intl.t('pallet.ui.locations.no-capacity'), muted: true }
                          : { bar: row.level, barTone: this.levelTone(row.level), text: this.f.pct(Math.round(row.level)) },
            },
            { id: 'pick', label: this.intl.t('pallet.ui.locations.pick'), isYes: true, has: (row) => row.is_pickable && !row.stops.includes('picking') && !row.retired_at },
            { id: 'state', label: this.intl.t('pallet.ui.locations.status'), cell: (row) => this.statusOf(row) },
            { id: 'reserved', label: this.intl.t('pallet.ui.locations.reserved'), align: 'r', hidden: true, cell: num('reserved') },
            { id: 'skus', label: this.intl.t('pallet.ui.locations.skus'), align: 'r', hidden: true, cell: num('skus') },
            { id: 'priority', label: this.intl.t('pallet.ui.locations.pick-priority'), align: 'r', hidden: true, cell: num('priority') },
            { id: 'max_weight', label: this.intl.t('pallet.ui.locations.max-weight-kg'), align: 'r', hidden: true, cell: num('max_weight') },
            {
                id: 'barcode',
                label: this.intl.t('pallet.ui.locations.barcode'),
                hidden: true,
                cell: (row) => ({ text: row.barcode || '—', mono: Boolean(row.barcode), muted: !row.barcode }),
            },
            {
                id: 'counted',
                label: this.intl.t('pallet.ui.locations.last-counted'),
                hidden: true,
                cell: (row) => ({ text: this.f.date(row.last_counted_at, this.intl.t('pallet.ui.locations.never')), muted: !row.last_counted_at }),
            },
            {
                id: 'printed',
                label: this.intl.t('pallet.ui.locations.label-printed'),
                hidden: true,
                cell: (row) => ({ text: this.f.date(row.last_printed_at, this.intl.t('pallet.ui.locations.never')), muted: !row.last_printed_at }),
            },
        ];
    }

    statusOf(row) {
        if (this.view === 'created') {
            return this.counts.bulk?.new.includes(row.uuid)
                ? { text: this.intl.t('pallet.ui.locations.new'), tone: 'pk-info' }
                : { text: this.intl.t('pallet.ui.locations.moved-in'), tone: 'pk-warn' };
        }
        return { text: this.stateName(row.state), tone: this.stateTone(row.state) };
    }

    /** The table's lines: a heading for each rack, then its locations. Sorted by anything else, there are no headings. */
    get groups() {
        const rows = this.rows ?? [];
        if (this.sort !== 'place' || this.view === 'retired') {
            return rows.map((row) => ({ id: row.uuid, row }));
        }
        const isWhole = this.view === 'all' && !this.state.q && !this.state.type;
        const lines = [];
        let last = null;
        rows.forEach((row) => {
            const rack = this.rackOf(row);
            const id = `${row.zone?.uuid}/${rack}`;
            if (id !== last) {
                last = id;
                const entry = this.zones.find((zone) => zone.uuid === row.zone?.uuid)?.aisles.find((aisle) => aisle.aisle === row.aisle);
                const all = isWhole ? (row.rack ? entry?.racks.find((one) => one.rack === row.rack)?.count : null) : null;
                const count = all ?? rows.filter((one) => `${one.zone?.uuid}/${this.rackOf(one)}` === id).length;
                lines.push({
                    id: `rack-${id}`,
                    isRack: true,
                    name: row.rack ? this.intl.t('pallet.ui.locations.rack-rack', { rack }) : this.intl.t('pallet.ui.locations.no-rack'),
                    note:
                        this.view === 'created' ? this.intl.t('pallet.ui.locations.count-locations-just-created', { count }) : this.intl.t('pallet.ui.locations.count-locations', { count }),
                });
            }
            lines.push({ id: row.uuid, row });
        });
        return lines;
    }

    get note() {
        return this.intl.t('pallet.ui.locations.capacity-is-in-unit-over-capacity', {
            unit: this.unit,
            rule: {
                block: this.intl.t('pallet.ui.locations.put-away-is-refused'),
                warn: this.intl.t('pallet.ui.locations.put-away-warns'),
                allow: this.intl.t('pallet.ui.locations.put-away-carries-on'),
            }[this.warehouse?.when_full ?? 'warn'],
        });
    }

    get where() {
        const { zone, aisle, rack } = this.state;
        return [
            zone === 'none' ? this.intl.t('pallet.ui.locations.no-zone') : this.zone && this.zoneCode(this.zone),
            rack ? this.intl.t('pallet.ui.locations.rack-rack', { rack: this.rackOf({ aisle, rack }) }) : aisle && this.intl.t('pallet.ui.locations.aisle-aisle', { aisle }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    /* ── What can be done ───────────────────────────────────────────────── */

    open(row) {
        return this.openRoute('facilities.locations.index.details', row.public_id);
    }

    openRow = (row, event) => {
        if (!event.target.closest('button,a,input,label')) {
            this.open(row);
        }
    };

    get place() {
        const { uuid, public_id, name } = this.warehouse ?? {};
        return uuid ? { uuid, public_id, name } : null;
    }

    openZone = (zone) => this.openRoute('facilities.locations.index.zone', zone.public_id);
    create = () => editLocation(this.flow, { warehouse: this.place, zone: this.zone });
    newZone = () => editZone(this.flow, { warehouse: this.place });
    edit = (row) => editLocation(this.flow, { location: this.refOf(row), warehouse: row.warehouse });
    duplicate = (row) => editLocation(this.flow, { copy: this.refOf(row), warehouse: row.warehouse });
    showCard = (row) => openLocationCard(this.flow, { location: this.refOf(row) });

    generate = () =>
        generateLocations(
            this.flow,
            { warehouse: this.place, zone: this.zone },
            {
                onClose: (made) => {
                    if (made?.change_set && !this.isDestroying) {
                        this.notice = { kind: 'bulk', ...made };
                        this.go({ warehouse: made.warehouse.id, zone: made.zone?.id ?? '', aisle: '', rack: '', type: '', q: '', sort: '', view: 'created', mode: '' });
                    }
                },
            }
        );

    get chosen() {
        return this.pickedRows;
    }

    get chosenNames() {
        const names = this.chosen.map((row) => row.name).sort(inOrder);
        return names.length > 3 ? this.intl.t('pallet.ui.locations.first-to-last', { first: names[0], last: names[names.length - 1] }) : names.join(', ');
    }

    get areBlocked() {
        return this.chosen.length > 0 && this.chosen.every((row) => row.state === 'blocked');
    }

    get areRetired() {
        return this.chosen.length > 0 && this.chosen.every((row) => row.retired_at);
    }

    get one() {
        return this.chosen.length === 1 ? this.chosen[0] : null;
    }

    /** Everything picked, also when that is more than this page. */
    picks = async () => {
        if (!this.pickedAll) {
            return this.chosen;
        }
        const body = await this.act('picks', () => this.api.get(this.endpoint, { ...this.scope, limit: 500, page: 1 }));
        return body?.data ?? [];
    };

    does = (rows) => ({ locations: rows.map(this.refOf), warehouse: rows[0]?.warehouse ?? this.place });

    capacity = async (row) => {
        const rows = row?.uuid ? [row] : await this.picks();
        editCapacity(this.flow, this.does(rows), { onClose: (done) => this.finish(done, 'capacity') });
    };
    block = async (row) => {
        const rows = row?.uuid ? [row] : await this.picks();
        blockLocation(this.flow, { location: this.refOf(rows[0]), ...this.does(rows) }, { onClose: (done) => this.finish(done) });
    };
    unblock = async (row) => {
        const rows = row?.uuid ? [row] : await this.picks();
        unblockLocation(this.flow, this.does(rows), { onClose: (done) => this.finish(done) });
    };
    retire = async (row) => {
        const rows = row?.uuid ? [row] : await this.picks();
        retireLocation(this.flow, this.does(rows), { onClose: (done) => this.finish(done) });
    };
    print = async (row) => {
        const rows = row?.uuid ? [row] : this.pickedIds.length ? await this.picks() : null;
        printLocationLabels(this.flow, { warehouse: this.place, locations: rows?.map(this.refOf) ?? [], scope: rows ? null : this.baseParams });
    };
    move = (row) => moveContents(this.flow, { location: this.refOf(row?.uuid ? row : this.one), warehouse: this.place }, { onClose: (done) => this.finish(done, 'moved') });
    merge = () => mergeLocation(this.flow, { location: this.refOf(this.one), warehouse: this.place }, { onClose: (done) => this.finish(done, 'moved') });

    restore = async (row) => {
        const rows = row?.uuid ? [row] : await this.picks();
        const done = await this.act('restore', () => this.api.post('bin-locations/restore', { ids: rows.map((one) => one.uuid) }));
        if (done) {
            this.clearPicked();
            this.told(this.intl.t('pallet.ui.locations.count-restored-they-stay-blocked-until', { count: done.restored }), done.change_set);
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    finish(done, kind) {
        if (!done || this.isDestroying) {
            return;
        }
        this.clearPicked();
        if (kind) {
            this.notice = { kind, ...done };
        }
    }

    dismiss = () => {
        this.notice = null;
    };

    /* ── What was just done ─────────────────────────────────────────────── */

    /** The bulk-create behind the Created just now tab, also after a reload. */
    get bulk() {
        return this.view === 'created' ? this.counts.bulk : null;
    }

    noticeOf(kind) {
        const { notice } = this;
        return notice?.kind === kind && this.mode === 'table' && !undone.has(notice.change_set) ? notice : null;
    }

    get moved() {
        return this.noticeOf('moved');
    }

    get raised() {
        return this.noticeOf('capacity');
    }

    get changes() {
        return (this.raised?.rows ?? [])
            .slice(0, 8)
            .map((row) => ({ name: row.name, from: this.f.num(row.before?.capacity), to: this.f.num(row.after?.capacity), isOther: row.after?.capacity === undefined }));
    }

    /** The old capacity of a row the last change was about, while its banner is up. */
    was = (row) => {
        const change = this.raised?.rows.find((one) => one.uuid === row.uuid);
        return change?.after?.capacity === undefined ? null : this.f.num(change.before?.capacity);
    };

    undoBulk = async () => {
        const { bulk } = this;
        if (
            await this.flow.confirm({
                title: this.intl.t('pallet.ui.locations.undo-this-bulk-create'),
                body: this.intl.t('pallet.ui.locations.count-new-locations-are-removed-and', { count: bulk.created }),
                accept: this.intl.t('pallet.ui.locations.undo'),
                danger: true,
                icon: 'undo',
            })
        ) {
            if (await this.undoSet(bulk)) {
                this.go({ view: 'all' });
            }
        }
    };

    undoRaised = async () => {
        if (await this.undoSet(this.raised.change_set)) {
            this.dismiss();
        }
    };

    printBulk = () => printLocationLabels(this.flow, { warehouse: this.place, locations: [], scope: { ...this.baseParams, view: 'created' } });
    setRules = () => this.openRoute('facilities.warehouses.index.details', this.place.public_id, { queryParams: { tab: 'rules' } });
    openBulkZone = () => this.openZone(this.bulk.zone);

    retireMoved = () => retireLocation(this.flow, { locations: [this.moved.from], warehouse: this.place }, { onClose: (done) => done && this.dismiss() });
    printMoved = () => printLocationLabels(this.flow, { warehouse: this.place, locations: this.moved.to });
    openMoved = () => this.openRoute('facilities.locations.index.details', this.moved.from.public_id);
}
