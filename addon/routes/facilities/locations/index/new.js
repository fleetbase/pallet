import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { editLocation } from '../../../../utils/pk-open';

/** A new location is made in a sheet over the window. Closing it goes back to the window; leaving the URL closes it. */
export default class LocationsIndexNewRoute extends Route {
    @service('pallet-flow') flow;
    @service hostRouter;

    activate() {
        super.activate(...arguments);
        const { warehouse, zone } = this.controllerFor('facilities.locations.index');
        this.sheet = editLocation(
            this.flow,
            { warehouse: warehouse ? { public_id: warehouse } : null, zone: zone ? { public_id: zone } : null },
            {
                onClose: (made) => {
                    this.sheet = null;
                    if (!made?.went) {
                        this.hostRouter.transitionTo('console.pallet.facilities.locations.index');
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
