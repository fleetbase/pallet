import Service, { inject as service } from '@ember/service';

/**
 * Data shared by the Pallet dashboard's widgets.
 *
 * The eight KPI tiles each read one figure from the same `metrics/kpis` response, so the
 * tiles that load together (the dashboard's first render) share a single request. Only an
 * in-flight request is shared: a tile that loads after it settled asks again, so it never
 * shows older figures than a fresh request would.
 */
export default class PalletDashboardService extends Service {
    @service fetch;

    /** The in-flight `metrics/kpis` request, if any. */
    kpisRequest = null;

    /**
     * @return {Promise<Object>}
     */
    loadKpis() {
        if (!this.kpisRequest) {
            const request = this.fetch.get('metrics/kpis', {}, { namespace: 'pallet/int/v1' }).finally(() => {
                if (this.kpisRequest === request) {
                    this.kpisRequest = null;
                }
            });

            this.kpisRequest = request;
        }

        return this.kpisRequest;
    }
}
