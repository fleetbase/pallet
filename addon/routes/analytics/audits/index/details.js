import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** One event is opened out in the trail, not in a window of its own; its address goes there. */
export default class AuditsIndexDetailsRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        return this.hostRouter.replaceWith('console.pallet.analytics.audits.index', { queryParams: { open: transition.to.params.public_id, view: 'all', q: '', page: 1 } });
    }
}
