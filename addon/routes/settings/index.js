import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Settings open on their first page. */
export default class SettingsIndexRoute extends Route {
    @service hostRouter;

    redirect() {
        this.hostRouter.replaceWith('console.pallet.settings.general');
    }
}
