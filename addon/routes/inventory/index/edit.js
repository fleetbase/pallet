import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** A stock row is changed by adjusting or moving it, both from its document, so the edit address opens that. */
export default class InventoryIndexEditRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        return this.hostRouter.replaceWith('console.pallet.inventory.index.details', transition.to.params.public_id);
    }
}
