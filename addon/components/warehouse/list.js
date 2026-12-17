import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import { getOwner } from '@ember/application';
import { canPopOut, popOut } from '@fleetbase/ember-ui/utils/pop-out';
import { editWarehouse, makeDefaultWarehouse } from '../../utils/pk-open';

const CHECKS = ['address', 'capacity', 'zones', 'locations', 'docks', 'hours', 'manager', 'rules'];
const TYPES = ['standard', 'distribution', 'fulfillment', 'cold-storage', 'hazmat', 'cross-dock', 'returns'];

/** Every warehouse: what it holds, how full it is and what it still needs, as a table or on the map (`group=map`). */
export default class WarehouseListComponent extends PkListBase {
    key = 'warehouses';
    endpoint = 'warehouses/table';
    topics = ['warehouses', 'stock', 'locations'];
    defaultSort = 'name';

    @tracked showsSetup = true;

    async loadCounts() {
        this.read('counts', () => this.api.get('warehouses/counts'));
    }

    get isMap() {
        return this.state.group === 'map';
    }

    show = (group) => this.go({ group });

    get scope() {
        return { ...super.scope, group: null };
    }

    get isNarrowed() {
        return Boolean(this.state.q || this.filters.length || this.view !== 'all');
    }

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.warehouses.all'), count: views.all },
            { id: 'active', label: this.intl.t('pallet.ui.warehouses.active'), count: views.active },
            { id: 'maintenance', label: this.intl.t('pallet.ui.warehouses.maintenance'), count: views.maintenance },
            { id: 'inactive', label: this.intl.t('pallet.ui.warehouses.inactive'), count: views.inactive },
            ...(views.closed ? [{ id: 'closed', label: this.intl.t('pallet.ui.warehouses.closed'), count: views.closed }] : []),
            { id: 'needs_setup', label: this.intl.t('pallet.ui.warehouses.needs-setup'), count: views.needs_setup },
        ];
    }

    get columns() {
        const num = (key) => (row) => ({ text: this.f.num(row[key]) });
        return [
            {
                id: 'name',
                label: this.intl.t('pallet.ui.warehouses.warehouse'),
                sort: 'name',
                cell: (row) => [{ text: row.name, strong: true }, ...(row.is_default ? [{ text: this.intl.t('pallet.ui.warehouses.default'), tone: 'pk-vio' }] : [])],
            },
            { id: 'code', label: this.intl.t('pallet.ui.warehouses.code'), sort: 'code', cell: (row) => ({ text: row.code || '—', mono: Boolean(row.code), muted: !row.code }) },
            {
                id: 'type',
                label: this.intl.t('pallet.ui.warehouses.type'),
                sort: 'type',
                cell: (row) => (TYPES.includes(row.type) ? { text: this.f.label(row.type) } : { text: row.type || '—', tone: 'pk-warn' }),
            },
            { id: 'city', label: this.intl.t('pallet.ui.warehouses.city'), sort: 'city', cell: (row) => ({ text: row.city || '—', muted: !row.city }) },
            { id: 'zones', label: this.intl.t('pallet.ui.warehouses.zones'), align: 'r', sort: 'zones_count', cell: num('zones') },
            { id: 'locations', label: this.intl.t('pallet.ui.warehouses.locations'), align: 'r', sort: 'locations_count', cell: num('locations') },
            { id: 'on_hand', label: this.intl.t('pallet.ui.warehouses.on-hand'), align: 'r', sort: 'on_hand', cell: num('on_hand') },
            {
                id: 'unbinned',
                label: this.intl.t('pallet.ui.warehouses.unbinned'),
                align: 'r',
                sort: 'unbinned',
                cell: (row) => ({ text: this.f.num(row.unbinned), strong: row.unbinned > 0, class: row.unbinned > 0 ? 'pk-t-warn' : '' }),
            },
            {
                id: 'utilization',
                label: this.intl.t('pallet.ui.warehouses.utilisation'),
                cell: (row) =>
                    row.utilization === null
                        ? { text: this.intl.t('pallet.ui.warehouses.no-capacity'), muted: true }
                        : { bar: row.utilization, barTone: row.utilization > 100 ? 'pk-crit' : row.utilization > 90 ? 'pk-warn' : '', text: this.f.pct(row.utilization) },
            },
            {
                id: 'status',
                label: this.intl.t('pallet.ui.warehouses.status'),
                sort: 'status',
                cell: (row) => ({
                    text: this.f.label(row.status),
                    tone: row.status === 'maintenance' ? 'pk-warn' : this.f.tone(row.status === 'closed' ? 'inactive' : row.status),
                    dot: true,
                }),
            },
            { id: 'available', label: this.intl.t('pallet.ui.warehouses.available'), align: 'r', hidden: true, cell: num('available') },
            { id: 'docks', label: this.intl.t('pallet.ui.warehouses.docks'), align: 'r', hidden: true, cell: num('docks') },
            {
                id: 'capacity',
                label: this.intl.t('pallet.ui.warehouses.capacity'),
                align: 'r',
                sort: 'capacity',
                hidden: true,
                cell: (row) => (row.capacity ? { text: this.f.num(row.capacity) } : { text: '—', muted: true }),
            },
            { id: 'country', label: this.intl.t('pallet.ui.warehouses.country'), hidden: true, cell: (row) => ({ text: row.country || '—', muted: !row.country }) },
            { id: 'manager', label: this.intl.t('pallet.ui.warehouses.manager'), hidden: true, cell: (row) => ({ text: row.manager || '—', muted: !row.manager }) },
            { id: 'phone', label: this.intl.t('pallet.ui.warehouses.phone'), hidden: true, cell: (row) => ({ text: row.phone || '—', muted: !row.phone }) },
            { id: 'created', label: this.intl.t('pallet.ui.warehouses.created'), sort: 'created_at', hidden: true, cell: (row) => ({ text: this.f.date(row.created_at) }) },
            { id: 'updated', label: this.intl.t('pallet.ui.warehouses.updated'), sort: 'updated_at', hidden: true, cell: (row) => ({ text: this.f.date(row.updated_at) }) },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.warehouses.is') }];
        const choose = (key, label, values, name = this.f.label) => ({
            key,
            label,
            type: 'select',
            options: values.map((value) => ({ value, label: name(value) })),
            ops: is,
            params: (op, value) => ({ [key]: value }),
        });
        return [
            choose('type', this.intl.t('pallet.ui.warehouses.type'), this.counts.types ?? TYPES),
            choose('country', this.intl.t('pallet.ui.warehouses.country'), this.counts.countries ?? [], (value) => value),
            choose('status', this.intl.t('pallet.ui.warehouses.status'), ['active', 'maintenance', 'inactive', 'closed']),
        ];
    }

    /* ── What each one still needs ──────────────────────────────────────── */

    get setup() {
        return (this.counts.setup ?? [])
            .filter((row) => row.missing)
            .map((row) => ({
                ...row,
                cells: CHECKS.map((key) => ({ key, isDone: row.checks[key], note: key === 'address' && row.has_place && !row.placed ? '0, 0' : null })),
                first: CHECKS.find((key) => !row.checks[key]),
            }));
    }

    get checkNames() {
        return [
            this.intl.t('pallet.ui.warehouses.address'),
            this.intl.t('pallet.ui.warehouses.capacity'),
            this.intl.t('pallet.ui.warehouses.zones'),
            this.intl.t('pallet.ui.warehouses.locations'),
            this.intl.t('pallet.ui.warehouses.docks'),
            this.intl.t('pallet.ui.warehouses.hours'),
            this.intl.t('pallet.ui.warehouses.manager'),
            this.intl.t('pallet.ui.warehouses.rules'),
        ];
    }

    finish = (row) => {
        const tab = { zones: 'structure', locations: 'structure', docks: 'docks', rules: 'rules' }[row.first];
        return tab ? this.openTab(row, tab) : editWarehouse(this.flow, { id: row.public_id, focus: row.first });
    };

    /* ── Actions ────────────────────────────────────────────────────────── */

    open = (row) => this.openRoute('facilities.warehouses.index.details', row.public_id);
    openTab = (row, tab) => this.openRoute('facilities.warehouses.index.details', row.public_id, { queryParams: { tab } });
    create = () => editWarehouse(this.flow);
    edit = (row) => editWarehouse(this.flow, { id: row.public_id });
    chooseDefault = (row) => makeDefaultWarehouse(this.flow, { warehouse: row?.uuid ? row : null });
    printLabels = (row) => this.openTab(row, 'labels');
    remove = (row) => this.flow.dialog('warehouse/delete', { warehouse: row }, { width: 560, label: this.intl.t('pallet.ui.warehouses.delete-warehouse') });
    onMap = (row) => this.go({ group: 'map', q: row.name });

    ownWindow = (row) => {
        const owner = getOwner(this);
        const url = `/pallet/facilities/warehouses/${row.public_id}`;
        return canPopOut(owner) ? popOut(owner, url, { title: row.name }) : this.open(row);
    };

    setStatus = async (row, status) => {
        const was = row.status;
        const set = (value) => this.act('status', () => this.api.post(`warehouses/${row.public_id}/status`, { status: value }));
        if (!(await set(status))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
            return;
        }
        this.api.changed('warehouses');
        this.flow.toast({
            text: this.intl.t('pallet.ui.warehouses.name-is-status', { name: row.name, status: this.f.label(status).toLowerCase() }),
            action: { label: this.intl.t('pallet.ui.warehouses.undo'), fn: async () => (await set(was)) && this.api.changed('warehouses') },
        });
    };

    setAll = async (status) => {
        const rows = this.pickedRows;
        const refused = [];
        for (const row of rows) {
            if (!(await this.act('status', () => this.api.post(`warehouses/${row.public_id}/status`, { status })))) {
                refused.push(this.error);
            }
        }
        this.clearPicked();
        this.api.changed('warehouses');
        this.flow.toast(
            refused.length
                ? {
                      text: this.intl.t('pallet.ui.warehouses.done-changed-left-not-why', { done: rows.length - refused.length, left: refused.length, why: refused[0] }),
                      tone: 'crit',
                      sticky: true,
                  }
                : this.intl.t('pallet.ui.warehouses.count-warehouses-changed', { count: rows.length })
        );
    };

    export = async () => {
        const ids = this.pickedIds.length ? { ids: this.pickedIds } : this.scope;
        if (!(await this.act('export', () => this.api.download('warehouses/table/export', ids, { fileName: 'warehouses.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
