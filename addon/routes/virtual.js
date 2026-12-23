import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { PALLET_PAGES_REGISTRY } from '../extension';

/** A page another extension registered in Pallet's menu: `menuService.registerMenuItem('engine:pallet', new MenuItem({ section, slug, component, … }))`. */
export default class VirtualRoute extends Route {
    @service universe;
    @service('universe/menu-service') menuService;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    queryParams = { view: { refreshModel: true } };

    model({ section = null, slug }, transition) {
        return this.menuService.lookupMenuItem(PALLET_PAGES_REGISTRY, slug, this.universe.getViewFromTransition(transition), section);
    }

    afterModel(menuItem) {
        if (!menuItem) {
            return this.hostRouter.transitionTo('console.pallet.home');
        }
        if (menuItem.permission && this.abilities.cannot(menuItem.permission)) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.pallet.home');
        }
    }
}
