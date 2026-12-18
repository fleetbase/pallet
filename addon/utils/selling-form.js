import { registerDestructor } from '@ember/destroyable';
import PkComponent, { tracked } from './pk-component';
import Selling, { netOf, totalsOf } from './selling';
import { fromCents, toCents } from './purchasing';

let counter = 0;

/** A short answer about stock: what there is of a product at the warehouse, elsewhere and on its way. */
export const keyOf = (line) => `${line.product_uuid}|${line.variant_uuid ?? ''}`;

/**
 * Writing a sales order: what the sheet for a new one and the sheet that edits a placed one share. The header is
 * `draft`, the lines are `lines`, and `payload` is both as the server takes them. `check` asks the server what they come
 * to and what can be had, a moment after something changed.
 */
export default class SellingForm extends PkComponent {
    selling = new Selling(this);

    @tracked form = null;
    @tracked order = this.args.args.order ?? null;
    @tracked customer = null;
    @tracked warehouse = null;
    @tracked draft = {
        contact: null,
        ship_to: null,
        bill_to: null,
        customer_po: '',
        price_list: '',
        ship_by: '',
        delivery_method: '',
        priority: 'normal',
        allocation_rule: 'fefo',
        min_shelf_days: '',
        allow_partial: true,
        short_rule: 'ask',
        channel: 'manual',
        shipping: '',
        customer_note: '',
        internal_note: '',
    };
    @tracked lines = [];
    @tracked checked = null;
    @tracked isStale = false;
    @tracked hasTried = false;

    /** The fields somebody chose, which a customer's terms leave alone. */
    touched = new Set();
    @tracked saved = null;
    #timer = null;

