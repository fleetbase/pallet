import PkComponent, { tracked } from '../../utils/pk-component';

/** Every saved version of an order: what changed, who agreed to it, and whether the supplier has it. */
export default class PurchaseOrderTabRevisionsComponent extends PkComponent {
    @tracked rows = null;
    @tracked shown = null;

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
        return this.read('rows', () => this.api.get(`purchase-orders/${this.order.uuid}/revisions`));
    };

    money = (amount) => this.f.money(amount, this.order.currency);

    get list() {
        return (this.rows ?? []).map((row) => {
            const changes = row.changes.map((change) => ({ ...change, ...this.buying.changeOf(change, this.order.currency) }));
            return {
                ...row,
                changes,
                summary: changes.length
                    ? changes
                          .map((change) =>
                              change.field === 'removed'
                                  ? this.intl.t('pallet.ui.purchasing.name-removed', { name: change.line })
                                  : change.field === 'added'
                                    ? this.intl.t('pallet.ui.purchasing.name-added', { name: change.line })
                                    : `${change.line ? `${change.line} ` : `${change.name} `}${change.from} → ${change.to}`
                          )
                          .join(', ')
                    : this.intl.t('pallet.ui.purchasing.created-source', { source: this.buying.sourceName(row.source) }),
                changeText: row.change === null ? '—' : this.buying.signedMoney(row.change, this.order.currency),
                approval: row.waits_for
                    ? { text: this.intl.t('pallet.ui.purchasing.waiting-name', { name: row.waits_for }), tone: 'pk-warn' }
                    : row.status === 'rejected'
                      ? { text: this.intl.t('pallet.ui.purchasing.rejected'), tone: 'pk-crit' }
                      : { text: row.approved_by ?? this.intl.t('pallet.ui.purchasing.not-needed'), tone: row.approved_by ? 'pk-ok' : 'pk-neu' },
                sent: row.confirmed_at
                    ? { text: this.intl.t('pallet.ui.purchasing.confirmed'), tone: 'pk-ok' }
                    : row.sent_at
                      ? { text: this.intl.t('pallet.ui.purchasing.sent'), tone: 'pk-sky' }
                      : { text: this.intl.t('pallet.ui.purchasing.not-sent'), tone: 'pk-neu' },
            };
        });
    }

    get open() {
        return this.list.find((row) => row.uuid === this.shown) ?? null;
    }

    show = (row) => {
        this.shown = this.shown === row.uuid ? null : row.uuid;
    };

    get band() {
        const { revision, changed, sent_at: sentAt } = this.order;
        return revision > 1 && changed
            ? this.intl.t('pallet.ui.purchasing.a-revision-number-supersedes-revision-before', { number: revision, before: changed.against, date: this.f.date(sentAt) })
            : null;
    }
}
