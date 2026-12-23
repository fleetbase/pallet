import PkListBase from '../../utils/pk-list';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { createWave, releaseWave } from '../../utils/pk-open';

/** Every wave: which orders are picked together, and how far they are. */
export default class WaveListComponent extends PkListBase {
    key = 'waves';
    endpoint = 'picking/waves';
    topics = ['waves', 'picks'];
    words = new FulfilWords(this.intl);

    @tracked place = null;

    loadCounts() {
        return this.read('counts', () => this.api.get('picking/waves/stats', { warehouse: this.warehouse }));
    }

    get warehouse() {
        return this.filters.find((filter) => filter.field === 'warehouse')?.value ?? null;
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.fulfil.all') },
            { id: 'pending', label: this.intl.t('pallet.ui.fulfil.pending'), count: counts.pending },
            { id: 'released', label: this.intl.t('pallet.ui.fulfil.released'), count: counts.released },
            { id: 'in_progress', label: this.intl.t('pallet.ui.fulfil.in-progress'), count: counts.in_progress },
            { id: 'done', label: this.intl.t('pallet.ui.fulfil.done'), count: counts.done },
            { id: 'empty', label: this.intl.t('pallet.ui.fulfil.empty'), count: counts.empty },
        ];
    }

    get fields() {
        return [
            {
                key: 'warehouse',
                label: this.intl.t('pallet.ui.fulfil.warehouse'),
                type: 'pick',
                endpoint: 'warehouses',
                ops: [{ id: 'is', label: this.intl.t('pallet.ui.fulfil.is') }],
                params: (op, value) => ({ warehouse: value }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        return [
            { id: 'number', label: this.intl.t('pallet.ui.fulfil.wave'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'name', label: this.intl.t('pallet.ui.fulfil.name'), sort: 'name', cell: (row) => ({ text: f.text(row.name), muted: !row.name }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.fulfil.warehouse'), cell: (row) => ({ text: f.text(row.warehouse) }) },
            { id: 'orders', label: this.intl.t('pallet.ui.fulfil.orders'), align: 'r', cell: (row) => ({ text: f.num(row.orders) }) },
            { id: 'lists', label: this.intl.t('pallet.ui.fulfil.lists'), align: 'r', cell: (row) => ({ text: f.num(row.lists) }) },
            { id: 'units', label: this.intl.t('pallet.ui.fulfil.units'), align: 'r', cell: (row) => ({ text: f.num(row.units) }) },
            { id: 'picked', label: this.intl.t('pallet.ui.fulfil.picked'), cell: (row) => ({ text: `${f.num(row.picked)} / ${f.num(row.units)}` }) },
            { id: 'state', label: this.intl.t('pallet.ui.fulfil.status'), cell: (row) => this.words.wave(row) },
            { id: 'created_at', label: this.intl.t('pallet.ui.fulfil.created'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.when(row.created_at) }) },
        ];
    }

    open = (row) => this.openRoute('operations.waves.details', row.public_id);

    create = () => createWave(this.flow, {}, { onClose: (made) => made?.public_id && this.open(made) });

    release = (row) => releaseWave(this.flow, { wave: row }, { onClose: (done) => done && this.open(row) });

    cancel = async (row) => {
        const yes = await this.flow.confirm({
            title: this.intl.t('pallet.ui.fulfil.cancel-number', { number: row.number }),
            body: this.intl.t('pallet.ui.fulfil.its-pick-lists-go-away-and'),
            accept: this.intl.t('pallet.ui.fulfil.cancel-wave'),
            cancel: this.intl.t('pallet.ui.fulfil.keep-it'),
            danger: true,
        });
        if (yes && (await this.act('cancel', () => this.api.post(`picking/waves/${row.public_id}/cancel`)))) {
            this.api.changed('waves', 'picks', 'sales-orders', 'reservations');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-cancelled', { number: row.number }) });
        }
    };
}
