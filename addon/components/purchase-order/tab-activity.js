import PkComponent, { tracked } from '../../utils/pk-component';

/** Everything that happened to an order, newest first, with a comment box that can tell people. */
export default class PurchaseOrderTabActivityComponent extends PkComponent {
    @tracked log = null;
    @tracked kind = '';
    @tracked comment = '';
    @tracked people = null;
    @tracked suggested = [];
    mentions = new Map();

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    get buying() {
        return this.args.doc.buying;
    }

    load = () => {
        this.loadError = null;
        return this.read('log', () => this.api.get(`purchase-orders/${this.order.uuid}/activity`, { kind: this.kind }));
    };

    initial = (name) => name?.trim().charAt(0).toUpperCase();

    pick = (kind) => {
        this.kind = kind;
        this.load();
    };

    get kinds() {
        const { all = 0, counts = {} } = this.log ?? {};
        return [
            { id: '', label: this.intl.t('pallet.ui.purchasing.all'), count: all },
            { id: 'status', label: this.intl.t('pallet.ui.purchasing.status'), count: counts.status ?? 0 },
            { id: 'receipts', label: this.intl.t('pallet.ui.purchasing.receipts'), count: counts.receipts ?? 0 },
            { id: 'emails', label: this.intl.t('pallet.ui.purchasing.emails'), count: counts.emails ?? 0 },
            { id: 'comments', label: this.intl.t('pallet.ui.purchasing.comments'), count: counts.comments ?? 0 },
            { id: 'changes', label: this.intl.t('pallet.ui.purchasing.changes'), count: counts.changes ?? 0 },
        ];
    }

    get events() {
        return (this.log?.events ?? []).map((event) => ({
            ...event,
            who: event.is_supplier ? this.intl.t('pallet.ui.purchasing.supplier') : (event.by ?? this.intl.t('pallet.ui.purchasing.system')),
            ...this.nameOf(event),
            detail: this.detailOf(event) || '—',
        }));
    }

    nameOf({ action, meta }) {
        const name = {
            Created: [this.intl.t('pallet.ui.purchasing.created'), 'pk-neu'],
            Changed: [this.intl.t('pallet.ui.purchasing.changed'), 'pk-neu'],
            'Expected date moved': [this.intl.t('pallet.ui.purchasing.changed'), 'pk-neu'],
            Submitted: [this.intl.t('pallet.ui.purchasing.submitted'), 'pk-info'],
            Approved: [this.intl.t('pallet.ui.purchasing.approved'), 'pk-ok'],
            Rejected: [this.intl.t('pallet.ui.purchasing.rejected'), 'pk-crit'],
            Withdrawn: [this.intl.t('pallet.ui.purchasing.withdrawn'), 'pk-neu'],
            'Approval request expired': [this.intl.t('pallet.ui.purchasing.expired'), 'pk-warn'],
            'Approval lapsed': [this.intl.t('pallet.ui.purchasing.needs-approval-again'), 'pk-warn'],
            Reminded: [this.intl.t('pallet.ui.purchasing.reminded'), 'pk-neu'],
            'Reminded the supplier': [this.intl.t('pallet.ui.purchasing.reminded'), 'pk-neu'],
            Sent: [this.intl.t('pallet.ui.purchasing.sent'), 'pk-info'],
            'Marked sent': [this.intl.t('pallet.ui.purchasing.marked-sent'), 'pk-info'],
            'Send failed': [this.intl.t('pallet.ui.purchasing.send-failed'), 'pk-crit'],
            Opened: [this.intl.t('pallet.ui.purchasing.opened'), 'pk-neu'],
            Confirmed: [this.intl.t('pallet.ui.purchasing.confirmed'), 'pk-sky'],
            Received: [this.intl.t('pallet.ui.purchasing.received'), 'pk-ok'],
            Comment: [this.intl.t('pallet.ui.purchasing.comment'), 'pk-neu'],
            Cancelled: [this.intl.t('pallet.ui.purchasing.cancelled'), 'pk-crit'],
        }[action] ?? [meta?.revision && /^Revision/.test(action) ? this.intl.t('pallet.ui.purchasing.revision-number', { number: meta.revision }) : action, 'pk-neu'];
        return { name: name[0], tone: name[1] };
    }

