import PkComponent, { tracked } from '../../utils/pk-component';
import { returnState } from '../../utils/receipts';

const TONES = { damaged: 'pk-crit', missing: 'pk-crit', wrong_item: 'pk-crit', quality: 'pk-crit', over: 'pk-sky', shelf_life: 'pk-warn', price: 'pk-neu' };
const STATUS = { open: 'pk-warn', awaiting_bill: 'pk-neu', returning: 'pk-sky', returned: 'pk-sky', closed: 'pk-ok', info: 'pk-neu' };

/** What was wrong with an order's deliveries, and how each was settled. `@doc`: the document. */
export default class PurchaseOrderTabDiscrepanciesComponent extends PkComponent {
    @tracked body = null;
    @tracked chosen = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders', 'stock'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    load = () => this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/discrepancies`));

    get rows() {
        const types = {
            damaged: this.intl.t('pallet.ui.receiving.damaged'),
            missing: this.intl.t('pallet.ui.receiving.missing-2'),
            over: this.intl.t('pallet.ui.receiving.over-2'),
            shelf_life: this.intl.t('pallet.ui.receiving.shelf-life'),
            wrong_item: this.intl.t('pallet.ui.receiving.wrong-item'),
            quality: this.intl.t('pallet.ui.receiving.quality'),
            price: this.intl.t('pallet.ui.receiving.price'),
        };
        const states = {
            open: this.intl.t('pallet.ui.receiving.open'),
            awaiting_bill: this.intl.t('pallet.ui.receiving.awaiting-bill'),
            returning: this.intl.t('pallet.ui.receiving.return-under-way'),
            returned: this.intl.t('pallet.ui.receiving.credit-expected'),
            closed: this.intl.t('pallet.ui.receiving.closed'),
            info: this.intl.t('pallet.ui.receiving.info'),
        };
        return (this.body?.rows ?? []).map((row) => ({
            ...row,
            typeName: types[row.type] ?? this.f.label(row.type),
            typeTone: TONES[row.type] ?? 'pk-neu',
            statusName: states[row.status] ?? this.f.label(row.status),
            statusTone: STATUS[row.status] ?? 'pk-neu',
            how: this.howOf(row),
            canSettle: ['open', 'awaiting_bill'].includes(row.status),
            canReturn: row.in_stock > 0 && row.status === 'open',
            canWriteOff: row.in_stock >= row.quantity,
            valueText: row.value === null ? '—' : this.f.money(row.value, row.currency),
            canAccept: row.is_held || row.type !== 'damaged',
        }));
    }

    howOf(row) {
        if (row.return) {
            return this.intl.t('pallet.ui.receiving.return-number', { number: row.return.number });
        }
        if (row.type === 'price' && !row.resolution) {
            return this.intl.t('pallet.ui.receiving.billed-billed-ordered-at-price', { billed: this.f.money(row.billed_price, row.currency), price: this.f.money(row.price, row.currency) });
        }
        return (
            {
                return: this.intl.t('pallet.ui.receiving.return-to-supplier'),
                keep: this.intl.t('pallet.ui.receiving.kept-as-damaged-stock'),
                write_off: this.intl.t('pallet.ui.receiving.written-off-2'),
                credit: this.intl.t('pallet.ui.receiving.credit-asked-stock-kept'),
                accepted: row.billed ? this.intl.t('pallet.ui.receiving.accepted-bill-count', { count: this.f.num(row.billed) }) : this.intl.t('pallet.ui.receiving.accepted-2'),
                refused: this.intl.t('pallet.ui.receiving.refused-at-the-dock'),
                use_first: this.intl.t('pallet.ui.receiving.accepted-use-first'),
                quarantine: this.intl.t('pallet.ui.receiving.in-quarantine'),
                replacement: this.intl.t('pallet.ui.receiving.replacement-asked'),
                receipt_reversed: this.intl.t('pallet.ui.receiving.its-receipt-was-reversed'),
                closed: this.intl.t('pallet.ui.receiving.closed'),
            }[row.resolution] ?? '—'
        );
    }

    get current() {
        return this.rows.find((row) => row.uuid === this.chosen) ?? this.rows.find((row) => row.canSettle) ?? this.rows[0] ?? null;
    }

    get returns() {
        return (this.body?.returns ?? []).map((row) => ({ ...row, ...returnState.call(this, row) }));
    }

    get supplierName() {
        return this.body?.supplier.name ?? this.intl.t('pallet.ui.receiving.this-supplier');
    }

    get openCount() {
        return this.rows.filter((row) => row.is_open).length;
    }

    choose = (row) => (this.chosen = row.uuid);
    add = () =>
        this.flow.dialog('purchase-order/report-issue', { order: this.order, reasons: this.body.reasons }, { width: 560, label: this.intl.t('pallet.ui.receiving.add-a-discrepancy') });
    sendBack = (row) =>
        this.flow.sheet('purchase-order/return-goods', { order: this.order, discrepancy: row?.uuid }, { width: 1060, label: this.intl.t('pallet.ui.receiving.return-to-supplier') });
    openReturn = (row) => this.flow.sheet('purchase-order/supplier-return', { row, order: this.order }, { width: 900, label: row.number });

    settle = async (row, how) => {
        const ask = {
            credit: {
                title: this.intl.t('pallet.ui.receiving.ask-for-a-credit-and-keep'),
                body: this.intl.t('pallet.ui.receiving.it-waits-for-the-suppliers-bill'),
                accept: this.intl.t('pallet.ui.receiving.wait-for-a-credit'),
            },
            write_off: {
                title: this.intl.t('pallet.ui.receiving.write-off-count', { count: this.f.num(row.quantity) }),
                body: this.intl.t('pallet.ui.receiving.they-leave-stock-with-an-adjustment'),
                accept: this.intl.t('pallet.ui.receiving.write-off'),
                danger: true,
            },
            accept: {
                title: this.intl.t('pallet.ui.receiving.accept-as-is'),
                body: row.is_held ? this.intl.t('pallet.ui.receiving.the-units-are-no-longer-held') : this.intl.t('pallet.ui.receiving.nothing-more-is-expected-from-the'),
                accept: this.intl.t('pallet.ui.receiving.accept-as-is-2'),
            },
            close: {
                title: this.intl.t('pallet.ui.receiving.close-this-discrepancy'),
                body: this.intl.t('pallet.ui.receiving.use-this-once-the-bill-agrees'),
                accept: this.intl.t('pallet.ui.receiving.close'),
            },
        }[how];
        if (!(await this.flow.confirm(ask))) {
            return;
        }
        if (await this.act('settle', () => this.api.post(`discrepancies/${row.uuid}/resolve`, { how }))) {
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(this.intl.t('pallet.ui.receiving.discrepancy-number-settled', { number: row.number }));
        }
    };

    /** A letter in the person's own mail, with what is known filled in. Nothing is sent from here. */
    mailTo = (row) => {
        const subject = this.intl.t('pallet.ui.receiving.order-count-product-problem', {
            order: this.order.number,
            count: row.quantity,
            product: row.product,
            problem: row.typeName.toLowerCase(),
        });
        const body = [
            this.intl.t('pallet.ui.receiving.about-our-order-order-receipt-receipt', { order: this.order.number, receipt: row.receipt ?? '—' }),
            `${row.quantity} × ${row.product}: ${row.typeName}${row.reason ? `, ${row.reason}` : ''}`,
        ].join('\n\n');
        return `mailto:${this.body.supplier.email}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
    };
}
