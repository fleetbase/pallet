import PkComponent, { tracked } from '../../utils/pk-component';
import { htmlSafe } from '@ember/template';
import { format } from 'date-fns';

/** How a supplier keeps its promises: on time by month, lead time, quality, and every receipt against its date. */
export default class SupplierTabPerformanceComponent extends PkComponent {
    @tracked body = null;
    @tracked span = 12;

    spans = [3, 6, 12, 24];

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders', 'stock'], this.load);
    }

    get record() {
        return this.args.doc.record;
    }

    load = () => this.read('body', () => this.api.get(`suppliers/${this.record.uuid}/performance`, { months: this.span }));

    choose = (event) => {
        this.span = Number(event.target.value);
        this.load();
    };

    spanName = (months) => this.intl.t('pallet.ui.suppliers.last-months-months', { months });

    get months() {
        const { onTimeTone } = this.args.doc.sourcing;
        return (this.body?.months ?? []).map(({ month, deliveries, in_time, on_time }) => {
            const day = new Date(`${month}-01T00:00:00`);
            return {
                month,
                label: format(day, 'MMM'),
                text: on_time === null ? '' : `${on_time}%`,
                tone: onTimeTone(on_time).replace('pk-t-', 'is-'),
                height: htmlSafe(`height: ${on_time === null ? 0 : Math.max(3, on_time)}%`),
                title: deliveries
                    ? this.intl.t('pallet.ui.suppliers.month-good-of-all-receipts-on', { month: format(day, 'MMM yyyy'), good: in_time, all: deliveries })
                    : this.intl.t('pallet.ui.suppliers.month-nothing-received', { month: format(day, 'MMM yyyy') }),
            };
        });
    }

    get hasReceipts() {
        return this.body?.months.some((month) => month.deliveries);
    }

    get lead() {
        const { score, quoted } = this.body ?? {};
        const days = (value) => (value === null || value === undefined ? '—' : this.f.num(value));
        return [
            { label: this.intl.t('pallet.ui.suppliers.quoted'), value: days(quoted) },
            { label: this.intl.t('pallet.ui.suppliers.average'), value: days(score?.lead?.average), tone: quoted && score?.lead?.average > quoted ? 'pk-t-crit' : '' },
            { label: this.intl.t('pallet.ui.suppliers.fastest'), value: days(score?.lead?.fastest) },
            { label: this.intl.t('pallet.ui.suppliers.slowest'), value: days(score?.lead?.slowest) },
        ];
    }

    get quality() {
        const { quality } = this.body ?? {};
        return quality
            ? [
                  {
                      label: this.intl.t('pallet.ui.suppliers.damaged-deliveries-2'),
                      value: this.intl.t('pallet.ui.suppliers.count-of-all', { count: quality.damaged, all: quality.receipts }),
                      tone: quality.damaged ? 'pk-t-warn' : '',
                  },
                  { label: this.intl.t('pallet.ui.suppliers.qc-failures'), value: this.f.num(quality.failed), tone: quality.failed ? 'pk-t-crit' : '' },
                  {
                      label: this.intl.t('pallet.ui.suppliers.returns'),
                      value: quality.returns ? `${this.f.num(quality.returns)} · ${this.args.doc.sourcing.amounts(quality.returned)}` : '0',
                  },
                  {
                      label: this.intl.t('pallet.ui.suppliers.price-changes'),
                      value:
                          quality.prices === null ? this.intl.t('pallet.ui.suppliers.none-yet') : this.intl.t('pallet.ui.suppliers.percent-avg', { percent: this.f.signed(quality.prices) }),
                      tone: quality.prices > 0 ? 'pk-t-warn' : '',
                  },
              ]
            : [];
    }

    get rows() {
        return (this.body?.rows ?? []).map((row) => ({
            ...row,
            key: `${row.order.uuid}-${row.receipt ?? ''}`,
            late: this.lateText(row),
            lateTone: row.is_cancelled || row.days_late === null ? 'pk-muted' : row.days_late > 0 ? 'pk-t-crit' : 'pk-t-ok',
            fillText: row.fill === null || row.fill === undefined ? '—' : `${row.fill}%`,
            notes: this.issuesOf(row),
        }));
    }

    lateText({ days_late: days, receipt, is_cancelled }) {
        if (is_cancelled || days === null) {
            return '—';
        }
        if (!receipt) {
            return days > 0 ? this.intl.t('pallet.ui.suppliers.days-open', { days }) : this.intl.t('pallet.ui.suppliers.not-due');
        }
        return days > 0 ? this.f.num(days) : days < 0 ? this.intl.t('pallet.ui.suppliers.early-days', { days: -days }) : this.intl.t('pallet.ui.suppliers.on-the-day');
    }

    issuesOf({ issues, damaged, is_cancelled, receipt, days_late: days }) {
        if (is_cancelled) {
            return this.intl.t('pallet.ui.suppliers.cancelled');
        }
        if (!receipt) {
            return days > 0 ? this.intl.t('pallet.ui.suppliers.late') : '—';
        }
        const name = {
            damaged: this.intl.t('pallet.ui.suppliers.damaged'),
            short: this.intl.t('pallet.ui.suppliers.short'),
            over: this.intl.t('pallet.ui.suppliers.over'),
            wrong_item: this.intl.t('pallet.ui.suppliers.wrong-item'),
            quality: this.intl.t('pallet.ui.suppliers.failed-qc'),
            price: this.intl.t('pallet.ui.suppliers.price-2'),
        };
        const list = Object.entries(issues ?? {}).map(([type, units]) => `${this.f.num(units)} ${name[type] ?? this.f.label(type).toLowerCase()}`);
        return list.join(' · ') || (damaged ? this.intl.t('pallet.ui.suppliers.count-damaged', { count: this.f.num(damaged) }) : '—');
    }

    open = (row) => this.openRoute('orders.purchase-orders.details', row.order.id);
}
