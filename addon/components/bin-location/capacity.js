import LocationComponent, { tracked } from '../../utils/pk-location';
import { moveContents } from '../../utils/pk-open';

/** Capacity of many locations at once, then row by row: `{ locations, warehouse }`. */
export default class BinLocationCapacityComponent extends LocationComponent {
    @tracked rows = null;
    @tracked way = 'set';
    @tracked amount = null;
    @tracked fresh = {};
    @tracked also = { max_weight: false, size: false, topup: true };
    @tracked draft = { max_weight: null, length: null, width: null, height: null };

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock'], () => this.load());
        this.args.guard?.(() =>
            this.changes.length
                ? {
                      title: this.intl.t('pallet.ui.locationflows.leave-without-saving'),
                      body: this.intl.t('pallet.ui.locationflows.count-changes-are-not-saved', { count: this.changes.length }),
                      accept: this.intl.t('pallet.ui.locationflows.leave'),
                      cancel: this.intl.t('pallet.ui.locationflows.keep-editing'),
                      danger: true,
                      icon: 'warning',
                  }
                : null
        );
    }

    load = () => this.read('rows', async () => (await this.api.get('bin-locations/choose', { ids: this.args.args.locations.slice(0, 100).map((row) => row.uuid) })).locations);

    get ways() {
        return [
            { id: 'set', label: this.intl.t('pallet.ui.locationflows.set-to') },
            { id: 'add', label: this.intl.t('pallet.ui.locationflows.increase-by') },
            { id: 'cut', label: this.intl.t('pallet.ui.locationflows.decrease-by') },
            { id: 'share', label: '%' },
        ];
    }

    get suffix() {
        return this.way === 'share' ? this.intl.t('pallet.ui.locationflows.of-now') : this.intl.t('pallet.ui.locationflows.units');
    }

    get sub() {
        const rows = this.rows ?? [];
        const racks = [...new Set(rows.map(this.rackOf).filter(Boolean))];
        return racks.length === 1
            ? this.intl.t('pallet.ui.locationflows.count-locations-rack-rack', { count: rows.length, rack: racks[0] })
            : this.intl.t('pallet.ui.locationflows.count-locations', { count: rows.length });
    }

    applyAll = () => {
        const change = { set: () => this.amount, add: (now) => now + this.amount, cut: (now) => Math.max(0, now - this.amount), share: (now) => Math.round((now * this.amount) / 100) }[
            this.way
        ];
        this.fresh = Object.fromEntries(this.rows.map((row) => [row.uuid, change(row.capacity)]));
        this.error = null;
    };

    setAmount = (event) => {
        this.amount = event.target.value === '' ? null : Number(event.target.value);
    };

    setRow = (row, event) => {
        const { value } = event.target;
        this.fresh = { ...this.fresh, [row.uuid]: value === '' ? null : Number(value) };
        this.error = null;
    };

    get lines() {
        return (this.rows ?? []).map((row) => {
            const next = this.fresh[row.uuid] ?? row.capacity;
            const isChanged = next !== row.capacity;
            const level = next > 0 ? (row.on_hand / next) * 100 : null;
            const isLow = isChanged && next < row.on_hand && next < row.capacity;
            return {
                ...row,
                next,
                isChanged,
                level,
                text: this.f.pct(level === null ? null : Math.round(level)),
                tone: this.levelTone(level),
                isLow,
                spill: Math.ceil(row.on_hand - next),
                kilos: this.also.max_weight && this.draft.max_weight !== null ? this.draft.max_weight : row.max_weight,
            };
        });
    }

    get low() {
        return this.lines.filter((row) => row.isLow);
    }

    /** What is sent for each location that changes. */
    get changes() {
        const { max_weight, length, width, height } = this.draft;
        return this.lines
            .map((row) => ({
                id: row.uuid,
                ...(row.isChanged ? { capacity: row.next, ...(this.also.topup && row.topup_max !== null ? { topup_max: row.next } : {}) } : {}),
                ...(this.also.max_weight && max_weight !== null && max_weight !== row.max_weight ? { max_weight } : {}),
                ...(this.also.size && [length, width, height].some(Boolean) ? { dimensions: { length, width, height, unit: 'mm' } } : {}),
            }))
            .filter((row) => Object.keys(row).length > 1);
    }

    raise = (row) => {
        this.fresh = { ...this.fresh, [row.uuid]: row.on_hand };
    };

    moveOut = (row) => moveContents(this.flow, { location: this.refOf(row), warehouse: row.warehouse, quantity: row.spill });

    save = async () => {
        const done = await this.act('save', () => this.api.post('bin-locations/capacity', { rows: this.changes }));
        if (done) {
            this.told(this.intl.t('pallet.ui.locationflows.count-locations-changed', { count: done.changed }), done.change_set);
            this.args.close(done);
        }
    };
}
