import Controller from '@ember/controller';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { buildPalletNavigatorItems } from '../extension';

export default class ApplicationController extends Controller {
    @service fetch;
    @service intl;
    @service shell;
    @service('universe/menu-service') menuService;

    /** The classic sidebar's navigator, from the page tree the canvas flyout also uses. */
    get navigationItems() {
        return buildPalletNavigatorItems((key) => this.intl.t(key), this.menuService);
    }

    @action
    async searchNavigation({ query, limit = 12 }) {
        const trimmedQuery = query?.trim();

        if (!trimmedQuery) {
            return [];
        }

        try {
            const response = await this.fetch.get(
                'search',
                {
                    query: trimmedQuery,
                    limit,
                },
                {
                    namespace: 'pallet/int/v1',
                }
            );

            return response.results ?? [];
        } catch (_) {
            return [];
        }
    }
}