    detailOf({ action, meta = {}, why }) {
        const { f, buying, order } = this;
        const join = (...parts) => parts.flat().filter(Boolean).join(' · ');
        const changes = (meta.changes ?? []).map((row) => {
            const { name, from, to } = buying.changeOf(row, order.currency);
            return row.field === 'added'
                ? this.intl.t('pallet.ui.purchasing.name-added', { name: row.line })
                : row.field === 'removed'
                  ? this.intl.t('pallet.ui.purchasing.name-removed', { name: row.line })
                  : `${row.line ?? name} ${from} → ${to}`;
        });
        switch (action) {
            case 'Created':
                return join(
                    buying.sourceName(meta.source ?? 'manual'),
                    meta.lines !== null && meta.lines !== undefined && this.intl.t('pallet.ui.purchasing.count-lines', { count: meta.lines })
                );
            case 'Submitted':
                return join(meta.to && this.intl.t('pallet.ui.purchasing.to-name', { name: meta.to }), meta.message && `“${meta.message}”`);
            case 'Approved':
                return join(
                    meta.because === 'no_rule'
                        ? this.intl.t('pallet.ui.purchasing.no-rule-asks-for-approval')
                        : this.intl.t('pallet.ui.purchasing.rule-rule', { rule: buying.ruleName(meta.rule) }),
                    meta.comment && `“${meta.comment}”`
                );
            case 'Rejected':
                return join(buying.reasonName(meta.reason), meta.comment && `“${meta.comment}”`);
            case 'Approval lapsed':
                return this.intl.t('pallet.ui.purchasing.the-total-went-up-so-it');
            case 'Approval request expired':
                return this.intl.t('pallet.ui.purchasing.nobody-decided-in-time-so-it');
            case 'Sent':
                return join(this.intl.t('pallet.ui.purchasing.email-to-to', { to: [meta.to].flat().join(', ') }), [meta.files ?? []].flat().join(', '));
            case 'Send failed':
                return join([meta.to].flat().join(', '), meta.error);
            case 'Reminded':
            case 'Reminded the supplier':
                return join(meta.to);
            case 'Opened':
                return meta.name ? this.intl.t('pallet.ui.purchasing.name-opened-the-confirm-link', { name: meta.name }) : this.intl.t('pallet.ui.purchasing.the-confirm-link-was-opened');
            case 'Confirmed':
                return join(
                    meta.reference && this.intl.t('pallet.ui.purchasing.supplier-ref-reference', { reference: meta.reference }),
                    (meta.short ?? []).map((row) =>
                        row.date
                            ? this.intl.t('pallet.ui.purchasing.name-rest-later-by-date', { name: row.name, rest: f.num(row.later), date: f.date(row.date) })
                            : this.intl.t('pallet.ui.purchasing.name-units-of-ordered', { name: row.name, units: f.num(row.now), ordered: f.num(row.now + row.later) })
                    )
                );
            case 'Received':
                return join(
                    meta.number,
                    this.intl.t('pallet.ui.purchasing.count-units', { count: meta.units ?? 0 }),
                    (meta.products ?? [])
                        .filter((row) => row.name)
                        .map((row) => `${row.name} ${f.num(row.units)}`)
                        .join(', ')
                );
            case 'Comment':
                return `“${meta.comment}”`;
            default:
                return join(changes.join(', '), why);
        }
    }

    /* ── Comments ───────────────────────────────────────────────────────── */

    setField = (element) => {
        this.field = element;
    };

    write = async (event) => {
        this.comment = event.target.value;
        this.error = null;
        const typed = /@([^@]{0,40})$/.exec(this.comment.slice(0, event.target.selectionStart));
        if (!typed || [...this.mentions.keys()].some((name) => typed[1].startsWith(name))) {
            this.suggested = [];
            return;
        }
        this.at = typed.index;
        if (!this.people) {
            await this.read('people', () => this.api.get('purchase-orders/buyers'));
        }
        const needle = typed[1].toLowerCase();
        this.suggested = (this.people ?? []).filter((person) => person.name?.toLowerCase().includes(needle)).slice(0, 6);
    };

    onKeydown = (event) => {
        if (event.key === 'Enter' && this.suggested.length) {
            event.preventDefault();
            this.mention(this.suggested[0]);
        }
    };

    mention = (person) => {
        this.mentions.set(person.name, person.uuid);
        this.comment = `${this.comment.slice(0, this.at)}@${person.name} `;
        this.suggested = [];
        this.field?.focus();
    };

    post = async (event) => {
        event.preventDefault();
        const content = this.comment.trim();
        if (!content) {
            return;
        }
        const mentions = [...this.mentions].filter(([name]) => content.includes(`@${name}`)).map(([, uuid]) => uuid);
        const saved = await this.act('comment', () => this.api.post(`purchase-orders/${this.order.uuid}/comments`, { content, mentions }));
        if (saved) {
            this.comment = '';
            this.mentions.clear();
            this.api.changed('purchase-orders');
            saved.notified && this.flow.toast(this.intl.t('pallet.ui.purchasing.comment-added-count-people-notified', { count: saved.notified }));
        }
    };

    export = async () => {
        if (!(await this.act('export', () => this.api.download(`purchase-orders/${this.order.uuid}/activity/export`, {}, { fileName: `${this.order.number}-activity.csv` })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
