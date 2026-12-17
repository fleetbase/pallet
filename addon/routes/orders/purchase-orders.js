import Route from '@ember/routing/route';

/** The list reads its own rows (see `PurchaseOrder::List`), so opening an order over it never waits for them. */
export default class PurchaseOrdersRoute extends Route {
    resetController(controller, isExiting) {
        if (isExiting) {
            controller.fresh = '';
        }
    }
}
