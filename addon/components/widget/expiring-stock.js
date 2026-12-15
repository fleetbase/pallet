import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

export default class WidgetExpiringStockComponent extends Component {
    @service fetch;
    @service notifications;

    @tracked items = [];
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.loadExpiringStock.perform();
    }

    @task({ restartable: true })
    *loadExpiringStock() {
        try {
            const data = yield this.fetch.get('metrics/expiring-stock', { days: 30, limit: 10 }, { namespace: 'pallet/int/v1' });
            this.items = data.items ?? [];
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Unable to load expiring stock';
            this.notifications.serverError(error);
        }
    }

    daysUntilExpiry(expiryDate) {
        if (!expiryDate) return null;
        const now = new Date();
        const expiry = new Date(expiryDate);
        return Math.ceil((expiry - now) / (1000 * 60 * 60 * 24));
    }

    expiryBadgeClass(days) {
        if (days <= 7) return 'pallet-t-critical pallet-t-critical-subtle';
        if (days <= 14) return 'pallet-t-warn pallet-t-warn-subtle';
        return 'pallet-t-muted pallet-t-subtle';
    }
}
