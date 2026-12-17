import PkDocRoute from '../../../../utils/pk-doc-route';

export default class WarehousesIndexDetailsRoute extends PkDocRoute {
    path = 'warehouses';
    key = 'warehouse';

    resetController(controller) {
        super.resetController(...arguments);
        controller.editing = false;
        controller.tab = '';
        controller.find = '';
    }
}
