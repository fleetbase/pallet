import LocationComponent, { tracked } from '../../utils/pk-location';
import { openLocationCard } from '../../utils/pk-open';

/** Stops put-away, picking or counting in locations, saying first what that changes: `{ location, locations, warehouse }`. */
export default class BinLocationBlockComponent extends LocationComponent {
    @tracked rows = null;
    @tracked draft = { reason: 'damaged', other: '', when: 'hand', until: '', note: '', putaway: true, picking: true, counting: false };
    @tracked effects = null;

    constructor() {
        super(...arguments);
        this.read('rows', async () => (await this.api.get('bin-locations/choose', { ids: this.refs.slice(0, 100).map((row) => row.uuid) })).locations);
        this.look();
    }

    get refs() {
        const { location, locations } = this.args.args;
        return locations?.length ? locations : [location];
    }

    get ids() {
        return this.refs.map((row) => row.uuid);
    }

    get isOne() {
        return this.refs.length === 1;
    }

    get title() {
        return this.isOne
            ? this.intl.t('pallet.ui.locationflows.block-name', { name: this.refs[0].name })
            : this.intl.t('pallet.ui.locationflows.block-count-locations', { count: this.refs.length });
    }

    get sub() {
        const [row] = this.rows ?? [];
        if (!row) {
            return '';
        }
        const held = this.rows.reduce((sum, one) => sum + one.on_hand, 0);
        const units = this.intl.t('pallet.ui.locationflows.count-holds-units', { count: held });
        return this.isOne
            ? [
                  this.zoneCode(row.zone),
                  row.rack && this.intl.t('pallet.ui.locationflows.rack-rack', { rack: row.rack }),
                  row.shelf && this.intl.t('pallet.ui.locationflows.shelf-shelf', { shelf: row.shelf }),
                  units,
              ]
                  .filter(Boolean)
                  .join(' · ')
            : [
                  this.refs
                      .slice(0, 4)
                      .map((one) => one.name)
                      .join(', '),
                  units,
              ].join(' · ');
    }

    get reasons() {
        return [
            { id: 'damaged', label: this.intl.t('pallet.ui.locationflows.damaged-rack') },
            { id: 'counting', label: this.intl.t('pallet.ui.locationflows.count-in-progress') },
            { id: 'maintenance', label: this.intl.t('pallet.ui.locationflows.maintenance') },
            { id: 'quality', label: this.intl.t('pallet.ui.locationflows.quality-hold') },
            { id: 'other', label: this.intl.t('pallet.ui.locationflows.other') },
        ];
    }

    get reason() {
        return this.draft.reason === 'other' ? this.draft.other.trim() : this.reasons.find((row) => row.id === this.draft.reason).label;
    }

    get stops() {
        return ['putaway', 'picking', 'counting'].filter((stop) => this.draft[stop]);
    }

    get stopRows() {
        return Object.entries(this.stopNames).map(([id, label]) => ({ id, label, isOn: this.draft[id] }));
    }

    didPut(field, key) {
        if (['putaway', 'picking', 'counting'].includes(key)) {
            this.look();
        }
    }

    /** What blocking would do, as the server works it out; nothing is written. */
    look = () => {
        this.loadError = null;
        this.read('effects', async () => (await this.api.post('bin-locations/block', { ids: this.ids, stops: this.stops, dry_run: true })).effects);
    };

