import DocStage from '../../utils/doc-stage';

/** A transfer before anything is held: its lines against what is free now, and the approval it waits for. */
export default class StockTransferBeforeComponent extends DocStage {
    get isPending() {
        return this.record.state === 'pending';
    }

    get actions() {
        return this.isPending
            ? []
            : [
                  {
                      label: this.intl.t('pallet.ui.transfers.submit-for-approval'),
                      icon: 'send',
                      primary: true,
                      run: this.submit,
                      disabled: Boolean(this.busy) || !this.record.lines || this.record.plan?.issues > 0,
                  },
              ];
    }

    get approval() {
        return this.record.approval ?? {};
    }

    get waiting() {
        const { record, approval, f } = this;
        const name = approval.person
            ? this.intl.t('pallet.ui.transfers.waiting-for-name-who-manages-warehouse', { name: approval.person.name, warehouse: approval.warehouse })
            : this.intl.t('pallet.ui.transfers.waiting-for-someone-who-may-approve', { warehouse: approval.warehouse });
        return { name, rest: this.intl.t('pallet.ui.transfers.submitted-by-name-ago', { name: record.requested_by?.name ?? '—', ago: f.ago(record.submitted_at) }) };
    }

    get why() {
        const { approval, record } = this;
        return {
            no_limit: this.intl.t('pallet.ui.transfers.warehouse-has-set-no-limit-so', { warehouse: approval.warehouse }),
            unknown: this.intl.t('pallet.ui.transfers.what-it-is-worth-is-not'),
            over: this.intl.t('pallet.ui.transfers.it-is-worth-more-than-limit', { limit: this.f.money(approval.over, record.currency) }),
        }[approval.why];
    }

    get lines() {
        return this.record.items.map((item, index) => ({ ...item, seen: this.record.plan?.lines[index] }));
    }

    get writes() {
        return (this.record.plan?.lines ?? []).flatMap((line, at) =>
            line.picks.map((pick, index) => ({
                id: `${at}-${index}`,
                product: line.product.name,
                location: pick.location ?? this.intl.t('pallet.ui.transfers.unbinned'),
                lot: pick.lot,
                held: this.intl.t('pallet.ui.transfers.n-held', { n: this.f.num(pick.quantity) }),
                after: this.intl.t('pallet.ui.transfers.n-free', { n: this.f.num(pick.after) }),
            }))
        );
    }

    get trail() {
        return this.doc.words.trail(this.record);
    }

    submit = () => this.step('submit', `transfers/${this.record.public_id}/submit`, {}, this.intl.t('pallet.ui.transfers.number-sent-for-approval', { number: this.record.number }));

    approve = () => this.step('approve', `transfers/${this.record.public_id}/approve`, {}, this.intl.t('pallet.ui.transfers.number-approved-ready-to-pick', { number: this.record.number }));

    reject = () =>
        this.flow.dialog(
            'stock-transfer/stop',
            { record: this.record, kind: 'reject' },
            { width: 480, label: this.intl.t('pallet.ui.transfers.reject-transfer'), onClose: (record) => record && this.doc.take(record) }
        );
}
