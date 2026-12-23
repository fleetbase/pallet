import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Orders are edited in a sheet over their document, so the edit URL opens the document with that sheet on top. */
export default class PurchaseOrdersIndexEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model) {
        this.controllerFor('orders.purchase-orders.details').editing = model.public_id;
        this.hostRouter.transitionTo('console.pallet.orders.purchase-orders.details', model.public_id);
    }
}
