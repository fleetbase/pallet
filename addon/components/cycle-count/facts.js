import PkComponent from '../../utils/pk-component';

/** What a count covers, its rules and its dates, at the side of its document. */
export default class CycleCountFactsComponent extends PkComponent {
    get scope() {
        const { record, words } = this.args;
        const { f } = this;
        const { rules } = record;
        const yes = (value) => (value ? this.intl.t('pallet.ui.counts.yes') : this.intl.t('pallet.ui.counts.no'));
        return [
            { name: this.intl.t('pallet.ui.counts.warehouse'), value: record.warehouse?.name },
            { name: this.intl.t('pallet.ui.counts.scope'), value: words.scope(record.scope) },
            { name: this.intl.t('pallet.ui.counts.locations'), value: f.num(record.locations) },
            { name: this.intl.t('pallet.ui.counts.lines'), value: f.num(record.lines) },
            { name: this.intl.t('pallet.ui.counts.blind'), value: yes(record.is_blind) },
            {
                name: this.intl.t('pallet.ui.counts.freeze'),
                value: rules.freeze
                    ? record.frozen.length
                        ? this.intl.t('pallet.ui.counts.n-locations-now', { n: record.frozen.length })
                        : this.intl.t('pallet.ui.counts.from-the-start')
                    : this.intl.t('pallet.ui.counts.no'),
            },
            { name: this.intl.t('pallet.ui.counts.count-again-when-off-by'), value: this.intl.t('pallet.ui.counts.units-units-or-percent', { units: rules.units, percent: rules.percent }) },
        ];
    }

    get dates() {
        const { record } = this.args;
        const { f } = this;
        return [
            { name: this.intl.t('pallet.ui.counts.planned-for'), value: f.when(record.scheduled_at) },
            { name: this.intl.t('pallet.ui.counts.due'), value: f.when(record.due_at) },
            { name: this.intl.t('pallet.ui.counts.estimate'), value: this.intl.t('pallet.ui.counts.minutes-min', { minutes: record.minutes }) },
            ...(record.repeat ? [{ name: this.intl.t('pallet.ui.counts.repeats'), value: this.intl.t('pallet.ui.counts.every-n-days', { n: record.repeat }) }] : []),
            ...(record.class ? [{ name: this.intl.t('pallet.ui.counts.class'), value: record.class }] : []),
        ];
    }
}
