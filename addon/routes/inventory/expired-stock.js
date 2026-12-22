import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** A view of the stock window now; the old address opens it there. */
export default class InventoryExpiredStockRoute extends Route {
    @service hostRouter;

    beforeModel() {
        return this.hostRouter.replaceWith('console.pallet.inventory.index', { queryParams: { view: 'expired', by: '', as_of: '', q: '', page: 1 } });
    }
}
