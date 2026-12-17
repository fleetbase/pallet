import PkListBase from '../../utils/pk-list';
import CountWords from '../../utils/count-words';
import { tracked } from '@glimmer/tracking';
import { planCount } from '../../utils/pk-open';

const CLASS_TONES = { A: 'pk-crit', B: 'pk-warn', C: 'pk-neu' };

/** Every cycle count, and under it the programme that plans them by what a product is worth. */
export default class CycleCountListComponent extends PkListBase {
    key = 'counts';
    endpoint = 'counts';
    topics = ['counts', 'stock'];
    words = new CountWords(this.intl);

    @tracked programme = null;
    @tracked place = null;

    async loadCounts() {
        this.read('counts', () => this.api.get('counts/counts', { warehouse: this.warehouse }));
        this.read('programme', () => this.api.get('counts/programme'));
        if (this.warehouse && !this.place) {
            this.read('place', async () => {
                const { data = [] } = await this.api.get('warehouses/table', { limit: 200 });
                return data.find((row) => row.uuid === this.warehouse) ?? null;
            });
        }
    }

    get warehouse() {
        return this.filters.find((filter) => filter.field === 'warehouse')?.value ?? null;
    }

    setWarehouse = (row) => {
        this.place = row;
        const rest = this.filters.filter((filter) => filter.field !== 'warehouse');
        this.setFilters(row ? [...rest, { field: 'warehouse', op: 'is', value: row.uuid, text: row.name }] : rest);
    };

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.counts.all'), count: views.all },
            { id: 'planned', label: this.intl.t('pallet.ui.counts.planned'), count: views.planned },
            { id: 'counting', label: this.intl.t('pallet.ui.counts.counting'), count: views.counting },
            { id: 'review', label: this.intl.t('pallet.ui.counts.review'), count: views.review },
            { id: 'posted', label: this.intl.t('pallet.ui.counts.posted'), count: views.posted },
            { id: 'rejected', label: this.intl.t('pallet.ui.counts.rejected'), count: views.rejected },
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.counts.is') }];
        return [
            { key: 'warehouse', label: this.intl.t('pallet.ui.counts.warehouse'), type: 'pick', endpoint: 'warehouses', ops: is, params: (op, value) => ({ warehouse: value }) },
            {
                key: 'type',
                label: this.intl.t('pallet.ui.counts.type'),
                type: 'select',
                options: ['zone', 'spot', 'standard', 'abc'].map((type) => ({ value: type, label: this.words.type({ type }).text })),
                ops: is,
                params: (op, value) => ({ type: value }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        return [
            { id: 'number', label: this.intl.t('pallet.ui.counts.count'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.counts.warehouse'), cell: (row) => ({ text: f.text(row.warehouse?.name) }) },
            { id: 'scope', label: this.intl.t('pallet.ui.counts.scope'), cell: (row) => ({ text: this.words.scope(row.scope) }) },
            { id: 'type', label: this.intl.t('pallet.ui.counts.type'), sort: 'type', cell: (row) => this.words.type(row) },
            { id: 'scheduled_at', label: this.intl.t('pallet.ui.counts.scheduled'), sort: 'scheduled_at', cell: (row) => ({ text: f.when(row.scheduled_at), muted: !row.scheduled_at }) },
            {
                id: 'counter',
                label: this.intl.t('pallet.ui.counts.counter'),
                cell: (row) => ({ text: row.counter ? `${row.counter}${row.others ? ` +${row.others}` : ''}` : this.intl.t('pallet.ui.counts.unassigned'), muted: !row.counter }),
            },
            { id: 'lines', label: this.intl.t('pallet.ui.counts.lines'), align: 'r', cell: (row) => ({ text: f.num(row.lines) }) },
            { id: 'accuracy', label: this.intl.t('pallet.ui.counts.accuracy'), align: 'r', cell: (row) => ({ text: f.pct(row.accuracy), muted: row.accuracy === null }) },
            { id: 'state', label: this.intl.t('pallet.ui.counts.status'), cell: (row) => this.words.state(row) },
            { id: 'created_at', label: this.intl.t('pallet.ui.counts.created'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.date(row.created_at) }) },
        ];
    }

    /* ── The programme ──────────────────────────────────────────────────── */

    get classes() {
        return (this.programme?.classes ?? []).map((row) => ({ ...row, tone: CLASS_TONES[row.class] }));
    }

    get days() {
        return (this.programme?.calendar ?? []).map((day) => ({
            date: day.date,
            name: this.f.date(day.date),
            badges: [
                ...day.planned.map((count) => ({ key: count.id, id: count.id, text: this.words.scope(count.scope), title: count.warehouse, tone: 'pk-info' })),
                ...day.due.map((due) => ({
                    key: `${due.warehouse}-${due.class}`,
                    text: this.intl.t('pallet.ui.counts.class-name-n', { name: due.class, n: due.products }),
                    title: this.intl.t('pallet.ui.counts.n-products-of-class-name-due', { n: due.products, name: due.class, warehouse: due.warehouse }),
                    tone: 'pk-vio',
                })),
            ],
        }));
    }

    get places() {
        return (this.programme?.warehouses ?? []).map((warehouse) => warehouse.name).join(', ');
    }

    get lead() {
        const days = this.programme?.settings?.lead_days ?? 2;
        return this.programme?.on ? this.intl.t('pallet.ui.counts.counts-are-made-days-days-ahead', { days }) : this.intl.t('pallet.ui.counts.the-programme-is-off-what-is');
    }

    editProgramme = () =>
        this.flow.sheet(
            'cycle-count/programme',
            { programme: this.programme },
            { width: 640, label: this.intl.t('pallet.ui.counts.edit-programme'), onClose: (body) => body && (this.programme = body) }
        );

    openReport = () => this.openRoute('operations.cycle-counts.variance');

    open = (row) => this.openRoute('operations.cycle-counts.details', row.public_id ?? row.id);

    plan = () => planCount(this.flow, this.place ? { warehouse: this.place } : {}, { onClose: (made) => made?.public_id && this.open(made) });

    countNow = (row) => this.openRoute('operations.cycle-counts.count', row.public_id);

    canCount = (row) => ['planned', 'assigned', 'counting', 'recount'].includes(row.state) && row.stage !== 'recount_pending';

    copy = async (row) => {
        await navigator.clipboard.writeText(row.number);
        this.flow.toast({ text: this.intl.t('pallet.ui.counts.number-copied', { number: row.number }) });
    };

    export = () => this.act('export', () => this.api.download('counts/export', this.scope, { fileName: 'cycle-counts.csv' }));
}
