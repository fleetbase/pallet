import PkComponent, { tracked } from '../../utils/pk-component';
import HoldWords from '../../utils/hold-words';
import { fromField } from '../../utils/local-time';

/** Pins a hold to the locations it will be picked from and puts it on a pick list. `@args.id`. */
export default class InventoryHoldAllocateComponent extends PkComponent {
    words = new HoldWords(this.intl);
    @tracked record = null;
    @tracked choices = null;
    @tracked rule = 'fefo';
    @tracked takes = {};
    @tracked list = '';
    @tracked pickBy = '';

    constructor() {
        super(...arguments);
        this.load();
    }

    async load() {
        await Promise.resolve();
        const { id } = this.args.args;
        await Promise.all([this.read('record', () => this.api.get(`holds/${id}`)), this.read('choices', () => this.api.get(`holds/${id}/choices`))]);
        if (this.record && this.choices && !this.isDestroying) {
            this.setRule(this.rule);
        }
    }

    get badges() {
        return [this.words.state(this.record), this.words.type(this.record)];
    }

    get sub() {
        const { record } = this;
        return [record?.product?.name, record && this.f.num(record.quantity), record && this.words.against(record.against), record?.warehouse?.name].filter(Boolean).join(' · ');
    }

    get rules() {
        return [
            { id: 'fefo', name: this.intl.t('pallet.ui.reservations.in-pick-order') },
            { id: 'closest', name: this.intl.t('pallet.ui.reservations.closest') },
            { id: 'manual', name: this.intl.t('pallet.ui.reservations.manual') },
        ];
    }

    setRule = (rule) => {
        this.rule = rule;
        if (rule === 'manual') {
            return;
        }
        const open = this.choices.rows.filter((row) => !row.stop);
        const order = rule === 'closest' ? [...open].sort((a, b) => (a.walk < b.walk ? -1 : a.walk > b.walk ? 1 : 0)) : [...open].sort((a, b) => this.rank(a, b));
        let left = this.record.quantity;
        this.takes = Object.fromEntries(
            order.map((row) => {
                const take = Math.min(left, row.free);
                left -= take;
                return [row.uuid, take];
            })
        );
    };

    /** The server numbers the rows in pick order; the hold's own row may have nothing else free and so no number, then its place is by expiry. */
    rank(a, b) {
        const of = (row) => (row.expires ? Date.parse(row.expires) : Infinity);
        return of(a) - of(b) || (Number(a.fefo) || 0) - (Number(b.fefo) || 0);
    }

    get rows() {
        const stops = {
            other_warehouse: this.intl.t('pallet.ui.reservations.another-warehouse'),
            other_lot: this.intl.t('pallet.ui.reservations.another-lot'),
            not_pickable: this.intl.t('pallet.ui.reservations.not-for-picking'),
        };
        const first = Object.keys(this.takes).find((uuid) => this.takes[uuid] > 0);
        return this.choices.rows.map((row) => ({
            ...row,
            place:
                row.stop === 'other_warehouse'
                    ? `${row.warehouse} · ${row.location ?? this.intl.t('pallet.ui.reservations.unbinned')}`
                    : (row.location ?? this.intl.t('pallet.ui.reservations.unbinned')),
            take: this.takes[row.uuid] ?? 0,
            note: row.stop
                ? { text: stops[row.stop], muted: true }
                : row.uuid === first && this.rule !== 'manual'
                  ? { text: this.rule === 'closest' ? this.intl.t('pallet.ui.reservations.closest') : this.intl.t('pallet.ui.reservations.first-to-go'), tone: 'pk-ok' }
                  : row.is_home
                    ? { text: this.intl.t('pallet.ui.reservations.held-here-now'), muted: true }
                    : { text: '', muted: true },
        }));
    }

    type = (row, event) => {
        this.rule = 'manual';
        this.takes = { ...this.takes, [row.uuid]: Math.min(row.free, Math.max(0, parseInt(event.target.value, 10) || 0)) };
    };

    get total() {
        return Object.values(this.takes).reduce((sum, take) => sum + take, 0);
    }

    get gap() {
        return this.record.quantity - this.total;
    }

    get picked() {
        return this.rows.filter((row) => row.take > 0);
    }

    get effects() {
        const { f } = this;
        return [
            { key: 'any', name: this.intl.t('pallet.ui.reservations.reserved-location-open'), before: f.num(this.record.quantity), after: '0' },
            ...this.picked.flatMap((row) => [
                { key: `${row.uuid}-a`, name: this.intl.t('pallet.ui.reservations.allocated-at-place', { place: row.place }), before: '0', after: f.num(row.take), isStrong: true },
                {
                    key: `${row.uuid}-b`,
                    name: this.intl.t('pallet.ui.reservations.available-at-place', { place: row.place }),
                    before: f.num(row.available),
                    after: f.num(row.free - row.take),
                },
            ]),
        ];
    }

    get listName() {
        return this.choices.lists.find((list) => list.uuid === this.list)?.number ?? this.intl.t('pallet.ui.reservations.a-new-pick-list');
    }

    get writes() {
        const start = this.choices.lists.find((list) => list.uuid === this.list)?.lines ?? 0;
        return this.picked.map((row, index) => ({ ...row, line: this.intl.t('pallet.ui.reservations.list-line-n', { list: this.listName, n: start + index + 1 }) }));
    }

    get isBacked() {
        return this.choices.backing >= this.record.quantity;
    }

    save = async () => {
        const record = await this.act('save', () =>
            this.api.post(`holds/${this.record.public_id}/allocate`, {
                from: this.picked.map((row) => ({ inventory: row.uuid, quantity: row.take })),
                pick_list: this.list || null,
                pick_by: fromField(this.pickBy),
            })
        );
        if (record) {
            this.api.changed('holds', 'stock', 'locations', 'pick-lists');
            this.flow.toast({
                text: this.intl.t('pallet.ui.reservations.n-on-list', { n: this.f.num(this.record.quantity), list: record.list.number }),
                action: { label: this.intl.t('pallet.ui.reservations.open'), fn: () => this.openRoute('operations.pick-lists.details', record.list.id) },
            });
            this.args.close(record);
        }
    };
}
