import DocStage from '../../utils/doc-stage';
import { openDocument } from '../../utils/pk-open';

/** A closed transfer: what each line came to, both warehouses' ledgers and the trail. */
export default class StockTransferDoneComponent extends DocStage {
    get actions() {
        return this.record.state === 'cancelled' ? [] : [{ label: this.intl.t('pallet.ui.transfers.print'), icon: 'printer', run: () => this.doc.print('slip') }];
    }

    get isCancelled() {
        return this.record.state === 'cancelled';
    }

    get lines() {
        return this.record.items.map((item) => ({
            ...item,
            answered: item.answers.map(({ answer, units, made }) => [this.answer(answer), units && this.f.num(units), made?.number].filter(Boolean).join(' · ')).join(', '),
        }));
    }

    answer(id) {
        return (
            {
                loss: this.intl.t('pallet.ui.transfers.transit-loss'),
                return: this.intl.t('pallet.ui.transfers.back-at-the-source'),
                claim: this.intl.t('pallet.ui.transfers.claimed-from-the-carrier'),
                correct: this.intl.t('pallet.ui.transfers.source-corrected'),
                found: this.intl.t('pallet.ui.transfers.accepted-as-found'),
                back: this.intl.t('pallet.ui.transfers.sent-back'),
                quarantine: this.intl.t('pallet.ui.transfers.quarantined'),
                write_off: this.intl.t('pallet.ui.transfers.written-off-as-damaged'),
                supplier: this.intl.t('pallet.ui.transfers.for-the-supplier'),
                link: this.intl.t('pallet.ui.transfers.linked-to-an-adjustment'),
                receive: this.intl.t('pallet.ui.transfers.received-later'),
            }[id] ?? this.f.label(id)
        );
    }

    openReturn = (id) => openDocument(this, { kind: 'transfer', id });
}
