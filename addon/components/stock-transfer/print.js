import PkComponent, { tracked } from '../../utils/pk-component';
import TransferWords from '../../utils/transfer-words';
import { next } from '@ember/runloop';
import { printPages } from '../../utils/pk-print';

const ROWS = 24;
const PAPER = { slip: { width: 210, height: 297 }, labels: { width: 150, height: 100 } };

/** The slip that travels with a transfer, or a label for each pallet. Drawn here and printed by the browser. */
export default class StockTransferPrintComponent extends PkComponent {
    words = new TransferWords(this.intl);
    @tracked kind = this.args.args.kind ?? 'slip';
    @tracked count = this.args.args.record.packages || 1;

    get record() {
        return this.args.args.record;
    }

    get isSlip() {
        return this.kind === 'slip';
    }

    get paper() {
        return PAPER[this.kind];
    }

    get labels() {
        const { record, f } = this;
        const all = Math.min(50, Math.max(1, Number(this.count) || 1));
        return Array.from({ length: all }, (_, index) => ({
            top: `${record.from?.code || record.from?.name} → ${record.to?.name}`,
            corner: `${index + 1} / ${all}`,
            code: record.number,
            sub: [this.intl.t('pallet.ui.transfers.n-units-2', { n: f.num(record.shipped || record.units) }), record.reference].filter(Boolean).join(' · '),
            value: record.number,
            key: index,
        }));
    }

    get pages() {
        const { record, f } = this;
        const rows = record.items.map((item, index) => ({
            line: item.line,
            name: this.cut(item.product?.name ?? '—', 44),
            sku: this.cut(item.product?.sku ?? '', 18),
            lot: this.cut(item.lot || '—', 18),
            from: this.cut(this.placesOf(item), 14),
            quantity: f.num(item.shipped ?? item.quantity),
            y: 92 + (index % ROWS) * 7.5,
        }));
        const total = Math.max(1, Math.ceil(rows.length / ROWS));
        return Array.from({ length: total }, (_, at) => ({
            key: at,
            page: this.intl.t('pallet.ui.transfers.page-n-of-all', { n: at + 1, all: total }),
            rows: rows.slice(at * ROWS, (at + 1) * ROWS),
        }));
    }

    /** The first place to pick from, and how many more there are: the column is narrow. */
    placesOf(item) {
        const held = (this.record.holds ?? []).filter((hold) => hold.item === item.uuid && hold.location);
        const [first, ...more] = [...new Set(held.map((hold) => hold.location))];
        return first ? [first, more.length && `+${more.length}`].filter(Boolean).join(' ') : (item.location ?? '—');
    }

    cut = (text, most) => (text.length > most ? `${text.slice(0, most - 1)}…` : text);

    get facts() {
        const { record, f } = this;
        return [
            [this.intl.t('pallet.ui.transfers.from'), record.from?.name],
            [this.intl.t('pallet.ui.transfers.to'), record.to?.name],
            [this.intl.t('pallet.ui.transfers.type'), this.words.type(record).text],
            [this.intl.t('pallet.ui.transfers.shipped'), record.shipped_at ? f.when(record.shipped_at) : '—'],
            [this.intl.t('pallet.ui.transfers.carrier'), [record.carrier, record.tracking_number].filter(Boolean).join(' · ') || '—'],
            [this.intl.t('pallet.ui.transfers.units'), `${f.num(record.shipped || record.units)}${record.packages ? ` · ${record.packages} ${record.package_type ?? ''}` : ''}`],
        ].map(([name, value], index) => ({ name, value: this.cut(value ?? '—', 38), x: index % 2 ? 110 : 14, y: 42 + Math.floor(index / 2) * 11, under: 47 + Math.floor(index / 2) * 11 }));
    }

    setSheet = (element) => {
        this.element = element;
    };

    print = async () => {
        await new Promise((resolve) => next(resolve));
        await printPages([...this.element.querySelectorAll('svg')], { ...this.paper, title: this.record.number });
    };
}
