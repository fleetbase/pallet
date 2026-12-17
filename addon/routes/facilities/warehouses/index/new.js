import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { editWarehouse } from '../../../../utils/pk-open';

/** A new warehouse is made in a sheet over the list. Closing it goes back to the list; leaving the URL closes it. */
export default class WarehousesIndexNewRoute extends Route {
    @service('pallet-flow') flow;
    @service hostRouter;

    activate() {
        super.activate(...arguments);
        this.sheet = editWarehouse(
            this.flow,
            {},
            {
                onClose: (made) => {
                    this.sheet = null;
                    if (!made) {
                        this.hostRouter.transitionTo('console.pallet.facilities.warehouses.index');
                    }
                },
            }
        );
    }

    deactivate() {
        super.deactivate(...arguments);
        if (this.sheet) {
            this.flow.close(this.sheet, { went: true });
        }
    }
}
