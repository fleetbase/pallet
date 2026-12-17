import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';
import CountWords from '../../utils/count-words';

/** What was found against what was expected, and what approving it would post. Also how a posted or rejected count reads. */
export default class CycleCountReviewComponent extends DocStage {
    words = new CountWords(this.intl);
    @tracked onlyOff = false;
    /** Lines the approver leaves as the system has them. */
    @tracked left = [];

    get isReview() {
        return this.record.state === 'review';
    }

    get isPosted() {
        return this.record.state === 'posted';
    }

    get lines() {
        const { f } = this;
        const rows = this.onlyOff ? this.record.items.filter((item) => item.variance) : this.record.items;
        return rows.map((item) => {
            const isLeft = this.left.includes(item.uuid) || item.decision === 'left';
            return {
                ...item,
                isLeft,
                second: item.recounted_at ? f.num(item.recount) : '—',
                change: item.variance ? f.signed(item.variance) : '0',
                tone: item.variance ? (item.variance < 0 ? 'pk-strong pk-t-crit' : 'pk-strong pk-t-warn') : 'pk-muted',
                worth: !item.variance ? '—' : item.value === null ? this.intl.t('pallet.ui.counts.no-cost') : this.words.worth(item.value, this.record.currency),
                verdict: this.verdict(item, isLeft),
            };
        });
    }

    verdict(item, isLeft) {
        if (item.decision === 'left') {
            return { text: this.intl.t('pallet.ui.counts.left-as-it-is'), tone: 'pk-neu' };
        }
        if (!item.variance) {
            return item.recounted_at ? { text: this.intl.t('pallet.ui.counts.recount-matched'), tone: 'pk-ok' } : { text: this.intl.t('pallet.ui.counts.matched'), tone: 'pk-ok' };
        }
        if (isLeft || this.record.state === 'rejected') {
            return { text: this.intl.t('pallet.ui.counts.left-as-it-is'), tone: 'pk-neu' };
        }
        const found = item.is_found;
        return this.isPosted
            ? { text: found ? this.intl.t('pallet.ui.counts.posted-found') : this.intl.t('pallet.ui.counts.posted'), tone: 'pk-info' }
            : { text: found ? this.intl.t('pallet.ui.counts.accept-found') : this.intl.t('pallet.ui.counts.accept'), tone: 'pk-warn' };
    }

    get writes() {
        return this.record.writes.filter((write) => !this.left.includes(write.item));
    }

    get blocked() {
        return this.writes.filter((write) => write.after < write.reserved);
    }

    get moved() {
        return this.writes.filter((write) => write.moved);
    }

    get fresh() {
        return this.writes.filter((write) => write.new_row);
    }

    get actions() {
        if (!this.isReview) {
            return [];
        }
        const n = this.writes.length;
        return [
            { label: this.intl.t('pallet.ui.counts.reject'), icon: 'x', run: this.doc.reject, disabled: Boolean(this.busy) },
            {
                label: n ? this.intl.t('pallet.ui.counts.approve-and-post-n', { n }) : this.intl.t('pallet.ui.counts.approve-nothing-to-post'),
                icon: 'check',
                primary: true,
                run: this.post,
                disabled: Boolean(this.busy) || Boolean(this.record.refusal) || this.blocked.length > 0,
            },
        ];
    }

    flipLeft = (item) => {
        this.left = this.left.includes(item.uuid) ? this.left.filter((uuid) => uuid !== item.uuid) : [...this.left, item.uuid];
    };

    again = async (item) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.counts.count-this-line-again'),
            body: this.intl.t('pallet.ui.counts.product-at-place-goes-back-to', { product: item.product?.name, place: item.location ?? this.intl.t('pallet.ui.counts.no-location') }),
            accept: this.intl.t('pallet.ui.counts.send-to-recount'),
            cancel: this.intl.t('pallet.ui.counts.back'),
        });
        if (isSure) {
            await this.step('recount', `counts/${this.record.public_id}/recount`, { people: { [item.uuid]: null } }, this.intl.t('pallet.ui.counts.sent-to-recount'));
        }
    };

    post = async () => {
        const n = this.writes.length;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.counts.approve-number', { number: this.record.number }),
            body: n ? this.intl.t('pallet.ui.counts.n-adjustments-are-posted-to-stock', { n }) : this.intl.t('pallet.ui.counts.nothing-changes-in-stock-and-the'),
            accept: n ? this.intl.t('pallet.ui.counts.approve-and-post-n', { n }) : this.intl.t('pallet.ui.counts.approve'),
            cancel: this.intl.t('pallet.ui.counts.not-yet'),
        });
        if (isSure) {
            await this.step('post', `counts/${this.record.public_id}/post`, { leave: this.left }, this.intl.t('pallet.ui.counts.number-posted', { number: this.record.number }));
        }
    };
}
