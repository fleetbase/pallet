import PkComponent, { tracked } from '../../utils/pk-component';

const blank = (address) => ({ name: '', line: '', line2: '', city: '', postcode: '', country: '', ...(address ?? {}) });

/**
 * A new customer, or the contact details of one there is: `@args.customer` to correct one, `@args.name` what was typed
 * in the picker. It is kept where Fleetbase keeps customers (Fleet-Ops), so it is the same customer there. Closes with
 * the customer as the picker shows them.
 */
export default class SalesOrderCustomerComponent extends PkComponent {
    @tracked draft = {
        name: this.customer?.name ?? this.args.args.name ?? '',
        email: this.customer?.email ?? '',
        phone: this.customer?.phone ?? '',
        note: this.customer?.note ?? '',
    };
    @tracked address = blank();

    constructor() {
        super(...arguments);
        this.args.guard?.(() => (this.isChanged ? this.question : null));
    }

    get question() {
        return {
            title: this.intl.t('pallet.ui.selling.leave-without-saving'),
            body: this.intl.t('pallet.ui.selling.what-you-typed-is-not-kept'),
            accept: this.intl.t('pallet.ui.selling.leave'),
            cancel: this.intl.t('pallet.ui.selling.keep-editing'),
            icon: 'warning',
        };
    }

    get customer() {
        return this.args.args.customer ?? null;
    }

    get isNew() {
        return !this.customer;
    }

    get isChanged() {
        const { draft, customer } = this;
        return (
            ['name', 'email', 'phone', 'note'].some((key) => (draft[key] ?? '') !== (customer?.[key] ?? (key === 'name' ? (this.args.args.name ?? '') : ''))) ||
            Boolean(this.address.line.trim())
        );
    }

    get places() {
        return (this.customer?.places ?? []).map((place) => ({
            id: place.uuid,
            text: [place.line ?? place.name, place.line2, place.city, place.postcode, place.country].filter(Boolean).join(', '),
        }));
    }

    save = async (event) => {
        event.preventDefault();
        const { draft, address } = this;
        if (!draft.name.trim()) {
            this.error = this.intl.t('pallet.ui.selling.give-the-customer-a-name');
            return;
        }
        const body = { ...draft, address: address.line.trim() ? address : null };
        const customer = await this.act('save', () => (this.isNew ? this.api.post('sales-orders/customers', body) : this.api.put(`sales-orders/customers/${this.customer.uuid}`, body)));
        if (customer) {
            this.api.changed('sales-orders');
            this.flow.toast({
                text: this.isNew ? this.intl.t('pallet.ui.selling.name-added-as-a-customer', { name: customer.name }) : this.intl.t('pallet.ui.selling.name-saved', { name: customer.name }),
            });
            this.args.close(customer);
        }
    };
}
