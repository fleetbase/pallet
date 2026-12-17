import LocationComponent, { tracked } from '../../utils/pk-location';
import { unblockLocation } from '../../utils/pk-open';

/** Why a location is blocked or retired, since when and by whom, with the way back: `{ location }`. */
export default class BinLocationCardComponent extends LocationComponent {
    @tracked body = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['locations'], () => this.load());
    }

    load = () => this.read('body', () => this.api.get(`bin-locations/${this.args.args.location.uuid}/insight`));

    get row() {
        return this.body?.location;
    }

    get sub() {
        const { block, retired } = this.body ?? {};
        if (retired) {
            return [
                this.f.when(retired.at),
                retired.by,
                retired.keeps_code ? this.intl.t('pallet.ui.locationflows.code-kept-reserved') : this.intl.t('pallet.ui.locationflows.code-free-for-reuse'),
            ]
                .filter(Boolean)
                .join(' · ');
        }
        return block
            ? [
                  this.intl.t('pallet.ui.locationflows.since-when', { when: this.f.when(block.at) }),
                  block.by,
                  block.until ? this.intl.t('pallet.ui.locationflows.until-when-2', { when: this.f.when(block.until) }) : this.intl.t('pallet.ui.locationflows.until-unblocked'),
              ]
                  .filter(Boolean)
                  .join(' · ')
            : '';
    }

    get stops() {
        return Object.entries(this.stopNames).map(([id, label]) => ({ label, isStopped: this.row.stops.includes(id) }));
    }

    get events() {
        return this.body.activity.slice(0, 8).map((event) => ({ ...event, text: [event.action, event.reason].filter(Boolean).join(' · ') }));
    }

    open = () => {
        this.args.close();
        this.openRoute('facilities.locations.index.details', this.row.public_id);
    };

    unblock = () => {
        const { flow } = this;
        const { location } = this.args.args;
        this.args.close();
        unblockLocation(flow, { location, locations: [location] });
    };

    restore = async () => {
        const done = await this.act('restore', () => this.api.post('bin-locations/restore', { ids: [this.row.uuid] }));
        if (done) {
            this.told(this.intl.t('pallet.ui.locationflows.restored-it-stays-blocked-until-someone'), done.change_set);
            this.args.close(done);
        }
    };
}
