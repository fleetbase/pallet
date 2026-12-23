import PkComponent, { tracked } from '../../utils/pk-component';

/** Units in quality control: what was checked, what becomes of them, and what posting that writes. `@args.id` is the stock row. */
export default class BatchInspectComponent extends PkComponent {
    @tracked record = null;
    @tracked draft = null;
    @tracked checks = [];
    @tracked plan = null;
    @tracked isChanged = false;
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.isChanged
                ? {
                      title: this.intl.t('pallet.ui.lots.leave-without-saving'),
                      body: this.intl.t('pallet.ui.lots.what-you-entered-since-the-last'),
                      accept: this.intl.t('pallet.ui.lots.leave'),
                      cancel: this.intl.t('pallet.ui.lots.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    async start() {
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`lots/quality/${this.args.args.id}`));
        if (!record || this.isDestroying) {
            return;
        }
        const look = record.look;
        const names =
            record.template.checks ??
            [
                this.intl.t('pallet.ui.lots.count-matches-the-paperwork'),
                this.intl.t('pallet.ui.lots.packaging-is-whole'),
                this.intl.t('pallet.ui.lots.lot-and-dates-are-readable'),
                this.intl.t('pallet.ui.lots.product-looks-right'),
            ].map((name) => ({ name }));
        this.checks = (look?.checks?.length ? look.checks : names).map((check, key) => ({ key, name: check.name, result: check.result ?? null, note: check.note ?? '' }));
        this.draft = {
            sample: look?.sample ?? '',
            failed: look?.failed ?? '',
            decision: look?.decision ?? '',
            released: look?.released ?? '',
            release_to: record.suggested ?? null,
            reject_to: look?.reject_to ?? 'return',
            note: look?.note ?? '',
        };
        this.look();
    }

    didPut() {
        this.isChanged = true;
        this.look();
    }

    get passed() {
        const { sample, failed } = this.draft;
        return sample === '' ? null : Math.max(0, sample - (failed || 0));
    }

    get failures() {
        return this.checks.filter((check) => check.result === 'fail').length;
    }

    get badges() {
        const { record } = this;
        return [
            record.is_open
                ? { text: this.intl.t('pallet.ui.lots.in-quality-control'), tone: 'pk-vio', dot: true }
                : { text: this.intl.t('pallet.ui.lots.decided'), tone: 'pk-ok', dot: true },
            ...(this.failures ? [{ text: this.intl.t('pallet.ui.lots.n-checks-failed', { n: this.failures }), tone: 'pk-crit' }] : []),
        ];
    }

    get from() {
        return {
            product: this.intl.t('pallet.ui.lots.the-checks-used-last-time-for'),
            category: this.intl.t('pallet.ui.lots.the-checks-used-for-this-category'),
            general: this.intl.t('pallet.ui.lots.general-checks'),
        }[this.record.template.from];
    }

    /* ── Checks ─────────────────────────────────────────────────────────── */

    setCheck(key, patch) {
        this.checks = this.checks.map((check) => (check.key === key ? { ...check, ...patch } : check));
        this.isChanged = true;
    }

    mark = (check, result) => this.setCheck(check.key, { result: check.result === result ? null : result });

    note = (check, event) => this.setCheck(check.key, { note: event.target.value });

    rename = (check, event) => this.setCheck(check.key, { name: event.target.value });

    drop = (check) => {
        this.checks = this.checks.filter((one) => one.key !== check.key);
        this.isChanged = true;
    };

    addCheck = () => {
        this.checks = [...this.checks, { key: Math.max(-1, ...this.checks.map((check) => check.key)) + 1, name: '', result: null, note: '' }];
        this.isChanged = true;
    };

    /* ── The decision ───────────────────────────────────────────────────── */

    get decisions() {
        const { quantity } = this.record;
        const { released } = this.draft;
        const n = this.f.num(quantity);
        return [
            { id: 'release', name: this.intl.t('pallet.ui.lots.release-all-n', { n }), note: this.intl.t('pallet.ui.lots.they-go-back-to-available') },
            {
                id: 'partial',
                name: this.intl.t('pallet.ui.lots.release-part-reject-the-rest'),
                note: released
                    ? this.intl.t('pallet.ui.lots.a-released-b-rejected', { a: this.f.num(released), b: this.f.num(quantity - released) })
                    : this.intl.t('pallet.ui.lots.say-how-many-are-good'),
            },
            { id: 'reject', name: this.intl.t('pallet.ui.lots.reject-all-n', { n }), note: this.intl.t('pallet.ui.lots.none-go-back-to-available') },
        ].filter((one) => one.id !== 'partial' || quantity > 1);
    }

    decide = (decision) => {
        const { quantity } = this.record;
        const { failed, released } = this.draft;
        this.draft = { ...this.draft, decision, released: decision === 'partial' ? released || Math.max(1, quantity - (Number(failed) || 1)) : '' };
        this.didPut();
    };

    get hasRelease() {
        return ['release', 'partial'].includes(this.draft.decision);
    }

    get hasReject() {
        return ['reject', 'partial'].includes(this.draft.decision);
    }

    nameOf = (one) => one.bin_number ?? one.name;

    get payload() {
        const { release_to, ...draft } = this.draft;
        return {
            ...draft,
            sample: draft.sample === '' ? null : draft.sample,
            failed: draft.failed === '' ? null : draft.failed,
            released: draft.released === '' ? null : draft.released,
            release_to: release_to?.uuid ?? null,
            checks: this.checks.filter((check) => check.name.trim()).map(({ name, result, note }) => ({ name, result, note: note || null })),
        };
    }

    look() {
        clearTimeout(this.#timer);
        if (!this.draft.decision || !this.record.is_open) {
            this.plan = null;
            return;
        }
        this.#timer = setTimeout(() => !this.isDestroying && this.read('plan', () => this.api.post(`lots/quality/${this.record.uuid}`, { ...this.payload, dry_run: true })), 200);
    }

    get writes() {
        const isReturn = this.draft.reject_to === 'return';
        return this.plan.writes.map((write, key) => ({
            ...write,
            key,
            name:
                write.kind === 'release'
                    ? write.change < 0
                        ? this.intl.t('pallet.ui.lots.out-of-quality-control')
                        : this.intl.t('pallet.ui.lots.released')
                    : isReturn
                      ? this.intl.t('pallet.ui.lots.kept-for-the-supplier')
                      : this.intl.t('pallet.ui.lots.written-off-as-damaged'),
            change: write.change ? this.f.signed(write.change) : this.intl.t('pallet.ui.lots.n-stay-held', { n: this.f.num(write.held) }),
            tone: write.change < 0 ? 'pk-t-crit' : write.change > 0 ? 'pk-t-ok' : 'pk-muted',
            place: write.location ?? this.intl.t('pallet.ui.lots.unbinned'),
        }));
    }

    get postLabel() {
        const { release, reject } = this.plan ?? {};
        if (release && reject) {
            return this.intl.t('pallet.ui.lots.release-a-reject-b', { a: this.f.num(release), b: this.f.num(reject) });
        }
        return release
            ? this.intl.t('pallet.ui.lots.release-n', { n: this.f.num(release) })
            : reject
              ? this.intl.t('pallet.ui.lots.reject-n', { n: this.f.num(reject) })
              : this.intl.t('pallet.ui.lots.post');
    }

    /* ── Keeping it ─────────────────────────────────────────────────────── */

    save = async () => {
        if (await this.act('save', () => this.api.post(`lots/quality/${this.record.uuid}`, this.payload))) {
            this.isChanged = false;
            this.api.changed('lots');
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.inspection-saved-nothing-was-posted') });
        }
    };

    post = async () => {
        const done = await this.act('post', () => this.api.post(`lots/quality/${this.record.uuid}`, { ...this.payload, post: true }));
        if (done) {
            this.isChanged = false;
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.decision-posted') });
            this.args.close(done);
        }
    };
}