    constructor() {
        super(...arguments);
        document.addEventListener('keydown', this.onKey);
        registerDestructor(this, () => {
            clearTimeout(this.#timer);
            document.removeEventListener('keydown', this.onKey);
        });
        this.start();
        this.args.guard?.(() =>
            this.isDirty
                ? {
                      title: this.intl.t('pallet.ui.selling.leave-without-saving'),
                      body: this.intl.t('pallet.ui.selling.what-you-changed-on-this-order'),
                      accept: this.intl.t('pallet.ui.selling.leave'),
                      cancel: this.intl.t('pallet.ui.selling.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    /** The flow this is, so a key only counts while it is on top. */
    flowName = '';

    get isOnTop() {
        return this.flow.entries[this.flow.entries.length - 1]?.component === this.flowName;
    }

    /** ⌘↵ or / goes to the box that adds a product, ⌘S saves. */
    onKey = (event) => {
        const { key, target } = event;
        const isCommand = event.metaKey || event.ctrlKey;
        if (!this.isOnTop) {
            return;
        }
        if ((key === 'Enter' && isCommand) || (key === '/' && !target.closest?.('input,textarea,select,[contenteditable]'))) {
            event.preventDefault();
            document.querySelector('.pk-so-add input')?.focus();
        } else if (key === 's' && isCommand) {
            event.preventDefault();
            this.save();
        }
    };

    save = () => {};

    /* ── Reading it in ──────────────────────────────────────────────────── */

    async start() {
        const { args } = this.args;
        const form = await this.read('form', () => this.api.get('sales-orders/form', { order: args.order?.uuid }));
        if (!form || this.isDestroying) {
            return;
        }
        if (form.order) {
            await this.fill(form.order);
        } else {
            await this.begin(args, form);
        }
        this.saved = this.shape;
        this.check();
    }

    async begin(args, form) {
        this.warehouse = form.warehouses.find((house) => house.uuid === (args.warehouse?.uuid ?? form.default_warehouse)) ?? (form.warehouses.length === 1 ? form.warehouses[0] : null);
        this.draft = { ...this.draft, short_rule: form.rules.short_rule };
        if (args.customer) {
            const [row] = (await this.api.get('sales-orders/customers', { uuid: args.customer.uuid }).catch(() => [])) ?? [];
            row && (await this.setCustomer(row));
        }
        if (args.product) {
            const [row] = await this.findProducts([args.product.uuid]);
            row && this.add(row, args.quantity);
        }
    }

    async fill(order) {
        this.order = order;
        this.warehouse = this.form.warehouses.find((house) => house.uuid === order.warehouse?.uuid) ?? order.warehouse;
        this.draft = {
            // without one of its own the order goes to the customer, and saving keeps it that way
            contact: order.own_contact,
            ship_to: order.ship_to,
            bill_to: order.bill_to,
            customer_po: order.customer_po ?? '',
            price_list: order.price_list ?? '',
            ship_by: order.ship_by ?? '',
            delivery_method: order.delivery_method ?? '',
            priority: order.priority,
            allocation_rule: order.allocation_rule,
            min_shelf_days: order.min_shelf_days ?? '',
            allow_partial: order.allow_partial,
            short_rule: order.short_rule ?? this.form.rules.short_rule,
            channel: order.channel.key,
            shipping: order.shipping ? fromCents(order.shipping) : '',
            customer_note: order.customer_note ?? '',
            internal_note: order.internal_note ?? '',
        };
        Object.entries(this.draft).forEach(([key, value]) => value && this.touched.add(key));
        this.lines = order.lines.filter((line) => line.ordered > 0 || line.quantity > 0).map((line) => this.lineOf(line));
        this.customer = order.customer;
        if (order.customer) {
            const [row] = (await this.api.get('sales-orders/customers', { uuid: order.customer.uuid }).catch(() => [])) ?? [];
            if (row && !this.isDestroying) {
                this.customer = row;
            }
        }
    }

    lineOf(line) {
        return {
            ...line,
            key: ++counter,
            typed: fromCents(line.unit_price),
            quantity: line.quantity ?? '',
            discount: Number(line.discount) || 0,
            tax_name: line.tax_name ?? '',
            tax_rate: Number(line.tax_rate) || 0,
            plan: line.plan,
        };
    }

    /* ── Header ─────────────────────────────────────────────────────────── */

    edit = (key) => (value) => {
        this.touched.add(key);
        this.draft = { ...this.draft, [key]: value?.target ? (value.target.type === 'checkbox' ? value.target.checked : value.target.value) : value };
        this.error = null;
        if (key === 'shipping') {
            this.check();
        }
    };

    flip = (key) => this.edit(key)(!this.draft[key]);

    get terms() {
        return this.customer?.terms ?? {};
    }

    setCustomer = async (customer) => {
        const { terms } = customer;
        this.customer = customer;
        this.error = null;
        const given = {
            price_list: terms?.price_list ?? '',
            allow_partial: terms?.allow_partial ?? true,
            delivery_method: terms?.delivery_method ?? '',
        };
        this.draft = {
            ...this.draft,
            ...Object.fromEntries(Object.entries(given).filter(([key]) => !this.touched.has(key))),
            contact: { name: customer.name, email: customer.email, phone: customer.phone },
            ship_to: customer.places[0] ?? null,
            bill_to: null,
        };
        await this.refreshLines(true);
        this.check();
    };

    get places() {
        const own = (this.customer?.places ?? []).map((place) => ({ ...place, id: place.uuid, name: this.selling.addressText(place), place }));
        return own.filter((row) => row.name);
    }

    asPlace = (address) => (address ? { id: address.uuid ?? 'typed', uuid: address.uuid, name: this.selling.addressText(address) } : null);

    get shipTo() {
        return this.asPlace(this.draft.ship_to);
    }

    get billTo() {
        return this.asPlace(this.draft.bill_to);
    }

    pickPlace = (key) => (row) => this.edit(key)(row?.place ?? null);

    writePlace = (key) => () =>
        this.selling.dialog(
            'address',
            { address: this.draft[key], isBill: key === 'bill_to' },
            { width: 480, label: this.intl.t('pallet.ui.selling.address'), onClose: (address) => address?.line !== undefined && this.edit(key)(address) }
        );

    get contacts() {
        const { customer } = this;
        return customer ? [{ id: 'customer', name: this.selling.contactText(customer), contact: { name: customer.name, email: customer.email, phone: customer.phone } }] : [];
    }

    get contact() {
        const contact = this.draft.contact ?? this.order?.contact;
        return contact?.name || contact?.email ? { id: 'contact', name: this.selling.contactText(contact) } : null;
    }

    /** Somebody who is not a customer yet: written here, kept where Fleetbase keeps customers, and picked at once. */
    newCustomer = (name) =>
        this.selling.dialog('customer', { name }, { width: 560, label: this.intl.t('pallet.ui.selling.new-customer'), onClose: (customer) => customer?.uuid && this.setCustomer(customer) });

    pickContact = (row) => this.edit('contact')(row?.contact ?? null);

    writeContact = () =>
        this.selling.dialog(
            'contact',
            { contact: this.draft.contact },
            { width: 480, label: this.intl.t('pallet.ui.selling.contact'), onClose: (contact) => contact?.name !== undefined && this.edit('contact')(contact) }
        );

    get priceLists() {
        return (this.form?.price_lists ?? []).map((list) => ({ ...list, id: list.name }));
    }

    get priceList() {
        const { price_list: name } = this.draft;
        return name ? { id: name, name: `${name} · ${this.currency}` } : null;
    }

    offOf = (list) => (Number(list.discount) ? `−${Number(list.discount)}%` : null);

    pickList = async (row) => {
        this.edit('price_list')(row?.name ?? '');
        await this.refreshLines(true);
        this.check();
    };

    writeLists = () =>
        this.selling.dialog(
            'price-lists',
            { lists: this.form.price_lists },
            {
                width: 520,
                label: this.intl.t('pallet.ui.selling.price-lists'),
                onClose: async (lists) => {
                    if (Array.isArray(lists)) {
                        this.form = { ...this.form, price_lists: lists };
                        await this.refreshLines(true);
                        this.check();
                    }
                },
            }
        );

    writeTerms = () =>
        this.selling.dialog(
            'terms',
            { customer: this.customer, lists: this.form.price_lists, currency: this.currency },
            { width: 520, label: this.intl.t('pallet.ui.selling.terms-of-name', { name: this.customer.name }), onClose: (customer) => customer?.uuid && this.setTerms(customer) }
        );

    setTerms = async (customer) => {
        this.customer = customer;
        const { price_list: list, allow_partial: partial, delivery_method: method } = customer.terms;
        const given = { price_list: list ?? '', allow_partial: partial, delivery_method: method ?? '' };
        this.draft = { ...this.draft, ...Object.fromEntries(Object.entries(given).filter(([key]) => !this.touched.has(key))) };
        await this.refreshLines(true);
        this.check();
    };

    pickWarehouse = async (warehouse) => {
        this.warehouse = warehouse;
        this.lines = this.lines.map((line) => ({ ...line, plan: undefined }));
        this.check();
    };

    get methods() {
        return ['own_fleet', 'carrier', 'pickup'].map((id) => ({ id, name: this.selling.methodName(id) }));
    }

    get method() {
        return this.methods.find((row) => row.id === this.draft.delivery_method) ?? null;
    }

    get priorities() {
        return ['low', 'normal', 'high', 'urgent'].map((id) => ({ id, name: this.selling.priorityName(id) }));
    }

    get priority() {
        return this.priorities.find((row) => row.id === this.draft.priority);
    }

    get rules() {
        return ['fefo', 'fifo', 'hand'].map((id) => ({ id, name: this.selling.ruleName(id) }));
    }

    get rule() {
        return this.rules.find((row) => row.id === this.draft.allocation_rule);
    }

    get shortRules() {
        return ['backorder', 'ask', 'cancel'].map((id) => ({ id, name: this.selling.shortRuleName(id), isOn: id === this.draft.short_rule }));
    }

    pickId = (key) => (row) => this.edit(key)(row?.id ?? '');

    /* ── Lines ──────────────────────────────────────────────────────────── */

    findProducts = async (uuids) => (await this.api.get('sales-orders/products', { warehouse: this.warehouse?.uuid, price_list: this.draft.price_list, uuids }).catch(() => [])) ?? [];

    /** Prices the lines again for another customer or list; a price somebody typed stays. */
    async refreshLines() {
        if (!this.lines.length) {
            return;
        }
        const rows = await this.findProducts([...new Set(this.lines.map((line) => line.product_uuid))]);
        if (this.isDestroying) {
            return;
        }
        const known = new Map(rows.map((row) => [keyOf(row), row]));
        this.lines = this.lines.map((line) => {
            const row = known.get(keyOf(line));
            return row && !line.isPriced ? { ...line, typed: fromCents(row.unit_price) } : line;
        });
    }

    get usualTax() {
        const last = this.lines[this.lines.length - 1];
        const [first] = this.form?.taxes ?? [];
        return last ? { tax_name: last.tax_name, tax_rate: last.tax_rate } : { tax_name: first?.name ?? '', tax_rate: first?.rate ?? 0 };
    }

    add = (row, quantity) => {
        const had = this.lines.find((line) => keyOf(line) === keyOf(row) && !line.plan?.original);
        if (had) {
            this.change(had, { quantity: (Number(had.quantity) || 0) + (Number(quantity) || 1) });
            return;
        }
        this.lines = [...this.lines, this.lineOf({ ...row, ...this.usualTax, uuid: null, discount: 0, quantity: Number(quantity) || 1 })];
        this.error = null;
        this.check();
    };

    addFound = (row) => this.add(row);

    change(line, patch) {
        this.lines = this.lines.map((one) => (one.key === line.key ? { ...one, ...patch } : one));
        this.error = null;
        this.check();
    }

    /** Another amount is another question, so what was decided about the rest goes. */
    setQuantity = (line, event) =>
        this.change(line, {
            quantity: event.target.value === '' ? '' : Math.max(0, parseInt(event.target.value, 10) || 0),
            ...(line.plan && !line.plan.original ? { plan: undefined } : {}),
        });
    setPrice = (line, event) => this.change(line, { typed: event.target.value, isPriced: true });
    setDiscount = (line, event) => this.change(line, { discount: event.target.value === '' ? '' : Math.min(100, Math.max(0, Number(event.target.value) || 0)) });
    setTax = (line, event) => {
        const tax = this.taxes.find((one) => one.name === event.target.value);
        this.change(line, { tax_name: tax?.name ?? '', tax_rate: tax?.rate ?? 0 });
    };

    drop = (line) => {
        this.lines = this.lines.filter((one) => one.key !== line.key);
        this.check();
    };

    get taxes() {
        const list = [...(this.form?.taxes ?? []), ...this.lines.map((line) => ({ name: line.tax_name, rate: line.tax_rate }))];
        return list.filter((tax, index) => tax.name && list.findIndex((one) => one.name === tax.name) === index);
    }

    /** The lines as the server takes them. */
    get sent() {
        return this.lines.map((line) => ({
            uuid: line.uuid ?? null,
            product_uuid: line.product_uuid,
            variant_uuid: line.variant_uuid ?? null,
            quantity: Number(line.quantity) || 0,
            unit_price: toCents(line.typed),
            discount: Number(line.discount) || 0,
            tax_name: line.tax_name || null,
            tax_rate: line.tax_rate || 0,
            ...(line.plan === undefined ? {} : { plan: line.plan }),
        }));
    }

    haveOf = (line) => this.checked?.availability?.[keyOf(line)] ?? { free: line.free ?? 0, elsewhere: line.elsewhere ?? [], incoming: line.incoming ?? [] };

    /* ── What it comes to ───────────────────────────────────────────────── */

    get currency() {
        return this.order?.currency ?? this.form?.currency ?? this.f.homeCurrency();
    }

    money = (amount) => this.f.money(amount, this.currency);

    get symbol() {
        return this.f.symbol(this.currency);
    }

    get totals() {
        return totalsOf(this.sent, toCents(this.draft.shipping) ?? 0);
    }

    get credit() {
        return this.checked?.credit ?? null;
    }

    /** How far it goes over what the customer may owe, unless somebody agreed to it. */
    get overCredit() {
        return this.order?.credit_state === 'approved' ? 0 : (this.credit?.over ?? 0);
    }

    check() {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => {
            if (!this.isDestroying && this.form) {
                this.loadError = null;
                this.read('checked', () => this.api.post('sales-orders/check', { uuid: this.order?.uuid ?? null, order: this.payload }));
            }
        }, 250);
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get payload() {
        const { draft } = this;
        return {
            ...draft,
            customer_uuid: this.customer?.uuid ?? null,
            warehouse_uuid: this.warehouse?.uuid ?? null,
            currency: this.currency,
            ship_by: draft.ship_by || null,
            price_list: draft.price_list || null,
            delivery_method: draft.delivery_method || null,
            min_shelf_days: draft.min_shelf_days === '' ? null : Number(draft.min_shelf_days),
            shipping: toCents(draft.shipping) ?? 0,
            lines: this.sent,
        };
    }

    get shape() {
        return JSON.stringify(this.payload);
    }

    get isDirty() {
        return this.saved !== null && this.shape !== this.saved;
    }

    store = (more = {}) =>
        this.act('save', async () => {
            const order = { ...this.payload, read_at: this.order?.read_at };
            try {
                return this.order ? await this.api.put(`sales-orders/${this.order.uuid}/draft`, { order, ...more }) : await this.api.post('sales-orders/draft', { order, ...more });
            } catch (error) {
                this.isStale = Boolean(error?.payload?.is_stale ?? error?.is_stale ?? error?.status === 409);
                throw error;
            }
        });

    /** After a save that stays here: the lines get the ids they were saved under, so the next save changes them. */
    async readAgain(uuid = this.order.uuid) {
        const order = await this.api.get(`sales-orders/${uuid}/document`).catch(() => null);
        if (order && !this.isDestroying) {
            await this.fill(order);
            this.saved = this.shape;
            this.check();
        }
    }

    /** Somebody else saved it meanwhile: take theirs, and lose what was typed here. */
    reload = async () => {
        this.isStale = false;
        this.error = null;
        await this.readAgain();
    };

    netOf = netOf;
}
