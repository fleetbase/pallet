import PkComponent, { tracked } from '../../utils/pk-component';
import { createReturn } from '../../utils/pk-open';

/** What came back on an order, where it went, what it gave back, and the ledger rows. `@doc` is the sales order's document. */
export default class SalesOrderTabReturnsComponent extends PkComponent {
    @tracked tab = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['sales-returns', 'sales-orders'], this.load);
    }

    load = async () => {
        await Promise.resolve();
        await this.read('tab', () => this.api.get(`sales-returns/order/${this.args.doc.id}`));
    };

    get figures() {
        const { tab, f } = this;
        return [
            { label: this.intl.t('pallet.ui.fulfil.shipped'), value: f.num(tab.shipped) },
            { label: this.intl.t('pallet.ui.fulfil.returned'), value: f.num(tab.returned), note: tab.open ? this.intl.t('pallet.ui.fulfil.n-more-expected', { n: tab.open }) : '' },
            { label: this.intl.t('pallet.ui.fulfil.restocked'), value: f.num(tab.restocked) },
            {
                label: this.intl.t('pallet.ui.fulfil.written-off'),
                value: f.num(tab.scrapped),
                tone: tab.scrapped ? 'pk-t-crit' : '',
                note: tab.scrapped
                    ? tab.scrapped_cost === null
                        ? this.intl.t('pallet.ui.fulfil.no-cost-known')
                        : this.intl.t('pallet.ui.fulfil.amount-at-cost', { amount: f.money(tab.scrapped_cost, f.homeCurrency()) })
                    : '',
            },
            { label: this.intl.t('pallet.ui.fulfil.credited'), value: f.money(tab.credited, tab.currency) },
        ];
    }

    get ledger() {
        const { f } = this;
        const names = {
            returned: [this.intl.t('pallet.ui.fulfil.returned'), 'pk-ok'],
            written_off: [this.intl.t('pallet.ui.fulfil.scrapped'), 'pk-crit'],
            returned_to_supplier: [this.intl.t('pallet.ui.fulfil.back-to-supplier'), 'pk-neu'],
        };
        return this.tab.ledger.map((row) => {
            const [text, tone] =
                row.disposition === 'quarantine'
                    ? [this.intl.t('pallet.ui.fulfil.quarantined'), 'pk-warn']
                    : row.disposition === 'restock'
                      ? [this.intl.t('pallet.ui.fulfil.restocked'), 'pk-ok']
                      : (names[row.type] ?? [f.label(row.type), 'pk-neu']);
            return { ...row, type: { text, tone }, sign: f.signed(row.units), tone: row.units < 0 ? 'pk-t-crit' : 'pk-t-ok' };
        });
    }

    create = () => createReturn(this.flow, { order: { id: this.args.doc.id, number: this.args.doc.record?.order_number ?? this.args.doc.record?.number ?? this.args.doc.title } });
    open = (record) => this.openRoute('orders.returns', { queryParams: { open: record.public_id } });
    openLedger = () => this.openRoute('inventory.movements', { queryParams: { q: this.args.doc.title } });
}
