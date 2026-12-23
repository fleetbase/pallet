import { labelSvg, labelTemplates, printLabels } from './product-labels';

/** Prints what receipts ask for: a label for each line received and one for each serial. `host`: `{ api, flow }`. */
export async function printReceiptLabels({ api, flow }, receipts) {
    try {
        const answers = await Promise.all(receipts.map((receipt) => api.get(`receipts/${receipt.uuid}/labels`)));
        const sizes = labelTemplates.call({ intl: { t: () => '' } });
        const size = sizes.find((one) => one.id === answers[0]?.size) ?? sizes[0];
        const labels = answers.flatMap(({ labels }) => labels);
        await printLabels(
            size,
            labels.map((label) => ({
                svg: labelSvg(size, { name: label.name, sku: label.sku, lot: label.lot, expires: label.expires, location: label.location, barcode: label.code }),
                copies: 1,
            }))
        );
    } catch (error) {
        flow.toast({ text: api.message(error), tone: 'crit' });
    }
}

/** What a landed cost is called. `this` carries `intl`. */
export function costName(type) {
    return (
        {
            freight: this.intl.t('pallet.ui.receiving.freight'),
            duty: this.intl.t('pallet.ui.receiving.import-duty'),
            insurance: this.intl.t('pallet.ui.receiving.insurance'),
            handling: this.intl.t('pallet.ui.receiving.handling'),
            brokerage: this.intl.t('pallet.ui.receiving.brokerage'),
            other: this.intl.t('pallet.ui.receiving.other'),
        }[type] ?? type
    );
}

/** How a landed cost is split. `this` carries `intl`. */
export function splitName(by) {
    return (
        {
            value: this.intl.t('pallet.ui.receiving.value'),
            quantity: this.intl.t('pallet.ui.receiving.quantity'),
            weight: this.intl.t('pallet.ui.receiving.weight'),
            volume: this.intl.t('pallet.ui.receiving.volume'),
            manual: this.intl.t('pallet.ui.receiving.manual'),
        }[by] ?? by
    );
}

/** What a return's status is called, and its colour. `this` carries `intl`. */
export function returnState({ status, settle_as }) {
    return (
        {
            draft: { statusName: this.intl.t('pallet.ui.receiving.draft'), tone: 'pk-neu' },
            awaiting_pickup: { statusName: this.intl.t('pallet.ui.receiving.awaiting-pickup'), tone: 'pk-warn' },
            shipped: { statusName: this.intl.t('pallet.ui.receiving.shipped'), tone: 'pk-sky' },
            credited: { statusName: settle_as === 'replacement' ? this.intl.t('pallet.ui.receiving.replacement-expected') : this.intl.t('pallet.ui.receiving.credited'), tone: 'pk-ok' },
            cancelled: { statusName: this.intl.t('pallet.ui.receiving.cancelled'), tone: 'pk-crit' },
        }[status] ?? { statusName: status, tone: 'pk-neu' }
    );
}
