import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** A location is edited in a sheet over its document, so the edit URL opens the document with that sheet on top. */
export default class LocationsIndexEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model) {
        this.controllerFor('facilities.locations.index.details').editing = true;
        this.hostRouter.transitionTo('console.pallet.facilities.locations.index.details', model.public_id);
    }
}
