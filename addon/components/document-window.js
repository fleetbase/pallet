import Component from '@glimmer/component';
import { action } from '@ember/object';
import { scheduleOnce } from '@ember/runloop';
import { inject as service } from '@ember/service';

/**
 * A record that reads as a document (a transfer, wave, pick list, cycle count or sales
 * order) in its own window, on the shape the purchase order set (E3): a bar with the way
 * back and the document's actions, then the document itself, scrolling under it.
 *
 * `@actions` takes the same `{ icon, type, text, fn, disabled }` objects the detail
 * controllers already build, so each controller keeps deciding which actions apply.
 */
const TONES = {
    completed: 'ok',
    complete: 'ok',
    received: 'ok',
    fulfilled: 'ok',
    approved: 'ok',
    in_progress: 'warn',
    partial: 'warn',
    released: 'warn',
    in_transit: 'warn',
    shipped: 'warn',
    review: 'warn',
    cancelled: 'critical',
    canceled: 'critical',
    failed: 'critical',
    rejected: 'critical',
    short: 'critical',
};

export default class DocumentWindowComponent extends Component {
    @service contextBar;

    get statusTone() {
        return TONES[this.args.status] ?? 'info';
    }

    /** The last crumb names the record rather than "Details", and so does its window. */
    @action nameCrumb() {
        scheduleOnce('afterRender', this, this.applyCrumb);
    }

    applyCrumb() {
        const crumbs = this.contextBar?.defaultCrumbs ?? [];
        const last = crumbs[crumbs.length - 1];
        if (last && this.args.title) {
            this.contextBar.setCrumbs([...crumbs.slice(0, -1), { ...last, label: this.args.title }]);
        }
    }
}
