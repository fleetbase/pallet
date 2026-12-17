import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * Ends an order: closes it when everything came, closes it short when some will not, or cancels it when nothing has.
 * `@args`: `order`, and `mode` (`cancel`) when that is what was asked for.
 */
export default class PurchaseOrderCloseComponent extends PkComponent {
    @tracked body = null;
    @tracked mode = this.args.args.mode ?? null;
    @tracked draft = { reason: '', other: '', tell: false, message: '' };

    constructor() {
        super(...arguments);
        this.load();
    }

    get order() {
        return this.args.args.order;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/closing`));
        if (body && !this.isDestroying) {
            this.mode ??= body.status === 'received' ? 'close' : body.units.received ? 'close_short' : 'cancel';
            this.draft = { ...this.draft, tell: Boolean(body.sent_at && body.email), message: body.message?.cancel ?? '' };
        }
    };

    get refusal() {
        return this.body?.refusals[this.mode] ?? null;
    }

    /** Asked to cancel, and units are here already: what to do instead. */
    get isBlocked() {
        return this.mode === 'cancel' && this.body?.units.received > 0;
    }

    get title() {
        const { number } = this.order;
        if (this.isBlocked) {
            return this.intl.t('pallet.ui.receiving.this-order-cannot-be-cancelled');
        }
        return (
            {
                cancel: this.intl.t('pallet.ui.receiving.cancel-number', { number }),
                close: this.intl.t('pallet.ui.receiving.close-number', { number }),
                close_short: this.intl.t('pallet.ui.receiving.close-number-short', { number }),
            }[this.mode] ?? number
        );
    }

    get sub() {
        const { body } = this;
        if (!body) {
            return null;
        }
        if (this.isBlocked) {
            return this.intl.t('pallet.ui.receiving.units-units-were-received-on-receipts', {
                units: this.f.num(body.units.received),
                receipts: body.receipts.join(', ') || this.intl.t('pallet.ui.receiving.earlier-receipts'),
            });
        }
        if (this.mode === 'cancel') {
            return body.sent_at
                ? this.intl.t('pallet.ui.receiving.sent-to-name-on-date-nothing', { name: body.supplier ?? '—', date: this.f.date(body.sent_at) })
                : this.intl.t('pallet.ui.receiving.it-was-never-sent-to-the');
        }
        return this.mode === 'close'
            ? this.intl.t('pallet.ui.receiving.everything-came-closing-locks-its-costs')
            : this.intl.t('pallet.ui.receiving.units-units-will-no-longer-be', { units: body.units.outstanding });
    }

    get reasons() {
        const names = {
            'Ordered by mistake': this.intl.t('pallet.ui.receiving.ordered-by-mistake'),
            'No longer needed': this.intl.t('pallet.ui.receiving.no-longer-needed'),
            'Supplier cannot supply': this.intl.t('pallet.ui.receiving.supplier-cannot-supply'),
            'Found a better price': this.intl.t('pallet.ui.receiving.found-a-better-price'),
            'Bought elsewhere': this.intl.t('pallet.ui.receiving.bought-elsewhere'),
            'Arrived too late': this.intl.t('pallet.ui.receiving.arrived-too-late'),
            Other: this.intl.t('pallet.ui.receiving.other'),
        };
        return (this.body?.reasons[this.mode === 'cancel' ? 'cancel' : 'short'] ?? []).map((id) => ({ id, name: names[id] ?? id }));
    }

    get reorders() {
        return this.body.lines
            .filter((line) => line.reorder_point !== null && line.reorder_point !== undefined)
            .map((line) => `${this.f.num(line.left)} × ${line.name}`)
            .join(', ');
    }

    get isReady() {
        const { reason, other } = this.draft;
        return this.body && !this.refusal && (this.mode === 'close' || (reason && (reason !== 'Other' || other.trim())));
    }

    toShort = () => {
        this.mode = 'close_short';
        this.draft = { ...this.draft, reason: '', other: '' };
        this.error = null;
    };

    sendBack = () => {
        this.args.close();
        this.flow.sheet('purchase-order/return-goods', { order: this.order }, { width: 1060, label: this.intl.t('pallet.ui.receiving.return-to-supplier') });
    };

    flipTell = () => (this.draft = { ...this.draft, tell: !this.draft.tell });

    finish = async (event) => {
        event.preventDefault();
        if (!this.isReady) {
            return;
        }
        const { mode, draft } = this;
        const path = { cancel: 'cancel', close: 'close', close_short: 'close-short' }[mode];
        const reason = draft.reason === 'Other' ? draft.other.trim() : draft.reason;
        const answer = await this.act('finish', () =>
            this.api.post(`purchase-orders/${this.order.uuid}/${path}`, { reason: reason || null, tell: draft.tell && mode !== 'close', message: draft.message.trim() })
        );
        if (answer) {
            const { number } = this.order;
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(
                {
                    cancel: this.intl.t('pallet.ui.receiving.number-cancelled', { number }),
                    close: this.intl.t('pallet.ui.receiving.number-closed', { number }),
                    close_short: this.intl.t('pallet.ui.receiving.number-closed-short', { number }),
                }[mode]
            );
            this.args.close(answer);
        }
    };
}
