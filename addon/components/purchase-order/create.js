import { registerDestructor } from '@ember/destroyable';
import { addDays, format } from 'date-fns';
import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing, { netOf, totalsOf } from '../../utils/purchasing';

const INCOTERMS = ['EXW', 'FCA', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP', 'FAS', 'FOB', 'CFR', 'CIF'];
const day = (date) => format(date, 'yyyy-MM-dd');
let counter = 0;

/**
 * Writes a purchase order: a new one, a draft, or an approved one that was not sent. `@args`: `order` to edit one, or
 * what a new one starts with: `product` and `quantity`, `supplier`, `warehouse`, or `plan` (one order of the low stock plan).
 */
export default class PurchaseOrderCreateComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked form = null;
    @tracked order = this.args.args.order ?? null;
    @tracked supplier = null;
    @tracked warehouse = null;
    @tracked draft = {
        expected_at: '',
        currency: this.f.homeCurrency(),
        payment_terms: '',
        incoterms: '',
        ship_via: '',
        supplier_quote: '',
        buyer_uuid: '',
        contact: null,
        receive_into_uuid: '',
        order_date: day(new Date()),
        supplier_note: '',
        internal_note: '',
        source: 'manual',
    };
    @tracked lines = [];
    @tracked charges = [];
    @tracked places = null;
    @tracked suggestions = null;
    @tracked checked = null;
    @tracked isStale = false;
    /** The fields somebody typed in, which a supplier’s terms leave alone. */
    touched = new Set();
    saved = null;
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
                      title: this.intl.t('pallet.ui.purchasing.leave-without-saving'),
                      body: this.intl.t('pallet.ui.purchasing.what-you-changed-on-this-order'),
                      accept: this.intl.t('pallet.ui.purchasing.leave'),
                      cancel: this.intl.t('pallet.ui.purchasing.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    /** `/` goes to the box that adds a product, unless something is being typed or another flow is on top. */
    onKey = (event) => {
        const { target } = event;
        if (event.key === '/' && !target.closest?.('input,textarea,select,[contenteditable]') && this.flow.entries[this.flow.entries.length - 1]?.component === 'purchase-order/create') {
            event.preventDefault();
            document.querySelector('.pk-po-add input')?.focus();
        }
    };

    /* ── Reading it in ──────────────────────────────────────────────────── */

    async start() {
        const { args } = this.args;
        const form = await this.read('form', () => this.api.get('purchase-orders/form', { order: args.order?.uuid }));
        if (!form || this.isDestroying) {
            return;
        }
        if (form.order) {
            await this.fill(form.order);
        } else {
            const warehouse = args.warehouse ?? (args.plan ? { uuid: args.plan.warehouse_uuid } : null);
            this.warehouse =
                form.warehouses.find((house) => house.uuid === warehouse?.uuid) ??
                form.warehouses.find((house) => house.is_default) ??
                (form.warehouses.length === 1 ? form.warehouses[0] : null);
            this.draft = { ...this.draft, buyer_uuid: form.buyers.some((person) => person.uuid === form.me) ? form.me : '', source: args.plan ? 'low_stock' : (args.source ?? 'manual') };
            const supplier = args.supplier?.uuid ?? args.plan?.supplier_uuid;
            if (supplier) {
                const [row] = (await this.api.get('purchase-orders/suppliers', { uuid: supplier }).catch(() => [])) ?? [];
                row && (await this.setSupplier(row));
            }
            if (args.plan) {
                this.draft = { ...this.draft, expected_at: args.plan.expected_at };
                this.lines = args.plan.lines.map((line) => this.lineOf(line));
                await this.refreshLines();
            } else if (args.product) {
                await this.addUuid(args.product.uuid, args.quantity);
            }
        }
        this.saved = this.shape;
        this.readPlaces();
        this.readSuggestions();
        this.check();
    }

    async fill(order) {
        this.order = order;
        this.warehouse = this.form.warehouses.find((house) => house.uuid === order.warehouse?.uuid) ?? order.warehouse;
        this.draft = {
            expected_at: order.expected_at ?? '',
            currency: order.currency || this.f.homeCurrency(),
            payment_terms: order.payment_terms ?? '',
            incoterms: order.incoterms ?? '',
            ship_via: order.ship_via ?? '',
            supplier_quote: order.supplier_quote ?? '',
            buyer_uuid: order.buyer?.uuid ?? '',
            contact: order.contact ?? null,
            receive_into_uuid: order.receive_into_uuid ?? '',
            order_date: order.ordered_at ?? day(new Date()),
            supplier_note: order.supplier_note ?? '',
            internal_note: order.internal_note ?? '',
            source: order.source,
        };
        Object.entries(this.draft).forEach(([key, value]) => value && this.touched.add(key));
        this.lines = order.lines.map((line) => this.lineOf(line));
        this.charges = order.charges.map((charge) => ({ key: ++counter, label: charge.label, typed: charge.amount ?? null }));
        if (order.supplier) {
            this.supplier = order.supplier;
            const [row] = (await this.api.get('purchase-orders/suppliers', { uuid: order.supplier.uuid }).catch(() => [])) ?? [];
            if (row && !this.isDestroying) {
                this.supplier = row;
            }
        }
    }

    lineOf(line) {
        return {
            ...line,
            key: ++counter,
            typed: line.unit_cost ?? null,
            quantity: line.quantity ?? '',
            discount: Number(line.discount) || 0,
            tax_name: line.tax_name ?? '',
            tax_rate: Number(line.tax_rate) || 0,
        };
    }

    /* ── Header ─────────────────────────────────────────────────────────── */

    get taxed() {
        const { tax_name: name, tax_rate: rate } = this.supplier?.terms ?? {};
        return { tax_name: name ?? '', tax_rate: Number(rate) || 0 };
    }

    get leadDays() {
        const fromLines = Math.max(0, ...this.lines.map((line) => Number(line.lead_days) || 0));
        return fromLines || Number(this.supplier?.lead_days) || 0;
    }

    get soonest() {
        return this.leadDays ? day(addDays(new Date(`${this.draft.order_date || day(new Date())}T00:00:00`), this.leadDays)) : null;
    }

    setSupplier = async (supplier) => {
        const { terms = {} } = supplier;
        this.supplier = supplier;
        this.error = null;
        const given = {
            currency: supplier.currency || this.f.homeCurrency(),
            payment_terms: supplier.payment_terms ?? '',
            incoterms: terms.incoterms ?? '',
            ship_via: terms.ship_via ?? '',
            contact: supplier.contacts[0] ?? null,
            expected_at: supplier.lead_days ? day(addDays(new Date(), Number(supplier.lead_days))) : this.draft.expected_at,
        };
        this.draft = { ...this.draft, ...Object.fromEntries(Object.entries(given).filter(([key]) => !this.touched.has(key) || key === 'contact')) };
        await this.refreshLines(true);
        this.readSuggestions();
        this.check();
    };

    newSupplier = (name) =>
        this.buying.dialog('new-supplier', { name }, { width: 520, label: this.intl.t('pallet.ui.purchasing.new-supplier'), onClose: (supplier) => supplier && this.setSupplier(supplier) });

    pickWarehouse = async (warehouse) => {
        this.warehouse = warehouse;
        this.draft = { ...this.draft, receive_into_uuid: '' };
        this.readPlaces();
        this.readSuggestions();
        await this.refreshLines();
        this.check();
    };

    readPlaces() {
        this.places = null;
        this.loadError = null;
        return this.warehouse && this.read('places', () => this.api.get('purchase-orders/receive-into', { warehouse: this.warehouse.uuid }));
    }

    edit = (key) => (value) => {
        this.touched.add(key);
        this.draft = { ...this.draft, [key]: value?.target ? value.target.value : value };
        this.error = null;
        if (key === 'currency') {
            this.check();
        }
    };

    /** A list to pick from that takes another answer as well. */
    pickText = (key) => (row) => this.edit(key)(row?.name ?? '');

    named = (name) => (name ? { name } : null);

    get termsPicks() {
        return [
            ...new Set(
                [
                    this.supplier?.payment_terms,
                    this.intl.t('pallet.ui.purchasing.due-on-receipt'),
                    'Net 15',
                    'Net 30',
                    'Net 45',
                    'Net 60',
                    this.intl.t('pallet.ui.purchasing.n-50-deposit'),
                    this.intl.t('pallet.ui.purchasing.prepaid'),
                ].filter(Boolean)
            ),
        ].map((name) => ({ name }));
    }

    get shipPicks() {
        return [
            ...new Set(
                [
                    this.supplier?.terms?.ship_via,
                    this.intl.t('pallet.ui.purchasing.supplier-truck'),
                    this.intl.t('pallet.ui.purchasing.our-truck'),
                    this.intl.t('pallet.ui.purchasing.courier'),
                    this.intl.t('pallet.ui.purchasing.road-freight'),
                    this.intl.t('pallet.ui.purchasing.sea-freight'),
                    this.intl.t('pallet.ui.purchasing.air-freight'),
                    this.intl.t('pallet.ui.purchasing.we-pick-it-up'),
                ].filter(Boolean)
            ),
        ].map((name) => ({ name }));
    }

    get incotermPicks() {
        const names = {
            EXW: this.intl.t('pallet.ui.purchasing.ex-works'),
            FCA: this.intl.t('pallet.ui.purchasing.free-carrier'),
            CPT: this.intl.t('pallet.ui.purchasing.carriage-paid-to'),
            CIP: this.intl.t('pallet.ui.purchasing.carriage-and-insurance-paid-to'),
            DAP: this.intl.t('pallet.ui.purchasing.delivered-at-place'),
            DPU: this.intl.t('pallet.ui.purchasing.delivered-at-place-unloaded'),
            DDP: this.intl.t('pallet.ui.purchasing.delivered-duty-paid'),
            FAS: this.intl.t('pallet.ui.purchasing.free-alongside-ship'),
            FOB: this.intl.t('pallet.ui.purchasing.free-on-board'),
            CFR: this.intl.t('pallet.ui.purchasing.cost-and-freight'),
            CIF: this.intl.t('pallet.ui.purchasing.cost-insurance-and-freight'),
        };
        return INCOTERMS.map((code) => ({ id: code, name: `${code} · ${names[code]}` }));
    }

    get incoterm() {
        const { incoterms: code } = this.draft;
        return this.incotermPicks.find((row) => row.id === code) ?? this.named(code);
    }

    get currencyPicks() {
        const all = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('currency') : [];
        const names = new Intl.DisplayNames(['en'], { type: 'currency' });
        return [...new Set([this.supplier?.currency, this.f.homeCurrency(), ...all].filter(Boolean))].map((code) => ({ id: code, name: code, meta: names.of(code) }));
    }

    get currency() {
        const { currency } = this.draft;
        return currency ? { id: currency, name: currency } : null;
    }

    metaOf = (row) => row.meta;

    get buyer() {
        return this.form.buyers.find((person) => person.uuid === this.draft.buyer_uuid) ?? this.order?.buyer ?? null;
    }

    get contacts() {
        return (this.supplier?.contacts ?? []).map((person) => ({ ...person, id: person.email ?? person.name, name: [person.name, person.email].filter(Boolean).join(' · '), person }));
    }

    get contact() {
        const { contact } = this.draft;
        return contact ? { id: contact.email ?? contact.name, name: [contact.name, contact.email].filter(Boolean).join(' · ') } : null;
    }

    pickIncoterm = (row) => this.edit('incoterms')(row?.id ?? '');
    pickBuyer = (row) => this.edit('buyer_uuid')(row?.uuid ?? '');
    pickPlace = (row) => this.edit('receive_into_uuid')(row?.uuid ?? '');
    pickContact = (row) => this.edit('contact')(row?.person ?? null);

    get placePicks() {
        return (this.places?.locations ?? []).map((place) => ({ ...place, meta: place.zone }));
    }

    get place() {
        const uuid = this.draft.receive_into_uuid || this.places?.default;
        const place = this.placePicks.find((one) => one.uuid === uuid);
        return place ? { ...place, name: place.zone ? `${place.name} · ${place.zone}` : place.name } : null;
    }

    get placeHint() {
        if (!this.warehouse) {
            return null;
        }
        if (this.places && !this.placePicks.length) {
            return this.intl.t('pallet.ui.purchasing.no-receiving-location-at-warehouse-goods', { warehouse: this.warehouse.name });
        }
        return this.place && this.place.uuid === this.places?.default ? this.intl.t('pallet.ui.purchasing.default-zone-at-warehouse', { warehouse: this.warehouse.name }) : null;
    }

    get expectedHint() {
        const { expected_at: at } = this.draft;
        const { leadDays, soonest } = this;
        if (!leadDays) {
            return { text: this.supplier ? this.intl.t('pallet.ui.purchasing.this-supplier-has-no-lead-time') : null };
        }
        return at && at < soonest
            ? { text: this.intl.t('pallet.ui.purchasing.sooner-than-the-days-day-lead', { days: leadDays, date: this.f.date(soonest) }), isWarn: true }
            : { text: this.intl.t('pallet.ui.purchasing.lead-time-days-days-from-the', { days: leadDays }) };
    }

    /* ── Lines ──────────────────────────────────────────────────────────── */

    /** Reads what is known of the products on the lines again, for another supplier or warehouse. */
    async refreshLines(isNewSupplier = false) {
        if (!this.lines.length) {
            return;
        }
        const rows = await this.api
            .get('purchase-orders/products', { supplier: this.supplier?.uuid, warehouse: this.warehouse?.uuid, uuids: this.lines.map((line) => line.product_uuid) })
            .catch(() => null);
        if (!rows || this.isDestroying) {
            return;
        }
        const known = new Map(rows.map((row) => [row.product_uuid, row]));
        this.lines = this.lines.map((line) => {
            const row = known.get(line.product_uuid);
            if (!row) {
                return line;
            }
            const facts = {
                minimum: row.minimum,
                last_cost: this.costOf(row),
                available: row.available,
                on_order: row.on_order,
                lead_days: row.lead_days,
                reorder_point: row.reorder_point,
                photo: row.photo,
            };
            return isNewSupplier
                ? {
                      ...line,
                      ...facts,
                      ...(line.isTaxed ? {} : this.taxed),
                      supplier_sku: row.supplier_sku,
                      typed: line.isPriced ? line.typed : row.is_listed ? (this.costOf(row) ?? null) : null,
                  }
                : { ...line, ...facts, supplier_sku: line.supplier_sku ?? row.supplier_sku };
        });
    }

    /** What a product last cost, when that was in the currency of this order. */
    costOf = (row) => (!row.currency || row.currency === this.draft.currency ? row.last_cost : null);

    async addUuid(uuid, quantity) {
        const [row] = (await this.api.get('purchase-orders/products', { supplier: this.supplier?.uuid, warehouse: this.warehouse?.uuid, uuids: [uuid] }).catch(() => [])) ?? [];
        row && this.add(row, quantity);
    }

    add = (row, quantity) => {
        const had = this.lines.find((line) => line.product_uuid === row.product_uuid);
        if (had) {
            this.change(had, { quantity: (Number(had.quantity) || 0) + (Number(quantity) || Number(row.minimum) || 1) });
            return;
        }
        const line = this.lineOf({ ...row, ...this.taxed, quantity: Number(quantity) || Number(row.minimum) || 1, last_cost: this.costOf(row), unit_cost: this.costOf(row), uuid: null });
        this.lines = [...this.lines, line];
        this.error = null;
        this.check();
    };

    addFound = (row) => this.add(row);

    change(line, patch) {
        this.lines = this.lines.map((one) => (one.key === line.key ? { ...one, ...patch } : one));
        this.error = null;
        this.check();
    }

    setQuantity = (line, event) => this.change(line, { quantity: event.target.value === '' ? '' : Math.max(0, parseInt(event.target.value, 10) || 0) });
    /** `typed` is the unit cost as `<PkMoney>` reports it: the stored amount, or null while the field is empty. */
    setCost = (line, amount) => this.change(line, { typed: amount, isPriced: true });
    setDiscount = (line, event) => this.change(line, { discount: event.target.value === '' ? '' : Math.min(100, Math.max(0, Number(event.target.value) || 0)) });
    setTax = (line, event) => {
        const tax = this.taxPicks.find((one) => one.name === event.target.value);
        this.change(line, { tax_name: tax?.name ?? '', tax_rate: tax?.rate ?? 0, isTaxed: true });
    };

    drop = (line) => {
        this.lines = this.lines.filter((one) => one.key !== line.key);
        this.check();
    };

    roundUp = (line) => this.change(line, { quantity: line.minimum });
    roundAllUp = () => this.low.forEach((line) => this.roundUp(line));

    get taxPicks() {
        const list = [...(this.form?.taxes ?? []), { name: this.taxed.tax_name, rate: this.taxed.tax_rate }, ...this.lines.map((line) => ({ name: line.tax_name, rate: line.tax_rate }))];
        return list.filter((tax, index) => tax.name && list.findIndex((one) => one.name === tax.name) === index);
    }

    /** The lines as the server takes them. */
    get sent() {
        return this.lines.map((line) => ({
            uuid: line.uuid ?? null,
            product_uuid: line.product_uuid,
            variant_uuid: line.variant_uuid ?? null,
            supplier_sku: line.supplier_sku ?? null,
            quantity: Number(line.quantity) || 0,
            unit_cost: line.typed ?? null,
            discount: Number(line.discount) || 0,
            tax_name: line.tax_name || null,
            tax_rate: line.tax_rate || 0,
        }));
    }

    get rows() {
        const { sent } = this;
        return this.lines.map((line, index) => ({
            ...line,
            line,
            isLow: Boolean(line.minimum) && Number(line.quantity) > 0 && Number(line.quantity) < Number(line.minimum),
            noQuantity: this.hasTried && !(Number(line.quantity) > 0),
            noCost: this.hasTried && sent[index].unit_cost === null,
            total: netOf(sent[index]),
        }));
    }

    @tracked hasTried = false;

    get firstLow() {
        return this.low[0];
    }

    get low() {
        return this.rows.filter((row) => row.isLow).map((row) => row.line);
    }

    /* ── Reorder suggestion ─────────────────────────────────────────────── */

    readSuggestions() {
        if (!this.supplier || !this.warehouse || this.order) {
            this.suggestions = null;
            return;
        }
        this.loadError = null;
        this.read('suggestions', async () => {
            const { lines } = await this.api.get('purchase-orders/reorder', { warehouse: this.warehouse.uuid, supplier: this.supplier.uuid });
            return lines.filter((line) => !line.is_kit && line.suggested > 0);
        });
    }

    get offered() {
        const taken = new Set(this.lines.map((line) => line.product_uuid));
        return (this.suggestions ?? []).map((row) => ({ ...row, isAdded: taken.has(row.product.product_uuid) }));
    }

    get canAddAll() {
        return this.offered.some((row) => !row.isAdded);
    }

    takeSuggestion = async (row) => {
        this.draft = { ...this.draft, source: 'low_stock' };
        await this.addUuid(row.product.product_uuid, row.suggested);
    };

    takeAll = async () => {
        for (const row of this.offered.filter((one) => !one.isAdded)) {
            await this.takeSuggestion(row);
        }
    };

    /* ── Totals, charges and what stands out ────────────────────────────── */

    get totals() {
        return totalsOf(
            this.sent,
            this.charges.map((charge) => ({ label: charge.label, amount: charge.typed ?? 0 }))
        );
    }

    money = (amount) => this.f.money(amount, this.draft.currency);

    addCharge = () => {
        this.charges = [...this.charges, { key: ++counter, label: this.charges.length ? '' : this.intl.t('pallet.ui.purchasing.freight'), typed: null }];
    };

    setChargeAmount = (charge, amount) => {
        this.charges = this.charges.map((one) => (one.key === charge.key ? { ...one, typed: amount } : one));
        this.check();
    };

    setCharge = (charge, key, event) => {
        const { value } = event.target;
        this.charges = this.charges.map((one) => (one.key === charge.key ? { ...one, [key]: value } : one));
        this.check();
    };

    dropCharge = (charge) => {
        this.charges = this.charges.filter((one) => one.key !== charge.key);
        this.check();
    };

    get steps() {
        return this.checked?.steps ?? [];
    }

    get warnings() {
        return [
            ...this.low.map((line) =>
                this.intl.t('pallet.ui.purchasing.name-quantity-is-below-the-moq', { name: line.name, quantity: this.f.num(line.quantity), minimum: this.f.num(line.minimum) })
            ),
            ...(this.expectedHint.isWarn ? [this.expectedHint.text] : []),
        ];
    }

    get warningText() {
        return this.warnings.join('\n');
    }

    /** What has to be there before it can go on. */
    get problems() {
        const { sent } = this;
        return [
            !this.supplier && this.intl.t('pallet.ui.purchasing.pick-a-supplier'),
            this.supplier?.is_on_hold && this.intl.t('pallet.ui.purchasing.name-is-on-hold', { name: this.supplier.name }),
            !this.warehouse && this.intl.t('pallet.ui.purchasing.say-which-warehouse-it-ships-to'),
            !this.draft.expected_at && this.intl.t('pallet.ui.purchasing.say-when-it-is-expected'),
            !this.lines.length && this.intl.t('pallet.ui.purchasing.add-at-least-one-line'),
            sent.some((line) => !line.quantity) && this.intl.t('pallet.ui.purchasing.every-line-needs-a-quantity'),
            sent.some((line) => line.unit_cost === null) && this.intl.t('pallet.ui.purchasing.every-line-needs-a-unit-cost'),
        ].filter(Boolean);
    }

    get approvalText() {
        const { steps } = this;
        if (!this.lines.length || !this.checked) {
            return null;
        }
        return steps.length
            ? `${this.buying.ruleReason(steps[0].rule)} · ${this.intl.t('pallet.ui.purchasing.has-to-be-approved')}`
            : this.intl.t('pallet.ui.purchasing.no-rule-asks-for-approval');
    }

    check() {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => {
            if (!this.isDestroying && this.lines.length) {
                this.loadError = null;
                this.read('checked', () =>
                    this.api.post('purchase-orders/check', {
                        uuid: this.order?.uuid ?? null,
                        supplier_uuid: this.supplier?.uuid,
                        warehouse_uuid: this.warehouse?.uuid,
                        currency: this.draft.currency,
                        lines: this.sent,
                        charges: this.totals.charges,
                    })
                );
            }
        }, 250);
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get payload() {
        const { draft } = this;
        return {
            ...draft,
            supplier_uuid: this.supplier?.uuid ?? null,
            warehouse_uuid: this.warehouse?.uuid ?? null,
            expected_at: draft.expected_at || null,
            receive_into_uuid: draft.receive_into_uuid || null,
            buyer_uuid: draft.buyer_uuid || null,
            charges: this.totals.charges,
            lines: this.sent,
        };
    }

    get shape() {
        return JSON.stringify(this.payload);
    }

    get isDirty() {
        return this.saved !== null && this.shape !== this.saved;
    }

    get canSave() {
        return Boolean(this.supplier || this.lines.length);
    }

    store = () =>
        this.act('save', async () => {
            const order = { ...this.payload, read_at: this.order?.read_at };
            try {
                return this.order ? await this.api.put(`purchase-orders/${this.order.uuid}/draft`, { order }) : await this.api.post('purchase-orders/draft', { order });
            } catch (error) {
                this.isStale = Boolean(error?.payload?.is_stale ?? error?.is_stale ?? error?.status === 409);
                throw error;
            }
        });

    save = async () => {
        const answer = await this.store();
        if (answer) {
            this.saved = this.shape;
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(
                answer.status === 'draft' && this.order?.status === 'approved'
                    ? this.intl.t('pallet.ui.purchasing.number-saved-its-total-went-up', { number: answer.number })
                    : this.intl.t('pallet.ui.purchasing.number-saved', { number: answer.number })
            );
            this.args.close(answer);
            this.buying.open(answer);
        }
    };

    submit = async () => {
        this.hasTried = true;
        if (this.problems.length) {
            this.error = `${this.problems.join('. ')}.`;
            return;
        }
        const { warnings, totals } = this;
        const answer = await this.store();
        if (!answer) {
            return;
        }
        const order = { ...this.order, ...answer, currency: this.draft.currency, totals, supplier: this.supplier, warehouse: this.warehouse, warnings };
        this.saved = this.shape;
        this.api.changed('purchase-orders', 'stock');
        // only an approved order is still approved after a save, and then nobody has to be asked again
        if (answer.status === 'approved') {
            this.done(answer, true);
            return;
        }
        this.order = order;
        await this.refreshKept();
        this.buying.submit(order, { onClose: (result) => result && this.done(result, result.status === 'approved') });
    };

    done(answer, isReady) {
        this.args.close(answer);
        this.buying.open(answer);
        isReady && this.buying.send(answer);
    }

    /** After a save that stays here: the lines get the ids they were saved under, so the next save changes them. */
    async refreshKept() {
        const order = await this.api.get(`purchase-orders/${this.order.uuid}/document`).catch(() => null);
        if (order && !this.isDestroying) {
            await this.fill(order);
            this.saved = this.shape;
        }
    }

    /** Somebody else saved it meanwhile: take theirs, and lose what was typed here. */
    reload = async () => {
        this.isStale = false;
        this.error = null;
        await this.refreshKept();
    };

    get title() {
        return this.order?.number ? this.intl.t('pallet.ui.purchasing.edit-number', { number: this.order.number }) : this.intl.t('pallet.ui.purchasing.new-purchase-order');
    }

    get sub() {
        return this.supplier || this.warehouse
            ? `${this.supplier?.name ?? this.intl.t('pallet.ui.purchasing.no-supplier')} → ${this.warehouse?.name ?? this.intl.t('pallet.ui.purchasing.no-warehouse')}`
            : this.intl.t('pallet.ui.purchasing.number-is-given-on-save');
    }

    get submitText() {
        return !this.checked || this.steps.length ? this.intl.t('pallet.ui.purchasing.submit-for-approval') : this.intl.t('pallet.ui.purchasing.approve-and-send');
    }
}
