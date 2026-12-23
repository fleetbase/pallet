import Route from '@ember/routing/route';

export default class AnalyticsReportsIndexNewRoute extends Route {
    /**
     * Cancelling the create sheet rolls its unsaved record back, which destroys it,
     * while the controller lives on; open the sheet again with a fresh record.
     */
    setupController(controller) {
        super.setupController(...arguments);

        const record = controller.report;
        if (!record || record.isDestroyed || record.isDestroying) {
            controller.resetForm();
        }
    }
}
