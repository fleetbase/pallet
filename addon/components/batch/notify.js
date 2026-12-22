import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * Writes to the customers who received units of a recalled lot: who gets it, what it says, how it reads for each of
 * them, then the emails go out from the server and the lot keeps who was told. `@args.id` is the lot. Closes with
 * true once anything was sent.
 */
export default class BatchNotifyComponent extends PkComponent {
    @tracked record = null;
    @tracked picked = [];
    @tracked draft = { subject: '', message: '' };
    /** 0 write, 1 preview, 2 sent. */
    @tracked at = 0;
    @tracked previews = [];
    @tracked shown = 0;
    @tracked result = null;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() => (this.at < 2 && this.isChanged ? this.question : null));
    }

    async load() {
        const record = await this.read('record', () => this.api.get(`lots/${this.args.args.id}/recall-notices`));
        if (record && !this.isDestroying) {
            const { recipients, draft } = record.recall;
            this.picked = recipients.filter((to) => !to.told_at).map((to) => to.email);
            this.draft = { subject: draft.subject, message: draft.message };
            this.start = draft;
        }
    }

    get question() {
        return {
            title: this.intl.t('pallet.ui.lots.leave-without-sending'),
            body: this.intl.t('pallet.ui.lots.the-message-you-wrote-is-not'),
            accept: this.intl.t('pallet.ui.lots.leave'),
            cancel: this.intl.t('pallet.ui.lots.keep-writing'),
            icon: 'warning',
        };
    }

    get isChanged() {
        return Boolean(this.start) && (this.draft.subject !== this.start.subject || this.draft.message !== this.start.message);
    }

    get recall() {
        return this.record?.recall;
    }

    get steps() {
        return [this.intl.t('pallet.ui.lots.write'), this.intl.t('pallet.ui.lots.preview'), this.intl.t('pallet.ui.lots.sent')];
    }

    get sub() {
        const { record } = this;
        return record ? `${record.product?.name ?? ''} · ${this.intl.t('pallet.ui.lots.lot-number-2', { number: record.number })}` : '';
    }

    get recipients() {
        return (this.recall?.recipients ?? []).map((to) => ({
            ...to,
            isOn: this.picked.includes(to.email),
            shownName: to.name ?? to.email,
            orderText: to.orders.join(', '),
            state: to.told_at
                ? { text: this.intl.t('pallet.ui.lots.told-when', { when: this.f.when(to.told_at) }), tone: 'pk-ok' }
                : to.failed
                  ? { text: this.intl.t('pallet.ui.lots.did-not-go-out'), tone: 'pk-crit', note: to.failed }
                  : { text: this.intl.t('pallet.ui.lots.not-told-yet'), tone: 'pk-neu' },
        }));
    }

    get others() {
        return (this.recall?.without_email ?? []).map((one) => ({ ...one, shownName: one.name ?? one.orders.join(', '), orderText: one.orders.join(', ') }));
    }

    get chosen() {
        return this.recipients.filter((to) => to.isOn);
    }

    /** Ticked although they were told: they get it a second time, which is asked for by ticking them. */
    get again() {
        return this.chosen.filter((to) => to.told_at);
    }

    get tokens() {
        return (this.recall?.draft.tokens ?? []).map((token) => `{${token}}`).join('  ');
    }

    get blocked() {
        const { recall } = this;
        return recall ? (recall.refusal ?? (recall.is_on ? null : this.intl.t('pallet.ui.lots.the-recall-has-not-started-start'))) : null;
    }

    get cannotGo() {
        return Boolean(this.busy || this.blocked || !this.chosen.length || !this.draft.subject.trim() || !this.draft.message.trim());
    }

    flip = (to, event) => {
        this.picked = event.target.checked ? [...this.picked, to.email] : this.picked.filter((email) => email !== to.email);
    };

    get isAll() {
        return this.recipients.length > 0 && this.chosen.length === this.recipients.length;
    }

    flipAll = (event) => {
        this.picked = event.target.checked ? this.recipients.map((to) => to.email) : [];
    };

    get body() {
        return { emails: this.chosen.map((to) => to.email), subject: this.draft.subject, message: this.draft.message, again: this.again.length > 0 };
    }

    /** How it reads for each of them, written by the server the way it will send it. */
    preview = async () => {
        const seen = await this.act('preview', () => this.api.post(`lots/${this.args.args.id}/recall-notices`, { ...this.body, dry_run: true }));
        if (seen) {
            this.previews = seen.previews;
            this.shown = 0;
            this.at = 1;
        }
    };

    get current() {
        return this.previews[this.shown];
    }

    get place() {
        return this.shown + 1;
    }

    step = (by) => {
        const { length } = this.previews;
        this.shown = (this.shown + by + length) % length;
    };

    back = () => {
        this.error = null;
        this.at = 0;
    };

    send = async () => {
        const told = await this.act('send', () => this.api.post(`lots/${this.args.args.id}/recall-notices`, this.body));
        if (told) {
            this.result = told;
            this.record = { ...this.record, recall: told.recall };
            this.at = 2;
            this.api.changed('lots');
        }
    };

    get outcome() {
        const { result } = this;
        const row = (email, text, tone) => {
            const to = this.recipients.find((one) => one.email === email);
            return { email, name: to?.shownName ?? email, units: to?.units ?? 0, text, tone, note: tone === 'pk-crit' ? to?.failed : null };
        };
        return result
            ? [
                  ...result.sent.map((email) => row(email, this.intl.t('pallet.ui.lots.sent'), 'pk-ok')),
                  ...result.failed.map((email) => row(email, this.intl.t('pallet.ui.lots.did-not-go-out'), 'pk-crit')),
                  ...result.skipped.map((email) => row(email, this.intl.t('pallet.ui.lots.already-told-left-out'), 'pk-neu')),
              ]
            : [];
    }

    /** Only those that failed stay ticked, to try them again. */
    retry = () => {
        this.picked = [...this.result.failed];
        this.error = null;
        this.at = 0;
    };

    done = () => this.args.close(Boolean(this.result?.sent.length || this.result?.failed.length));
}
