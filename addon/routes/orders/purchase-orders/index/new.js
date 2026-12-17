import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** A new order is written in a sheet over the list. Closing it goes back to the list; leaving the URL closes it. */
export default class PurchaseOrdersIndexNewRoute extends Route {
    @service('pallet-flow') flow;
    @service hostRouter;
    @service intl;

    activate() {
        super.activate(...arguments);
        this.sheet = this.flow.sheet(
            'purchase-order/create',
            {},
            {
                width: 1180,
                label: this.intl.t('pallet.ui.purchasing.new-purchase-order'),
                onClose: (result) => {
                    this.sheet = null;
                    if (!result) {
                        this.hostRouter.transitionTo('console.pallet.orders.purchase-orders.index');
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
