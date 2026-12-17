import PkDocRoute from '../../../../utils/pk-doc-route';

export default class SuppliersIndexDetailsRoute extends PkDocRoute {
    path = 'suppliers';
    key = 'supplier';

    resetController(controller, isExiting) {
        super.resetController(...arguments);
        // Going from one supplier to changing another keeps what the edit route just asked for.
        if (isExiting || controller.editing === this.currentModel?.public_id) {
            controller.editing = null;
        }
        controller.tab = '';
    }
}
