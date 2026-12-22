import PkComponent from '../../utils/pk-component';
import { openDocument } from '../../utils/pk-open';

/** A sales order at a glance: its lines, what it comes to, who it is for and how it goes out. */
export default class SalesOrderTabOverviewComponent extends PkComponent {
    get doc() {
        return this.args.doc;
    }

    get order() {
        return this.doc.order;
    }

    money = (amount) => this.f.money(amount, this.order.currency);

    get totals() {
        const { totals, lines, delivery_method: method } = this.order;
        const off = lines.filter((line) => Number(line.discount) > 0);
        return [
            { label: this.intl.t('pallet.ui.selling.subtotal'), value: this.money(totals.subtotal) },
            {
                label: this.intl.t('pallet.ui.selling.discount-2'),
                value: totals.discounts
                    ? [
                          `−${this.money(totals.discounts)}`,
                          off.length === 1
                              ? this.intl.t('pallet.ui.selling.share-on-name', { share: Number(off[0].discount), name: off[0].sku ?? off[0].name })
                              : this.intl.t('pallet.ui.selling.on-count-lines', { count: off.length }),
                      ].join(' · ')
                    : this.money(0),
            },
            { label: this.intl.t('pallet.ui.selling.shipping-2'), value: [this.money(totals.shipping), this.doc.selling.methodShort(method)].filter(Boolean).join(' · ') },
            ...(totals.taxes.length
                ? totals.taxes.map((tax) => ({ label: tax.name, value: this.money(tax.amount) }))
                : [{ label: this.intl.t('pallet.ui.selling.tax-2'), value: this.money(0) }]),
            { label: this.intl.t('pallet.ui.selling.total'), value: this.money(totals.total), strong: true },
        ];
    }

    get net() {
        return this.order.lines.reduce((sum, line) => sum + line.net, 0);
    }

    get cards() {
        const { order, f } = this;
        const { selling } = this.doc;
        const { customer, contact, ship_to: to, channel, credit } = order;
        return [
            {
                title: this.intl.t('pallet.ui.selling.customer-2'),
                edit: customer ? this.editCustomer : null,
                facts: [
                    { label: this.intl.t('pallet.ui.selling.customer-2'), value: customer?.name, strong: true },
                    { label: this.intl.t('pallet.ui.selling.contact'), value: contact?.name },
                    { label: this.intl.t('pallet.ui.selling.phone'), value: contact?.phone ?? customer?.phone },
                    { label: this.intl.t('pallet.ui.selling.email'), value: contact?.email ?? customer?.email },
                    { label: this.intl.t('pallet.ui.selling.customer-po-2'), value: order.customer_po, mono: true },
                    { label: this.intl.t('pallet.ui.selling.price-list-2'), value: [order.price_list ?? this.intl.t('pallet.ui.selling.selling-prices'), order.currency].join(' · ') },
                    credit && {
                        label: this.intl.t('pallet.ui.selling.credit-left'),
                        value: credit.over ? this.intl.t('pallet.ui.selling.amount-over-the-limit', { amount: this.money(credit.over) }) : this.money(credit.limit - credit.after),
                        tone: credit.over ? 'pk-t-crit' : '',
                    },
                ],
            },
            {
                title: this.intl.t('pallet.ui.selling.delivery-2'),
                facts: [
                    { label: this.intl.t('pallet.ui.selling.ship-to-2'), value: to && [to.line ?? to.name, to.line2].filter(Boolean).join(', ') },
                    { label: this.intl.t('pallet.ui.selling.postcode'), value: to && [to.postcode, to.city].filter(Boolean).join(' · ') },
                    order.bill_to && { label: this.intl.t('pallet.ui.selling.bill-to-2'), value: selling.addressText(order.bill_to) },
                    { label: this.intl.t('pallet.ui.selling.method'), value: selling.methodName(order.delivery_method) ?? this.intl.t('pallet.ui.selling.not-chosen-yet') },
                    { label: this.intl.t('pallet.ui.selling.ship-by-2'), value: f.fullDate(order.ship_by), tone: order.is_late ? 'pk-t-crit' : '' },
                    {
                        label: this.intl.t('pallet.ui.selling.partial'),
                        value: order.allow_partial ? this.intl.t('pallet.ui.selling.allowed-2') : this.intl.t('pallet.ui.selling.ship-complete-2'),
                    },
                    { label: this.intl.t('pallet.ui.selling.priority-2'), value: selling.priorityName(order.priority) },
                ],
            },
            {
                title: this.intl.t('pallet.ui.selling.order'),
                facts: [
                    { label: this.intl.t('pallet.ui.selling.channel'), value: [channel.label, channel.reference].filter(Boolean).join(' ') },
                    { label: this.intl.t('pallet.ui.selling.order-date'), value: f.fullDate(order.placed_at ?? order.created_at) },
                    {
                        label: this.intl.t('pallet.ui.selling.warehouse'),
                        value: order.warehouse?.name,
                        open: order.warehouse && (() => openDocument(this, { kind: 'warehouse', id: order.warehouse.id })),
                    },
                    { label: this.intl.t('pallet.ui.selling.allocation-2'), value: selling.ruleName(order.allocation_rule) },
                    { label: this.intl.t('pallet.ui.selling.shelf-life-2'), value: this.intl.t('pallet.ui.selling.at-least-days-days-on-ship', { days: order.shelf_days }) },
                    { label: this.intl.t('pallet.ui.selling.created'), value: [f.when(order.created_at), order.created_by].filter(Boolean).join(' · ') },
                    order.confirmed_to && { label: this.intl.t('pallet.ui.selling.confirmed'), value: `${f.when(order.confirmed_at)} · ${order.confirmed_to}` },
                ],
            },
        ].map((card) => ({ ...card, facts: card.facts.filter(Boolean).map((fact) => ({ ...fact, value: fact.value || '—' })) }));
    }

    get canEdit() {
        return this.order.can.edit === true;
    }

    /** The customer's own name, email, phone and addresses, as every order of theirs sees them. */
    editCustomer = async () => {
        const [customer] = (await this.act('customer', () => this.api.get('sales-orders/customers', { uuid: this.order.customer.uuid }))) ?? [];
        if (customer) {
            this.doc.selling.dialog('customer', { customer }, { width: 560, label: this.intl.t('pallet.ui.selling.customer-details'), onClose: (saved) => saved?.uuid && this.doc.load?.() });
        }
    };

    openLine = (line) => line.product_id && openDocument(this, { kind: 'product', id: line.product_id });
    openLines = () => this.doc.goTab('lines');
    editNotes = () => this.doc.selling.edit(this.order);
}
