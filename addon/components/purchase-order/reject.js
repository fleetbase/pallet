import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/** Sends an order back to whoever asked, with the reason and, if it is about some lines, which. `@args`: `order`, the document. */
export default class PurchaseOrderRejectComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked draft = { reason: '', comment: '', keep: false };
    @tracked flags = {};
    @tracked isFlagging = false;

    get order() {
        return this.args.args.order;
    }

    get requester() {
        return this.order.approval?.requested_by?.name ?? this.order.approval?.requested_by ?? this.intl.t('pallet.ui.purchasing.the-requester');
    }

    /** Who agreed already, and is not asked again when the requester may keep that. */
    get earlier() {
        return (this.order.approval?.steps ?? [])
            .filter((step) => step.status === 'approved')
            .map((step) => step.approver?.name ?? '—')
            .join(', ');
    }

    get reasons() {
        return this.buying.reasons();
    }

    get lines() {
        return (this.order.lines ?? []).map((line) => ({ ...line, isFlagged: line.uuid in this.flags, note: this.flags[line.uuid] ?? '' }));
    }

    get flagged() {
        return Object.keys(this.flags).length;
    }

    flip = () => this.put('draft', 'keep', !this.draft.keep);

    openFlags = () => {
        this.isFlagging = !this.isFlagging;
    };

    flag = (line) => {
        const { [line.uuid]: had, ...rest } = this.flags;
        this.flags = had === undefined ? { ...this.flags, [line.uuid]: '' } : rest;
    };

    note = (line, event) => {
        this.flags = { ...this.flags, [line.uuid]: event.target.value };
    };

    get isReady() {
        return this.draft.reason && this.draft.comment.trim();
    }

    reject = async (event) => {
        event.preventDefault();
        const { order, draft } = this;
        const lines = Object.fromEntries(Object.entries(this.flags).map(([uuid, note]) => [uuid, note.trim() || this.intl.t('pallet.ui.purchasing.flagged')]));
        const answer = await this.act('reject', () =>
            this.api.post(`purchase-orders/${order.uuid}/reject`, { reason: draft.reason, comment: draft.comment.trim(), keep_earlier: draft.keep, lines })
        );
        if (answer) {
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(this.intl.t('pallet.ui.purchasing.number-rejected-name-was-told-why', { number: order.number, name: this.requester }));
            this.args.close(answer);
        }
    };
}
