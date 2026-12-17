import PkDocRoute from '../../../../utils/pk-doc-route';

export default class LocationsIndexZoneRoute extends PkDocRoute {
    path = 'warehouse-zones';
    key = 'warehouse_zone';

    resetController(controller) {
        super.resetController(...arguments);
        controller.editing = false;
    }
}
