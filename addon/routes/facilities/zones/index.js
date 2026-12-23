import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

const WINDOW = 'console.pallet.facilities.locations.index';

/** Zones are part of the zones and locations window now; links to their own pages open the same thing there. */
export default class ZonesIndexRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        const name = transition.to?.name ?? '';
        const find = (route) => (route ? (route.params?.public_id ?? find(route.parent)) : null);
        const id = find(transition.to);

        if (name.endsWith('.new')) {
            return this.hostRouter.replaceWith(`${WINDOW}.new-zone`);
        }
        if (!id) {
            return this.hostRouter.replaceWith(WINDOW);
        }
        if (name.endsWith('.edit')) {
            this.controllerFor('facilities.locations.index.zone').editing = true;
        }
        return this.hostRouter.replaceWith(`${WINDOW}.zone`, id);
    }
}
