import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import meterWidth from '../../utils/meter-width';

export default class WidgetWarehouseUtilizationComponent extends Component {
    @service fetch;

    @tracked warehouses = [];
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get maxUnits() {
        return Math.max(...this.warehouses.map((warehouse) => warehouse.units ?? 0), 1);
    }

    get rows() {
        const max = this.maxUnits;
        return this.warehouses.map((warehouse) => ({ ...warehouse, meterStyle: meterWidth(warehouse.units ?? 0, max) }));
    }

    @task *load() {
        try {
            const data = yield this.fetch.get('metrics/warehouse-utilization', { limit: 8 }, { namespace: 'pallet/int/v1' });
            this.warehouses = data.warehouses ?? [];
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Unable to load warehouse utilization';
        }
    }
}
