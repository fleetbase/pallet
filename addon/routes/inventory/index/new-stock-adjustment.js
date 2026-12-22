import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Stock is added and corrected by adjusting it, in a sheet over the list. Closing it goes back to the list. */
export default class InventoryIndexNewStockAdjustmentRoute extends Route {
    @service('pallet-flow') flow;
    @service hostRouter;
    @service intl;

    activate() {
        super.activate(...arguments);
        this.sheet = this.flow.sheet(
            'inventory/find',
            {},
            {
                width: 640,
                label: this.intl.t('pallet.ui.stock.adjust-stock'),
                onClose: (result) => {
                    this.sheet = null;
                    if (!result?.went) {
                        this.hostRouter.transitionTo('console.pallet.inventory.index');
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
