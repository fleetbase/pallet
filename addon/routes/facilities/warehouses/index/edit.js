import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Warehouses are edited in a sheet over their document, so the edit URL opens the document with that sheet on top. */
export default class WarehousesIndexEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model) {
        this.controllerFor('facilities.warehouses.index.details').editing = true;
        this.hostRouter.transitionTo('console.pallet.facilities.warehouses.index.details', model.public_id);
    }
}
