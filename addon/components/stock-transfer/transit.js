import DocStage from '../../utils/doc-stage';

/** A transfer on the road: what is on it, where it is between, and how both warehouses count it. */
export default class StockTransferTransitComponent extends DocStage {
    get actions() {
        return [{ label: this.intl.t('pallet.ui.transfers.receive'), icon: 'inbox', primary: true, run: this.doc.receive }];
    }

    get short() {
        return this.record.items.filter((item) => item.shipped !== null && item.shipped < item.quantity).map((item) => ({ ...item, short: item.quantity - item.shipped }));
    }
}
