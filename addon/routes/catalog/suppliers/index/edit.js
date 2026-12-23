import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Suppliers are changed in their document, so the edit URL opens the document ready for it. */
export default class SuppliersIndexEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model) {
        this.controllerFor('catalog.suppliers.index.details').editing = model.public_id;
        this.hostRouter.transitionTo('console.pallet.catalog.suppliers.index.details', model.public_id);
    }
}
