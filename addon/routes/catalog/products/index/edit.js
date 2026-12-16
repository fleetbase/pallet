import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * Products are edited in their own sheet (P1), so the edit URL opens the product
 * sheet with editing on rather than a second, narrower sheet.
 */
export default class ProductsIndexEditRoute extends Route {
    @service store;
    @service hostRouter;

    model({ public_id }) {
        return this.store.findRecord('pallet-product', public_id);
    }

    redirect(model) {
        this.hostRouter.transitionTo('console.pallet.catalog.products.index.details', model).then(() => {
            this.controllerFor('catalog.products.index.details').editing = true;
        });
    }
}
