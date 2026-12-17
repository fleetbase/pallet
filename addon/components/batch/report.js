import PkComponent from '../../utils/pk-component';
import { next } from '@ember/runloop';
import { printPages } from '../../utils/pk-print';

const ROWS = 26;
const cut = (text, most) => (text.length > most ? `${text.slice(0, most - 1)}…` : text);

/** The recall trace on paper. `@args`: `record`, `sentence`, `rows` as the trace's table has them. */
export default class BatchReportComponent extends PkComponent {
    get record() {
        return this.args.args.record;
    }

    /** The sentence in lines that fit the page. */
    get lines() {
        return this.args.args.sentence
            .split(' ')
            .reduce(
                (lines, word) => {
                    const last = lines[lines.length - 1];
                    return last.length + word.length > 92 ? [...lines, word] : [...lines.slice(0, -1), last ? `${last} ${word}` : word];
                },
                ['']
            )
            .slice(0, 4)
            .map((text, index) => ({ text, y: 44 + index * 5.5 }));
    }

    get pages() {
        const customers = this.record.trace.orders.map((order) => ({
            kind: this.intl.t('pallet.ui.lots.customer'),
            name: order.customer ?? '—',
            note: [order.reference, order.email ?? order.phone].filter(Boolean).join(' · '),
            units: this.f.num(order.units),
        }));
        const rows = [...this.args.args.rows, ...customers].map((row, index) => ({
            key: index,
            kind: cut(row.kind, 20),
            name: cut(row.name, 36),
            note: cut(row.note, 46),
            units: row.units,
            y: 84 + (index % ROWS) * 7.4,
        }));
        const total = Math.max(1, Math.ceil(rows.length / ROWS));
        return Array.from({ length: total }, (_, at) => ({
            key: at,
            page: this.intl.t('pallet.ui.lots.page-n-of-all', { n: at + 1, all: total }),
            rows: rows.slice(at * ROWS, (at + 1) * ROWS),
        }));
    }

    get printed() {
        return this.f.when(new Date().toISOString());
    }

    setSheet = (element) => {
        this.element = element;
    };

    print = async () => {
        await new Promise((resolve) => next(resolve));
        await printPages([...this.element.querySelectorAll('svg')], { width: 210, height: 297, title: this.record.number });
    };
}
