import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { setHomeCurrency } from '../utils/pk-format';

/** Reads the currency Pallet writes amounts in before any of its pages draws one. */
export default class ApplicationRoute extends Route {
    @service palletApi;

    async beforeModel() {
        const body = await this.palletApi.get('settings').catch(() => null);
        setHomeCurrency(body?.settings?.general?.currency);
    }
}
