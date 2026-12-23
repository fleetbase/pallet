import PkComponent, { tracked } from '../../utils/pk-component';
import LotWords from '../../utils/lot-words';

/** Changes what may be done with a lot, and says first what that takes out of available. `@args`: `record`, `status`, `untagged` (rows to include), `email`. */
export default class BatchStatusComponent extends PkComponent {
    words = new LotWords(this.intl);
    @tracked reason = '';
    @tracked plan = null;

    constructor() {
        super(...arguments);
        this.look();
    }

    async look() {
        await Promise.resolve();
        await this.read('plan', () => this.api.post(`lots/${this.record.public_id}/status`, { status: this.status, untagged: this.untagged, dry_run: true }));
    }

    get record() {
        return this.args.args.record;
    }

    get status() {
        return this.args.args.status;
    }

    get untagged() {
        return this.args.args.untagged ?? [];
    }

    get isStop() {
        return this.status !== 'released';
    }

    get isRecall() {
        return this.status === 'recalled';
    }

    get to() {
        return this.words.state(this.status);
    }

    get from() {
        return this.words.state(this.record.status);
    }

    get title() {
        const { number } = this.record;
        return {
            released: this.intl.t('pallet.ui.lots.release-number', { number }),
            quarantine: this.intl.t('pallet.ui.lots.quarantine-number', { number }),
            hold: this.intl.t('pallet.ui.lots.put-number-on-hold', { number }),
            recalled: this.intl.t('pallet.ui.lots.start-a-recall-of-number', { number }),
        }[this.status];
    }

    get action() {
        return {
            released: this.intl.t('pallet.ui.lots.release'),
            quarantine: this.intl.t('pallet.ui.lots.quarantine'),
            hold: this.intl.t('pallet.ui.lots.put-on-hold'),
            recalled: this.intl.t('pallet.ui.lots.start-recall'),
        }[this.status];
    }

    get picks() {
        return (this.plan?.picks ?? []).join(', ');
    }

    save = async (event) => {
        event.preventDefault();
        const record = await this.act('save', () => this.api.post(`lots/${this.record.public_id}/status`, { status: this.status, reason: this.reason, untagged: this.untagged }));
        if (record) {
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.number-is-state-now', { number: record.number, state: this.to.text.toLowerCase() }) });
            this.args.close(record);
        }
    };
}
