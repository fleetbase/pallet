import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import CountWords from '../../utils/count-words';
import { htmlSafe } from '@ember/template';
import { openDocument } from '../../utils/pk-open';

const quarter = (back) => {
    const now = new Date();
    const first = Math.floor(now.getMonth() / 3) * 3 - back * 3;
    return { from: new Date(now.getFullYear(), first, 1), to: new Date(now.getFullYear(), first + 3, 0, 23, 59, 59) };
};

/** How right the counts of a period were: by week, by zone, and the lines that were furthest off. */
export default class CycleCountVarianceComponent extends PkDocBase {
    words = new CountWords(this.intl);
    icon = 'chart';
    topic = 'count-variance';
    alsoOn = ['counts'];
    listRoute = 'operations.cycle-counts';

    @tracked back = 0;
    @tracked place = null;
    @tracked by = 'line';
    @tracked all = false;

    get title() {
        return this.intl.t('pallet.ui.counts.count-variance');
    }

    get periods() {
        return [0, 1, 2, 3].map((back) => {
            const { from } = quarter(back);
            return { id: back, name: this.intl.t('pallet.ui.counts.qn-year', { n: Math.floor(from.getMonth() / 3) + 1, year: String(from.getFullYear()) }) };
        });
    }

    get params() {
        const { from, to } = quarter(this.back);
        return { from: from.toISOString(), to: to.toISOString(), warehouse: this.place?.uuid, by: this.by, all: this.all ? 1 : null };
    }

    async load() {
        // the first reading waits for the fields below the constructor
        await Promise.resolve();
        await this.read('record', () => this.api.get('counts/variance', this.params));
    }

    setPeriod = (event) => {
        this.back = Number(event.target.value);
        this.load();
    };

    setPlace = (place) => {
        this.place = place;
        this.load();
    };

    setBy = (by) => {
        this.by = by;
        this.load();
    };

    showAll = () => {
        this.all = true;
        this.load();
    };

    get actions() {
        return [{ label: this.intl.t('pallet.ui.counts.export'), icon: 'arrow-up', run: this.export, disabled: Boolean(this.busy) }];
    }

    export = () => this.act('export', () => this.api.download('counts/variance/export', this.params, { fileName: 'count-variance.csv' }));

    get figures() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        return [
            { label: this.intl.t('pallet.ui.counts.counts-posted'), value: f.num(record.counts) },
            { label: this.intl.t('pallet.ui.counts.lines-counted'), value: f.num(record.lines) },
            {
                label: this.intl.t('pallet.ui.counts.accuracy'),
                value: f.pct(record.accuracy),
                note: this.intl.t('pallet.ui.counts.target-n', { n: record.target }),
                tone: record.accuracy === null ? '' : record.accuracy < record.target ? 'pk-t-crit' : 'pk-t-ok',
            },
            {
                label: this.intl.t('pallet.ui.counts.net-variance'),
                value: this.words.worth(record.net, record.currency),
                note: record.unpriced ? this.intl.t('pallet.ui.counts.n-lines-have-no-cost', { n: record.unpriced }) : null,
            },
            { label: this.intl.t('pallet.ui.counts.absolute-variance'), value: this.words.worth(record.absolute, record.currency) },
            { label: this.intl.t('pallet.ui.counts.recount-rate'), value: f.pct(record.recount_rate) },
        ];
    }

    get weeks() {
        return this.record.weeks.map((week) => {
            const value = week.accuracy ?? 0;
            return {
                ...week,
                name: this.f.date(week.week),
                text: this.f.pct(week.accuracy),
                style: htmlSafe(`height: ${Math.max(3, Math.min(100, Number(value)))}%`),
                tone: value < this.record.target ? 'pk-warn' : 'pk-ok',
            };
        });
    }

    get zones() {
        return this.record.zones.map((row) => ({
            ...row,
            name: row.zone ?? this.intl.t('pallet.ui.counts.no-zone'),
            worth: this.words.worth(row.absolute, this.record.currency),
            classA: !row.class_a.products
                ? { text: '—', muted: true }
                : row.class_a.overdue
                  ? { text: this.intl.t('pallet.ui.counts.n-overdue', { n: row.class_a.overdue }), tone: 'pk-crit' }
                  : row.class_a.due
                    ? { text: this.intl.t('pallet.ui.counts.n-due', { n: row.class_a.due }), tone: 'pk-warn' }
                    : { text: this.intl.t('pallet.ui.counts.up-to-date'), tone: 'pk-ok' },
        }));
    }

    get largest() {
        return this.record.largest.map((row) => ({
            ...row,
            worth: row.priced ? this.words.worth(row.value, row.currency) : this.intl.t('pallet.ui.counts.no-cost'),
            tone: row.variance < 0 ? 'pk-t-crit' : 'pk-t-warn',
        }));
    }

    openCount = (row) => openDocument(this, { kind: 'count', id: row.count_id });
}