    get lines() {
        const { stock, holds, picks, rules, counts } = this.effects;
        const { putaway, picking, counting } = this.draft;
        const places = (hold) =>
            hold.to
                .map((to) => this.intl.t('pallet.ui.locationflows.count-to-name', { count: to.quantity, name: to.location ?? this.intl.t('pallet.ui.locationflows.unbinned-stock') }))
                .join(', ');
        return [
            {
                what: this.intl.t('pallet.ui.locationflows.stock-held-here'),
                now: stock.units ? this.intl.t('pallet.ui.locationflows.units-units-count-skus', { units: stock.units, count: stock.skus }) : this.intl.t('pallet.ui.locationflows.none'),
                after: !stock.units
                    ? '—'
                    : picking
                      ? this.intl.t('pallet.ui.locationflows.stays-here-cannot-be-picked')
                      : this.intl.t('pallet.ui.locationflows.stays-here-can-still-be-picked'),
            },
            ...holds.map((hold) => ({
                what: this.intl.t('pallet.ui.locationflows.reservation'),
                now: hold.order
                    ? this.intl.t('pallet.ui.locationflows.count-product-for-order', { count: hold.quantity, product: hold.product, order: hold.order })
                    : this.intl.t('pallet.ui.locationflows.count-product', { count: hold.quantity, product: hold.product }),
                after: [
                    hold.to.length && this.intl.t('pallet.ui.locationflows.moves-places', { places: places(hold) }),
                    hold.stays && this.intl.t('pallet.ui.locationflows.count-stay-held-here-short-elsewhere', { count: hold.stays }),
                ]
                    .filter(Boolean)
                    .join('; '),
                isShort: hold.stays > 0,
            })),
            ...(!picking && stock.reserved
                ? [
                      {
                          what: this.intl.t('pallet.ui.locationflows.reservations'),
                          now: this.intl.t('pallet.ui.locationflows.count-units', { count: stock.reserved }),
                          after: this.intl.t('pallet.ui.locationflows.stay-here'),
                      },
                  ]
                : []),
            ...picks.map((pick) => ({
                what: this.intl.t('pallet.ui.locationflows.open-pick-line'),
                now: this.intl.t('pallet.ui.locationflows.list-line-line-count-units', { list: pick.number, line: pick.line, count: pick.quantity }),
                after: pick.moves ? this.intl.t('pallet.ui.locationflows.goes-where-its-reservation-goes') : this.intl.t('pallet.ui.locationflows.stays-here-the-picker-cannot-take'),
                isShort: !pick.moves,
            })),
            {
                what: this.intl.t('pallet.ui.locationflows.put-away-rules'),
                now: rules.length
                    ? this.intl.t('pallet.ui.locationflows.count-rules-numbers-could-choose-it', { count: rules.length, numbers: rules.map((rule) => rule.position).join(', ') })
                    : this.intl.t('pallet.ui.locationflows.none-names-it'),
                after: putaway ? this.intl.t('pallet.ui.locationflows.skipped') : this.intl.t('pallet.ui.locationflows.can-still-choose-it'),
            },
            ...counts.map((count) => ({
                what: this.intl.t('pallet.ui.locationflows.count-number', { number: count.number }),
                now: this.intl.t('pallet.ui.locationflows.includes-it'),
                after: counting ? this.intl.t('pallet.ui.locationflows.left-out-of-the-count') : this.intl.t('pallet.ui.locationflows.still-counted'),
            })),
        ];
    }

    get pickers() {
        return this.effects?.picks.filter((pick) => pick.picker && pick.status === 'in_progress') ?? [];
    }

    get problem() {
        if (!this.stops.length) {
            return this.intl.t('pallet.ui.locationflows.choose-at-least-one-thing-to');
        }
        return this.reason ? null : this.intl.t('pallet.ui.locationflows.say-why-it-is-blocked');
    }

    save = async () => {
        const { when, until, note } = this.draft;
        const done = await this.act('save', () =>
            this.api.post('bin-locations/block', { ids: this.ids, reason: this.reason, until: when === 'date' && until ? new Date(until).toISOString() : null, stops: this.stops, note })
        );
        if (!done) {
            return;
        }
        const moved = done.effects.holds.filter((hold) => hold.to.length).length;
        const name = this.isOne ? this.refs[0].name : this.intl.t('pallet.ui.locationflows.count-locations-2', { count: this.refs.length });
        this.told(
            moved ? this.intl.t('pallet.ui.locationflows.name-blocked-count-reservations-moved-to', { name, count: moved }) : this.intl.t('pallet.ui.locationflows.name-blocked', { name }),
            done.change_set
        );
        const { flow } = this;
        const [ref] = this.refs;
        this.args.close(done);
        if (this.isOne) {
            openLocationCard(flow, { location: ref });
        }
    };
}
