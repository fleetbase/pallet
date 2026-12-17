import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/**
 * Orders what runs low: pick the lines, then look over one draft per supplier and warehouse before any is made.
 * `@args`: `warehouse` and `supplier` to start with, both optional. Closes with the orders made.
 */
export default class PurchaseOrderReorderComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked body = null;
    @tracked warehouse = this.args.args.warehouse?.uuid ?? '';
    /** What somebody changed on a line, by its key: `quantity`, `isOff`, `isOn`, `supplier`, `warehouse`. */
    @tracked edits = {};
    @tracked plan = null;
    @tracked isSubmitting = false;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'products'], () => !this.plan && this.load());
    }

    load = () => {
        this.loadError = null;
        return this.read('body', () => this.api.get('purchase-orders/reorder', { warehouse: this.warehouse, supplier: this.args.args.supplier?.uuid }));
    };

    pickWarehouse = (event) => {
        this.warehouse = event.target.value;
        this.body = null;
        this.load();
    };

    get warehouses() {
        return this.body?.warehouses ?? [];
    }

    get place() {
        return this.warehouses.find((house) => house.uuid === this.warehouse)?.name ?? this.intl.t('pallet.ui.purchasing.all-warehouses');
    }

    /* ── Lines ──────────────────────────────────────────────────────────── */

    get lines() {
        return (this.body?.lines ?? []).map((line) => {
            const edit = this.edits[line.key] ?? {};
            const supplier = edit.supplier ?? line.supplier;
            const warehouse = line.warehouse ?? edit.warehouse ?? null;
            const offer = line.others.find((one) => one.uuid === supplier?.uuid);
            const quantity = edit.quantity ?? line.suggested;
            const canOrder = !line.is_kit && Boolean(supplier) && Boolean(warehouse) && !supplier.is_on_hold;
            return {
                ...line,
                supplier,
                warehouse,
                needsWarehouse: !line.warehouse,
                quantity,
                canOrder,
                minimum: offer?.minimum ?? supplier?.minimum ?? null,
                leadDays: offer?.lead_days ?? supplier?.lead_days ?? null,
                cost: offer?.cost ?? line.cost,
                costCurrency: offer?.cost ? offer.currency : line.currency,
                isPicked: canOrder && Number(quantity) > 0 && (edit.isPicked ?? line.suggested > 0),
                isLow: Boolean(offer?.minimum ?? supplier?.minimum) && Number(quantity) > 0 && Number(quantity) < Number(offer?.minimum ?? supplier?.minimum),
                supplierWord: supplier?.is_on_hold
                    ? this.intl.t('pallet.ui.purchasing.on-hold')
                    : supplier?.is_preferred
                      ? this.intl.t('pallet.ui.purchasing.preferred')
                      : this.intl.t('pallet.ui.purchasing.chosen'),
            };
        });
    }

    get groups() {
        const groups = new Map();
        this.lines.forEach((line) => {
            const isNone = line.is_kit || !line.supplier;
            const key = isNone ? 'none' : `${line.supplier.uuid}:${line.warehouse?.uuid ?? ''}`;
            groups.has(key) ||
                groups.set(key, { key, isNone, supplier: line.supplier?.name, warehouse: line.warehouse?.name ?? this.intl.t('pallet.ui.purchasing.no-warehouse'), lines: [] });
            groups.get(key).lines.push(line);
        });
        return [...groups.values()]
            .sort((a, b) => Number(a.isNone) - Number(b.isNone))
            .map((group) => {
                const able = group.lines.filter((line) => line.canOrder);
                const picked = able.filter((line) => line.isPicked);
                return {
                    ...group,
                    canPick: able.length > 0,
                    isAll: able.length > 0 && picked.length === able.length,
                    isSome: picked.length > 0 && picked.length < able.length,
                    sub: group.isNone
                        ? this.intl.t('pallet.ui.purchasing.pick-one-to-include-these')
                        : [group.warehouse, this.intl.t('pallet.ui.purchasing.count-products', { count: group.lines.length }), this.worth(picked.length ? picked : group.lines)]
                              .filter(Boolean)
                              .join(' · '),
                };
            });
    }

    /** What lines cost together, one amount per currency. */
    worth(lines) {
        const sums = new Map();
        lines.filter((line) => line.cost).forEach((line) => sums.set(line.costCurrency, (sums.get(line.costCurrency) ?? 0) + Math.round(line.cost * (Number(line.quantity) || 0))));
        return [...sums].map(([currency, amount]) => this.f.money(amount, currency)).join(' + ');
    }

    get picked() {
        return this.lines.filter((line) => line.isPicked);
    }

    get isAll() {
        const able = this.lines.filter((line) => line.canOrder);
        return able.length > 0 && able.every((line) => line.isPicked);
    }

    get orderCount() {
        return new Set(this.picked.map((line) => `${line.supplier.uuid}:${line.warehouse.uuid}`)).size;
    }

    get pickedWorth() {
        return this.worth(this.picked);
    }

    get withoutSupplier() {
        return this.lines.filter((line) => !line.is_kit && !line.supplier);
    }

    edit(keys, patch) {
        this.edits = { ...this.edits, ...Object.fromEntries(keys.map((key) => [key, { ...this.edits[key], ...patch }])) };
        this.error = null;
    }

    flip = (line) => this.edit([line.key], { isPicked: !line.isPicked });
    flipGroup = (group) =>
        this.edit(
            group.lines.map((line) => line.key),
            { isPicked: !group.isAll }
        );
    flipAll = () =>
        this.edit(
            this.lines.map((line) => line.key),
            { isPicked: !this.isAll }
        );
    setQuantity = (line, event) => this.edit([line.key], { quantity: event.target.value === '' ? '' : Math.max(0, parseInt(event.target.value, 10) || 0) });
    setSupplier = (line, supplier) => this.edit([line.key], { supplier, isPicked: true });
    chooseSupplier = (line, event) =>
        this.setSupplier(
            line,
            line.others.find((one) => one.uuid === event.target.value)
        );
    setWarehouse = (line, event) => this.edit([line.key], { warehouse: this.warehouses.find((house) => house.uuid === event.target.value) ?? null });
    setIndeterminate = (element, [isSome]) => {
        element.indeterminate = isSome;
    };

    /* ── The drafts ─────────────────────────────────────────────────────── */

    get asked() {
        return this.picked.map((line) => ({
            product_uuid: line.product.product_uuid,
            warehouse_uuid: line.warehouse.uuid,
            supplier_uuid: line.supplier.uuid,
            quantity: Number(line.quantity),
        }));
    }

    review = async () => {
        const plan = await this.act('plan', () => this.api.post('purchase-orders/reorder/plan', { lines: this.asked }));
        if (plan) {
            this.plan = plan;
        }
    };

    back = () => {
        this.plan = null;
        this.error = null;
    };

    get cards() {
        return this.plan.map((card) => {
            const [first] = card.steps;
            return {
                ...card,
                money: (amount) => this.f.money(amount, card.currency),
                rows: card.lines.map((line) => ({ ...line, total: line.unit_cost === null ? null : Math.round(line.quantity * line.unit_cost) })),
                expected: card.lead_days ? `${this.f.date(card.expected_at)} · ${this.intl.t('pallet.ui.purchasing.days-d', { days: card.lead_days })}` : this.f.date(card.expected_at),
                approval: first
                    ? this.intl.t('pallet.ui.purchasing.reason-has-to-be-approved', { reason: this.buying.ruleReason(first.rule) })
                    : null,
                noCost: card.lines.some((line) => line.unit_cost === null),
            };
        });
    }

    get planLines() {
        return this.plan.reduce((sum, card) => sum + card.lines.length, 0);
    }

    get planTotal() {
        const sums = new Map();
        this.plan.forEach((card) => sums.set(card.currency, (sums.get(card.currency) ?? 0) + card.totals.total));
        const taxes = [...new Set(this.plan.flatMap((card) => card.totals.taxes.map((tax) => tax.name.replace(/\s*[\d.]+\s*%/, ''))))];
        const total = [...sums].map(([currency, amount]) => this.f.money(amount, currency)).join(' + ');
        return taxes.length ? this.intl.t('pallet.ui.purchasing.total-in-total-incl-tax', { total, tax: taxes.join(', ') }) : this.intl.t('pallet.ui.purchasing.total-in-total', { total });
    }

    get skipped() {
        const left = this.lines.filter((line) => !line.isPicked && (line.is_kit || !line.supplier));
        return left.map((line) => `${line.product.name} (${line.is_kit ? this.intl.t('pallet.ui.purchasing.kit') : this.intl.t('pallet.ui.purchasing.no-supplier-2')})`).join(', ');
    }

    flipSubmit = () => {
        this.isSubmitting = !this.isSubmitting;
    };

    openCard = (card) => {
        this.buying.sheet('create', { plan: card }, { label: this.intl.t('pallet.ui.purchasing.new-purchase-order'), onClose: (answer) => answer && this.args.close([answer]) });
    };

    create = async () => {
        const answer = await this.act('create', () => this.api.post('purchase-orders/bulk', { lines: this.asked, submit: this.isSubmitting }));
        if (!answer) {
            return;
        }
        const { orders } = answer;
        const drafts = orders.filter((order) => order.status === 'draft');
        this.api.changed('purchase-orders', 'stock');
        this.flow.toast(
            drafts.length
                ? {
                      text: this.intl.t('pallet.ui.purchasing.count-draft-purchase-orders-created-from', { count: drafts.length }),
                      action: {
                          label: drafts.length > 1 ? this.intl.t('pallet.ui.purchasing.submit-all-count', { count: drafts.length }) : this.intl.t('pallet.ui.purchasing.submit-it'),
                          fn: () => this.submitAll(drafts),
                      },
                  }
                : this.intl.t('pallet.ui.purchasing.count-purchase-orders-created-and-submitted', { count: orders.length })
        );
        this.args.close(orders);
        this.openRoute('orders.purchase-orders', { queryParams: { view: drafts.length ? 'drafts' : 'all', fresh: orders.map((order) => order.uuid).join(',') } });
    };

    submitAll = async (orders) => {
        try {
            await this.api.post('purchase-orders/submit', { ids: orders.map((order) => order.uuid) });
            this.flow.toast(this.intl.t('pallet.ui.purchasing.count-orders-submitted', { count: orders.length }));
            this.api.changed('purchase-orders', 'stock');
        } catch (error) {
            this.flow.toast({ text: this.api.message(error), tone: 'crit' });
        }
    };

    /* ── Nothing to order ───────────────────────────────────────────────── */

    get hasPoints() {
        return this.body.with_point > 0;
    }

    openStock = () => {
        this.args.close(null);
        this.openRoute('inventory.index');
    };

    openProducts = () => {
        this.args.close(null);
        this.openRoute('catalog.products.index');
    };
}
