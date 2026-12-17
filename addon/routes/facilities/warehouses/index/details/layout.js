import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The layout is a section of the warehouse's document; this URL still leads to it. */
export default class WarehousesIndexDetailsLayoutRoute extends Route {
    @service hostRouter;

    redirect() {
        const { public_id } = this.modelFor('facilities.warehouses.index.details');
        this.hostRouter.replaceWith('console.pallet.facilities.warehouses.index.details', public_id, { queryParams: { tab: 'floor' } });
    }
}
