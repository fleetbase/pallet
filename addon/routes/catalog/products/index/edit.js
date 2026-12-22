import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Products are edited in a sheet over their document, so the edit URL opens the document with that sheet on top. */
export default class ProductsIndexEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model) {
        this.controllerFor('catalog.products.index.details').editing = model.public_id;
        this.hostRouter.transitionTo('console.pallet.catalog.products.index.details', model.public_id);
    }
}
