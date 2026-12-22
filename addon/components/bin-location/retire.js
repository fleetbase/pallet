import LocationComponent, { tracked } from '../../utils/pk-location';
import { moveContents } from '../../utils/pk-open';

/** Takes locations out of use for good: what still uses them with a way out of each, then the reason: `{ locations }`. */
export default class BinLocationRetireComponent extends LocationComponent {
    @tracked rows = null;
    @tracked draft = { reason: '', keep_code: true };
    @tracked isChoosing = false;
    /** What was dealt with here, per kind of blocker, so the checks that pass now still say how. */
    @tracked fixed = {};
    #seen = null;

    constructor() {
        super(...arguments);
        this.look();
        this.listen(['stock', 'counts', 'reservations', 'picks'], () => this.look());
    }

    get refs() {
        const { location, locations } = this.args.args;
        return locations?.length ? locations : [location];
    }

    get ref() {
        return this.refs[0];
    }

    get ids() {
        return this.refs.map((row) => row.uuid);
    }

    get isOne() {
        return this.refs.length === 1;
    }

    look = async () => {
        const rows = await this.read('rows', async () => (await this.api.post('bin-locations/retire', { ids: this.ids, dry_run: true })).locations);
        if (!rows || this.isDestroying || !this.isOne) {
            return;
        }
        const [{ blockers }] = rows;
        const kinds = blockers.map((blocker) => blocker.kind);
        this.#seen?.forEach((kind) => {
            if (!kinds.includes(kind) && !this.fixed[kind]) {
                this.fixed = {
                    ...this.fixed,
                    [kind]:
                        {
                            stock: this.intl.t('pallet.ui.locationflows.moved-out'),
                            reservations: this.intl.t('pallet.ui.locationflows.moved-with-the-stock'),
                            picks: this.intl.t('pallet.ui.locationflows.nothing-open-any-more'),
                        }[kind] ?? this.intl.t('pallet.ui.locationflows.done'),
                };
            }
        });
        this.#seen = [...new Set([...(this.#seen ?? []), ...kinds])];
    };

    get one() {
        return this.rows?.[0] ?? null;
    }

    get held() {
        return (this.rows ?? []).filter((row) => row.blockers.length);
    }

    get isClear() {
        return Boolean(this.rows) && !this.held.length;
    }

    get title() {
        if (this.isOne) {
            const { name } = this.refs[0];
            return this.rows && !this.isClear ? this.intl.t('pallet.ui.locationflows.name-cant-be-retired-yet', { name }) : this.intl.t('pallet.ui.locationflows.retire-name', { name });
        }
        return this.rows && !this.isClear
            ? this.intl.t('pallet.ui.locationflows.count-of-all-cant-be-retired', { count: this.held.length, all: this.refs.length })
            : this.intl.t('pallet.ui.locationflows.retire-count-locations', { count: this.refs.length });
    }

    get sub() {
        if (!this.rows) {
            return '';
        }
        if (this.isClear) {
            return this.intl.t('pallet.ui.locationflows.every-check-passes-now');
        }
        return this.isOne
            ? this.intl.t('pallet.ui.locationflows.retiring-takes-a-location-out-of', { count: this.one.blockers.length })
            : this.intl.t('pallet.ui.locationflows.retiring-takes-a-location-out-of-2');
    }

    kindName = (kind) =>
        ({
            stock: this.intl.t('pallet.ui.locationflows.stock'),
            reservations: this.intl.t('pallet.ui.locationflows.reservation'),
            picks: this.intl.t('pallet.ui.locationflows.open-pick-list'),
            rule: this.intl.t('pallet.ui.locationflows.put-away-rule'),
            default: this.intl.t('pallet.ui.locationflows.default-location'),
            count: this.intl.t('pallet.ui.locationflows.open-count'),
        })[kind];

    detailOf(blocker) {
        const { kind } = blocker;
        const what = {
            receiving: this.intl.t('pallet.ui.locationflows.receiving'),
            quarantine: this.intl.t('pallet.ui.locationflows.quarantine'),
            returns: this.intl.t('pallet.ui.locationflows.returns'),
            staging: this.intl.t('pallet.ui.locationflows.staging'),
            damaged: this.intl.t('pallet.ui.locationflows.damaged'),
        };
        return {
            stock: () => this.intl.t('pallet.ui.locationflows.units-units-in-count-skus-names', { units: blocker.units, count: blocker.skus, names: blocker.names.join(', ') }),
            reservations: () => [this.intl.t('pallet.ui.locationflows.units-units', { units: blocker.units }), blocker.orders.join(', ')].filter(Boolean).join(' · '),
            picks: () => this.intl.t('pallet.ui.locationflows.count-lines-on-lists', { count: blocker.lines, lists: blocker.lists.map((list) => list.number).join(', ') }),
            rule: () => this.intl.t('pallet.ui.locationflows.rule-position-sends-stock-here', { position: blocker.position }),
            default: () =>
                this.intl.t('pallet.ui.locationflows.what-default-in-the-warehouse-rules', { what: what[blocker.path.split('.').pop()] ?? this.f.label(blocker.path.split('.').pop()) }),
            count: () => this.intl.t('pallet.ui.locationflows.number-includes-it-not-counted-yet', { number: blocker.number }),
        }[kind]();
    }

    get lines() {
        const { blockers, history } = this.one;
        return [
            ...blockers.map((blocker) => ({
                kind: blocker.kind,
                name: this.kindName(blocker.kind),
                detail: this.detailOf(blocker),
                tone: blocker.kind === 'count' ? 'is-there' : 'is-clash',
                isOpen: true,
            })),
            ...Object.entries(this.fixed)
                .filter(([kind]) => !blockers.some((blocker) => blocker.kind === kind))
                .map(([kind, detail]) => ({ kind, name: this.kindName(kind), detail, tone: 'is-done' })),
            {
                kind: 'history',
                name: this.intl.t('pallet.ui.locationflows.history'),
                detail: this.intl.t('pallet.ui.locationflows.count-movements', { count: history }),
                tone: '',
                isKept: true,
            },
        ];
    }

    get others() {
        return { warehouse: this.args.args.warehouse?.public_id ?? this.args.args.warehouse?.uuid };
    }

    move = () =>
        moveContents(
            this.flow,
            { location: this.refs[0], warehouse: this.args.args.warehouse },
            {
                onClose: (done) => {
                    if (done && !this.isDestroying) {
                        this.fixed = {
                            ...this.fixed,
                            stock: this.intl.t('pallet.ui.locationflows.count-moved-to-names', { count: this.f.num(done.units), names: done.to.map((to) => to.name).join(', ') }),
                        };
                        this.look();
                    }
                },
            }
        );

    chooseOther = () => {
        this.isChoosing = true;
    };

    redirect = async (to) => {
        const done = await this.act('redirect', () => this.api.post(`bin-locations/${this.ids[0]}/redirect`, { to: to?.uuid ?? null }));
        if (done) {
            const text = to ? this.intl.t('pallet.ui.locationflows.now-name', { name: to.name }) : this.intl.t('pallet.ui.locationflows.not-set-any-more');
            this.fixed = { ...this.fixed, default: text, rule: text };
            this.#seen = this.#seen.filter((kind) => kind !== 'default' && kind !== 'rule');
            this.isChoosing = false;
            this.api.changed('warehouses');
            this.look();
        }
    };

    uncount = async () => {
        const numbers = this.one.blockers.filter((blocker) => blocker.kind === 'count').map((blocker) => blocker.number);
        if (await this.act('uncount', () => this.api.post(`bin-locations/${this.ids[0]}/uncount`))) {
            this.fixed = { ...this.fixed, count: this.intl.t('pallet.ui.locationflows.removed-from-numbers', { numbers: numbers.join(', ') }) };
            this.api.changed('counts');
        }
    };

    openPicks = () => {
        const [list] = this.one.blockers.find((blocker) => blocker.kind === 'picks').lists;
        this.args.close();
        this.openRoute('operations.pick-lists.details', list.id);
    };

    get effects() {
        return [
            { what: this.intl.t('pallet.ui.locationflows.put-away-picking-counts'), after: this.intl.t('pallet.ui.locationflows.never-choose-it') },
            { what: this.intl.t('pallet.ui.locationflows.lists-and-search'), after: this.intl.t('pallet.ui.locationflows.hidden-shown-under-retired') },
            { what: this.intl.t('pallet.ui.locationflows.history-and-labels'), after: this.intl.t('pallet.ui.locationflows.kept-reports-still-name-it') },
        ];
    }

    get why() {
        return this.held.map((row) => ({ ...row, why: [...new Set(row.blockers.map((blocker) => this.kindName(blocker.kind)))].join(', ') }));
    }

    save = async () => {
        const done = await this.act('save', () => this.api.post('bin-locations/retire', { ids: this.ids, ...this.draft }));
        if (done) {
            this.told(
                this.isOne
                    ? this.intl.t('pallet.ui.locationflows.name-retired', { name: this.refs[0].name })
                    : this.intl.t('pallet.ui.locationflows.count-locations-retired', { count: done.retired }),
                done.change_set
            );
            this.args.close(done);
        }
    };
}
