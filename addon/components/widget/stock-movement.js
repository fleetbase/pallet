import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/** The dashboard's periods, in days. Without one (the classic layout) it reports on 14. */
const PERIOD_DAYS = { today: 1, '7d': 7, '30d': 30 };
const DEFAULT_DAYS = 14;

export default class WidgetStockMovementComponent extends Component {
    @service fetch;

    @tracked series = [];
    @tracked totalRows = [];
    @tracked dailyRows = [];
    @tracked totalQuantity = 0;
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get days() {
        return PERIOD_DAYS[this.args.metricPeriod] ?? DEFAULT_DAYS;
    }

    get subtitle() {
        return this.days === 1 ? 'Movement quantity by transaction type in the last 24 hours' : `Movement quantity by transaction type over ${this.days} days`;
    }

    @action reload() {
        this.load.perform();
    }

    get totals() {
        if (this.totalRows.length) {
            return this.totalRows;
        }

        const totals = {};
        for (const row of this.series) {
            const type = row.type ?? 'movement';
            totals[type] = (totals[type] ?? 0) + Number(row.quantity ?? 0);
        }

        return Object.entries(totals)
            .map(([type, quantity]) => ({ type, label: type.replaceAll('_', ' '), quantity }))
            .sort((a, b) => b.quantity - a.quantity);
    }

    get maxDailyQuantity() {
        return Math.max(...this.dailyRows.map((row) => Number(row.quantity ?? 0)), 1);
    }

    get dailyBars() {
        return this.dailyRows.map((row) => {
            const quantity = Number(row.quantity ?? 0);
            const height = Math.max(10, Math.round((quantity / this.maxDailyQuantity) * 100));

            return {
                ...row,
                quantity,
                heightStyle: `height: ${height}%;`,
            };
        });
    }

    @task({ restartable: true }) *load() {
        try {
            const data = yield this.fetch.get('metrics/stock-movement', { days: this.days }, { namespace: 'pallet/int/v1' });
            this.series = data.series ?? [];
            this.totalRows = data.totals ?? [];
            this.dailyRows = data.daily ?? [];
            this.totalQuantity = data.total_quantity ?? 0;
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Unable to load stock movement';
        }
    }
}
