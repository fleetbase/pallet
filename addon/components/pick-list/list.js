import PkListBase from '../../utils/pk-list';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { createPickList, assignPicks, fulfilSettings } from '../../utils/pk-open';

/** Every pick list, by how far it is and who walks it. */
export default class PickListListComponent extends PkListBase {
    key = 'picks';
    endpoint = 'picking/lists';
    topics = ['picks', 'waves'];
    words = new FulfilWords(this.intl);

    @tracked staff = [];

    async loadCounts() {
        this.read('counts', () => this.api.get('picking/lists/stats', { warehouse: this.valueOf('warehouse'), picker: this.valueOf('picker') }));
        if (!this.staff.length) {
            this.read('staff', () => this.api.get('picking/staff'));
        }
    }

    valueOf(key) {
        return this.filters.find((filter) => filter.field === key)?.value ?? null;
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.fulfil.all') },
            { id: 'to_pick', label: this.intl.t('pallet.ui.fulfil.to-pick'), count: counts.to_pick },
            { id: 'in_progress', label: this.intl.t('pallet.ui.fulfil.in-progress'), count: counts.in_progress },
            { id: 'short', label: this.intl.t('pallet.ui.fulfil.short'), count: counts.short },
            { id: 'done', label: this.intl.t('pallet.ui.fulfil.done'), count: counts.done },
            { id: 'empty', label: this.intl.t('pallet.ui.fulfil.empty'), count: counts.empty },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.fulfil.is') }];
        return [
            {
                key: 'picker',
                label: this.intl.t('pallet.ui.fulfil.picker'),
                type: 'select',
                options: this.pickers.map((one) => ({ value: one.id, label: one.name })),
                ops: is,
                params: (op, value) => ({ picker: value }),
            },
            { key: 'warehouse', label: this.intl.t('pallet.ui.fulfil.warehouse'), type: 'pick', endpoint: 'warehouses', ops: is, params: (op, value) => ({ warehouse: value }) },
            { key: 'wave', label: this.intl.t('pallet.ui.fulfil.wave'), type: 'pick', endpoint: 'picking/waves', ops: is, params: (op, value) => ({ wave: value }) },
        ];
    }

    get pickers() {
        return [
            { id: 'me', name: this.intl.t('pallet.ui.fulfil.me') },
            { id: 'none', name: this.intl.t('pallet.ui.fulfil.unassigned') },
            ...this.staff.map((person) => ({ id: person.uuid, name: person.name })),
        ];
    }

    get picker() {
        const value = this.valueOf('picker');
        return value ? (this.pickers.find((one) => one.id === value)?.name ?? '—') : this.intl.t('pallet.ui.fulfil.anyone');
    }

    setPicker = (one, close) => {
        close();
        const rest = this.filters.filter((filter) => filter.field !== 'picker');
        this.setFilters(one ? [...rest, { field: 'picker', op: 'is', value: one.id, text: one.name }] : rest);
        this.loadCounts();
    };

    get columns() {
        const { f } = this;
        return [
            { id: 'number', label: this.intl.t('pallet.ui.fulfil.pick-list'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            {
                id: 'wave',
                label: this.intl.t('pallet.ui.fulfil.wave'),
                cell: (row) => (row.wave ? { text: row.wave.number, mono: true, title: row.wave.name } : { text: this.intl.t('pallet.ui.fulfil.none'), muted: true }),
            },
            { id: 'zone', label: this.intl.t('pallet.ui.fulfil.zone'), cell: (row) => ({ text: row.zone?.code ?? '—', title: row.zone?.name }) },
            { id: 'stops', label: this.intl.t('pallet.ui.fulfil.stops'), align: 'r', cell: (row) => ({ text: f.num(row.stops) }) },
            { id: 'picked', label: this.intl.t('pallet.ui.fulfil.picked'), cell: (row) => ({ text: `${f.num(row.picked)} / ${f.num(row.units)}` }) },
            {
                id: 'picker',
                label: this.intl.t('pallet.ui.fulfil.picker'),
                cell: (row) => ({ text: row.picker?.name ?? (row.state === 'empty' ? '—' : this.intl.t('pallet.ui.fulfil.unassigned')), muted: !row.picker }),
            },
            { id: 'state', label: this.intl.t('pallet.ui.fulfil.status'), cell: (row) => this.words.list(row) },
            { id: 'orders', label: this.intl.t('pallet.ui.fulfil.orders'), align: 'r', hidden: true, cell: (row) => ({ text: f.num(row.orders) }) },
            { id: 'created_at', label: this.intl.t('pallet.ui.fulfil.created'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.when(row.created_at) }) },
        ];
    }

    open = (row) => this.openRoute('operations.pick-lists.details', row.public_id);

    pick = (row) => this.openRoute('operations.pick-lists.pick', row.public_id);

    canPick = (row) => ['to_pick', 'in_progress', 'paused', 'asked'].includes(row.state);

    create = () => createPickList(this.flow, {}, { onClose: (made) => made?.length === 1 && this.open({ public_id: made[0].public_id }) });

    assign = (rows) => assignPicks(this.flow, { lists: rows }, { onClose: (done) => done && this.clearPicked() });

    get assignable() {
        return this.pickedRows.filter(this.canPick);
    }

    settings = () => fulfilSettings(this.flow);
}
