import PkDocRoute from '../../../utils/pk-doc-route';

export default class PurchaseOrdersDetailsRoute extends PkDocRoute {
    path = 'purchase-orders';
    key = 'purchase_order';

    nameOf(record) {
        return record.order_number ?? record.public_id;
    }

    resetController(controller, isExiting) {
        super.resetController(...arguments);
        // Going from one order to the sheet of another keeps what the edit route just asked for.
        if (isExiting || controller.editing === this.currentModel?.public_id) {
            controller.editing = null;
        }
        if (isExiting) {
            controller.tab = '';
        }
    }
}
