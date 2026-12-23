import PkDocRoute from '../../../../utils/pk-doc-route';

export default class LocationsIndexDetailsRoute extends PkDocRoute {
    path = 'bin-locations';
    key = 'bin_location';

    nameOf(record) {
        return record.bin_number;
    }

    resetController(controller) {
        super.resetController(...arguments);
        controller.editing = false;
    }
}
