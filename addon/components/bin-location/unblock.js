import LocationComponent, { tracked } from '../../utils/pk-location';

/** Opens blocked locations again, with a count first if wanted: `{ locations }`. */
export default class BinLocationUnblockComponent extends LocationComponent {
    @tracked rows = null;
    @tracked effects = null;
    @tracked countFirst = true;

    constructor() {
        super(...arguments);
        this.read('rows', async () => (await this.api.get('bin-locations/choose', { ids: this.ids.slice(0, 100) })).locations);
        this.read('effects', async () => (await this.api.post('bin-locations/unblock', { ids: this.ids, dry_run: true })).effects);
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
            ? this.intl.t('pallet.ui.locationflows.unblock-name', { name: this.refs[0].name })
            : this.intl.t('pallet.ui.locationflows.unblock-count-locations', { count: this.refs.length });
    }

    get sub() {
        return this.isOne && this.rows?.[0]?.reason ? this.intl.t('pallet.ui.locationflows.blocked-reason', { reason: this.rows[0].reason }) : '';
    }

    get lines() {
        const { units, rules, room } = this.effects;
        const waits = this.countFirst && units > 0;
        return [
            {
                what: this.intl.t('pallet.ui.locationflows.put-away'),
                after: room > 0 ? this.intl.t('pallet.ui.locationflows.allowed-again-room-for-count', { count: this.f.num(room) }) : this.intl.t('pallet.ui.locationflows.allowed-again'),
            },
            {
                what: units ? this.intl.t('pallet.ui.locationflows.picking-the-count-units-here', { count: units }) : this.intl.t('pallet.ui.locationflows.picking'),
                after: waits ? this.intl.t('pallet.ui.locationflows.when-the-count-is-approved') : this.intl.t('pallet.ui.locationflows.allowed-again'),
            },
            { what: this.intl.t('pallet.ui.locationflows.reservations-that-moved-away'), after: this.intl.t('pallet.ui.locationflows.stay-where-they-are') },
            ...(rules.length
                ? [
                      {
                          what: this.intl.t('pallet.ui.locationflows.put-away-count-rules-numbers', { count: rules.length, numbers: rules.map((rule) => rule.position).join(', ') }),
                          after: this.intl.t('pallet.ui.locationflows.can-choose-it-again'),
                      },
                  ]
                : []),
        ];
    }

    save = async () => {
        const done = await this.act('save', () => this.api.post('bin-locations/unblock', { ids: this.ids, count_first: this.countFirst && this.effects.units > 0 }));
        if (done) {
            const name = this.isOne ? this.refs[0].name : this.intl.t('pallet.ui.locationflows.count-locations-2', { count: this.refs.length });
            const numbers = done.counts.map((count) => count.number).join(', ');
            this.told(
                numbers
                    ? this.intl.t('pallet.ui.locationflows.name-unblocked-picking-resumes-when-numbers', { name, numbers })
                    : this.intl.t('pallet.ui.locationflows.name-unblocked', { name }),
                done.change_set
            );
            this.api.changed('counts');
            this.args.close(done);
        }
    };
}
