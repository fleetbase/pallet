import Route from '@ember/routing/route';

/**
 * A page of Pallet's settings (`settings.general`, `settings.counts`…). The pages share one template and one
 * controller, which keeps what was read and typed while the person moves between them; the route only says
 * which page it is. See `PkSettings`.
 */
export default class PalletSettingsPageRoute extends Route {
    controllerName = 'pallet-settings';
    templateName = 'pallet-settings';

    setupController(controller, model) {
        super.setupController(controller, model);
        controller.page = this.routeName.split('.').pop();
    }
}
