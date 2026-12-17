import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** A new supplier is made in a sheet over the list. Closing it goes back to the list; leaving the URL closes it. */
export default class SuppliersIndexNewRoute extends Route {
    @service('pallet-flow') flow;
    @service hostRouter;
    @service intl;

    activate() {
        super.activate(...arguments);
        this.sheet = this.flow.sheet(
            'supplier/create',
            {},
            {
                width: 760,
                label: this.intl.t('pallet.ui.suppliers.new-supplier'),
                onClose: (result) => {
                    this.sheet = null;
                    if (!result?.went) {
                        this.hostRouter.transitionTo('console.pallet.catalog.suppliers.index');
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
