import PkComponent from '../../utils/pk-component';
import ReturnWords from '../../utils/return-words';

/** What became of a return: each line's grade, where it went and what it gave back. `@record`, `@onOpen` to open it. */
export default class SalesOrderReturnCardComponent extends PkComponent {
    words = new ReturnWords(this.intl);

    get record() {
        return this.args.record;
    }

    money = (amount) => this.f.money(amount, this.record.currency);

    get rows() {
        const { words, f } = this;
        return this.record.lines.flatMap((line) => {
            const done = line.results.filter((result) => result.is_posted);
            const units = done.reduce((sum, result) => sum + result.quantity, 0);
            const base = { name: line.product.name, photo: line.product.photo, sku: line.product.sku };
            return [
                ...done.map((result, index) => ({
                    ...base,
                    id: result.id,
                    units: f.num(result.quantity),
                    grade: words.grade(result.grade),
                    went: { text: words.went(result) },
                    files: result.files,
                    credit: index || line.credit === null ? '—' : this.money(line.credit),
                })),
                ...(line.waiting
                    ? [
                          {
                              ...base,
                              id: `${line.uuid}w`,
                              units: f.num(line.waiting),
                              grade: { text: '—' },
                              went: { text: this.intl.t('pallet.ui.fulfil.waits-for-inspection'), tone: 'pk-warn' },
                              credit: '—',
                          },
                      ]
                    : []),
                ...(line.open
                    ? [
                          {
                              ...base,
                              id: `${line.uuid}o`,
                              units: '0',
                              grade: { text: '—' },
                              went: { text: this.intl.t('pallet.ui.fulfil.n-still-expected', { n: line.open }), tone: 'pk-warn' },
                              credit: '—',
                          },
                      ]
                    : []),
                ...(line.closed_short
                    ? [
                          {
                              ...base,
                              id: `${line.uuid}s`,
                              units: '0',
                              grade: { text: '—' },
                              went: { text: this.intl.t('pallet.ui.fulfil.n-never-came', { n: line.closed_short }), tone: 'pk-neu' },
                              credit: '—',
                          },
                      ]
                    : []),
                ...(!units && !line.waiting && !line.open && !line.closed_short
                    ? [{ ...base, id: line.uuid, units: f.num(line.received), grade: { text: '—' }, went: { text: '—' }, credit: '—' }]
                    : []),
            ];
        });
    }

    get facts() {
        const { record, f, words } = this;
        const pickup = record.pickup?.tracking ?? record.pickup?.id;
        return [
            { name: this.intl.t('pallet.ui.fulfil.method'), text: [words.method(record.method), record.carrier, record.tracking_number].filter(Boolean).join(' · ') },
            ...(record.method === 'fleetops'
                ? [
                      {
                          name: record.collected_at ? this.intl.t('pallet.ui.fulfil.picked-up') : this.intl.t('pallet.ui.fulfil.pickup'),
                          text: [record.collected_at ? f.when(record.collected_at) : f.when(record.window[0]), pickup && `Fleet-Ops ${pickup}`].filter(Boolean).join(' · '),
                      },
                  ]
                : []),
            ...(record.received_at
                ? [{ name: this.intl.t('pallet.ui.fulfil.received'), text: [f.when(record.received_at), record.dock, record.received_by].filter(Boolean).join(' · ') }]
                : []),
            ...(record.inspected_at ? [{ name: this.intl.t('pallet.ui.fulfil.inspected'), text: [f.when(record.inspected_at), record.inspected_by].filter(Boolean).join(' · ') }] : []),
            ...(record.note ? [{ name: this.intl.t('pallet.ui.fulfil.note'), text: record.note }] : []),
            ...record.credits.map((credit) => ({
                name: credit.how === 'replace' ? this.intl.t('pallet.ui.fulfil.replacement') : words.settle(credit.how),
                number: credit.number,
                order: credit.order,
                text:
                    credit.how === 'replace'
                        ? ''
                        : credit.tax
                          ? this.intl.t('pallet.ui.fulfil.total-incl-tax', { total: this.money(credit.total), tax: credit.taxes.map((tax) => tax.name).join(', ') })
                          : this.money(credit.total),
            })),
            ...record.wrote.map((one) => ({ name: one.name, text: one.text })),
        ].map((fact, id) => ({ ...fact, id }));
    }

    get credit() {
        return [...this.record.credits].reverse().find((credit) => credit.number);
    }

    pdf = (number) => this.act('pdf', () => this.api.download(`sales-returns/${this.record.public_id}/pdf`, { number }, { fileName: `${number ?? this.record.number}.pdf` }));

    openReplacement = (order) => this.openRoute('orders.sales-orders.details', order.id);
}
