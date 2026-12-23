import PkComponent, { tracked } from '../../utils/pk-component';
import { next } from '@ember/runloop';
import { printPages } from '../../utils/pk-print';

const SIZE = { width: 100, height: 60 };

/** Labels that carry the lot number as a code, drawn here and printed by the browser. */
export default class BatchLabelsComponent extends PkComponent {
    size = SIZE;
    @tracked count = 1;

    get record() {
        return this.args.args.record;
    }

    get labels() {
        const { record, f } = this;
        return Array.from({ length: Math.min(200, Math.max(1, Number(this.count) || 1)) }, (_, key) => ({
            key,
            top: record.product?.name,
            corner: record.product?.sku,
            code: record.number,
            sub: record.expires
                ? this.intl.t('pallet.ui.lots.expires-at', { at: f.fullDate(record.expires) })
                : record.made && this.intl.t('pallet.ui.lots.made-at', { at: f.fullDate(record.made) }),
            value: record.number,
        }));
    }

    /** One label for a label printer, which makes the copies itself. */
    zpl = () => this.labels.slice(0, 1).map(({ top, corner, code, sub, value }) => ({ top, corner, code, sub: sub || null, value, copies: this.labels.length }));

    setSheet = (element) => {
        this.element = element;
    };

    print = async () => {
        await new Promise((resolve) => next(resolve));
        await printPages([...this.element.querySelectorAll('svg')], { ...SIZE, title: this.record.number });
    };
}
