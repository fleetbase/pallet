import Controller from '@ember/controller';
import { inject as service } from '@ember/service';

export default class WarehousesIndexDetailsController extends Controller {
    @service hostRouter;
    @service intl;

    get tabs() {
        return [
            { route: 'facilities.warehouses.index.details.index', label: this.intl.t('warehouse.tabs.overview') },
            { route: 'facilities.warehouses.index.details.layout', label: this.intl.t('warehouse.tabs.layout') },
        ];
    }

    get actionButtons() {
        return [
            {
                icon: 'pencil',
                fn: () => this.hostRouter.transitionTo('console.pallet.facilities.warehouses.index.edit', this.model),
            },
        ];
    }
}
