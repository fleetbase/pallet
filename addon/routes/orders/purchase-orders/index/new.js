import Route from '@ember/routing/route';

export default class PurchaseOrdersIndexNewRoute extends Route {
    /**
     * Cancelling the create sheet rolls its unsaved record back, which destroys it,
     * while the controller lives on; open the sheet again with a fresh record.
     */
    setupController(controller) {
        super.setupController(...arguments);

        const record = controller.purchaseOrder;
        if (!record || record.isDestroyed || record.isDestroying) {
            controller.resetForm();
        }
    }
}
