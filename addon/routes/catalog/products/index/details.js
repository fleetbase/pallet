import PkDocRoute from '../../../../utils/pk-doc-route';

export default class ProductsIndexDetailsRoute extends PkDocRoute {
    path = 'products';
    key = 'product';

    resetController(controller, isExiting) {
        super.resetController(...arguments);
        // Going from one product to the edit sheet of another keeps what the edit route just asked for.
        if (isExiting || controller.editing === this.currentModel?.public_id) {
            controller.editing = null;
        }
    }
}
