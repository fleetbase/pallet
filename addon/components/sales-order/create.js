import { tracked } from '@glimmer/tracking';
import SellingForm, { keyOf } from '../../utils/selling-form';

/**
 * Writes a sales order, new or a draft. `@args`: `order` to go on with a draft, or what a new one starts with:
 * `customer`, `warehouse`, `product` and `quantity`.
 */
export default class SalesOrderCreateComponent extends SellingForm {
    flowName = 'sales-order/create';

    /** The line whose short card is open. */
    @tracked shortOf = null;

    get title() {
        return this.order?.number ? this.intl.t('pallet.ui.selling.edit-number', { number: this.order.number }) : this.intl.t('pallet.ui.selling.new-sales-order');
    }

    get sub() {
        return this.order?.number ? `${this.order.number} · ${this.currency}` : `${this.intl.t('pallet.ui.selling.number-assigned-on-create')} · ${this.currency}`;
    }

    /* ── Lines ──────────────────────────────────────────────────────────── */

    get rows() {
        const { sent } = this;
        return this.lines.map((line, index) => {
            const have = this.haveOf(line);
            const asked = Number(line.quantity) || 0;
            const short = line.plan?.original ? 0 : Math.max(0, asked - have.free);
            const [first, ...others] = have.elsewhere;
            const [next] = have.incoming;
            const noPrice = sent[index].unit_price === null;
            return {
                ...line,
                line,
                at: index + 1,
                have,
                asked,
                short,
                can: Math.min(asked, have.free),
                tone: short ? (have.free ? 'pk-warn' : 'pk-crit') : 'pk-ok',
                says: !this.warehouse
                    ? this.intl.t('pallet.ui.selling.pick-a-warehouse')
                    : !have.free
                      ? this.intl.t('pallet.ui.selling.none-free')
                      : short
                        ? this.intl.t('pallet.ui.selling.free-free-short-short', { free: this.f.num(have.free), short: this.f.num(short) })
                        : this.intl.t('pallet.ui.selling.free-free', { free: this.f.num(have.free) }),
                elsewhere: first
                    ? `${first.name} ${this.f.num(first.free)}`
                    : next
                      ? this.intl.t('pallet.ui.selling.in-units-date', { units: this.f.num(next.units), date: this.f.date(next.expected, this.intl.t('pallet.ui.selling.no-date')) })
                      : '—',
                elsewhereTitle: [first, ...others]
                    .filter(Boolean)
                    .map((one) => `${one.name} ${this.f.num(one.free)}`)
                    .join('\n'),
                rest: this.restOf(line, short),
                noPrice,
                noQuantity: this.hasTried && !asked,
                tint: noPrice ? 'pk-badrow' : short && !line.plan ? 'pk-warnrow' : '',
                total: noPrice ? null : this.netOf(sent[index]),
            };
        });
    }

    /** Where the short units come from, once somebody chose. */
    restOf({ plan }, short) {
        if (plan?.original) {
            return this.intl.t('pallet.ui.selling.instead-of-name-2', { name: plan.original.name });
        }
        if (!plan || !short) {
            return null;
        }
        const units = this.f.num(short);
        return {
            partial: this.intl.t('pallet.ui.selling.units-backordered', { units }),
            transfer: this.intl.t('pallet.ui.selling.units-from-name', { units, name: plan.name }),
            second: this.intl.t('pallet.ui.selling.units-from-name', { units, name: plan.name }),
        }[plan.kind];
    }

    /** What the short card decided: where the rest of a line comes from, another product for it, or fewer units. */
    decideShort = (line, choice) => {
        if (choice.kind === 'quantity') {
            this.change(line, { quantity: choice.units, plan: undefined });
        } else if (choice.kind === 'substitute') {
            const { row, units } = choice;
            const original = {
                product_uuid: line.product_uuid,
                variant_uuid: line.variant_uuid ?? null,
                name: line.name,
                sku: line.sku,
                units,
                unit_price: this.sent.find((_, index) => this.lines[index].key === line.key).unit_price,
            };
            const left = (Number(line.quantity) || 0) - units;
            const other = this.lineOf({
                ...row,
                uuid: null,
                unit_price: original.unit_price,
                quantity: units,
                discount: line.discount,
                tax_name: line.tax_name,
                tax_rate: line.tax_rate,
                plan: { kind: 'substitute', original },
            });
            other.isPriced = true;
            this.lines = this.lines.flatMap((one) => (one.key !== line.key ? [one] : [...(left > 0 ? [{ ...one, quantity: left, plan: undefined }] : []), other]));
            this.check();
        } else {
            this.change(line, { plan: choice });
        }
    };

    /* ── What stands in the way ─────────────────────────────────────────── */

    /** What has to be there before it can be placed. The first group shows once somebody tried, the second always. */
    get missing() {
        const { sent } = this;
        return [
            !this.customer && this.intl.t('pallet.ui.selling.pick-a-customer'),
            !this.draft.ship_to && this.draft.delivery_method !== 'pickup' && this.intl.t('pallet.ui.selling.say-where-it-ships-to'),
            !this.warehouse && this.intl.t('pallet.ui.selling.say-which-warehouse-it-ships-from'),
            !this.lines.length && this.intl.t('pallet.ui.selling.add-at-least-one-line'),
            sent.some((line) => !line.quantity) && this.intl.t('pallet.ui.selling.every-line-needs-a-quantity'),
        ].filter(Boolean);
    }

    get issues() {
        const list = this.draft.price_list;
        const unpriced = this.rows
            .filter((row) => row.noPrice)
            .map((row) => ({
                kind: this.intl.t('pallet.ui.selling.unit-price'),
                text: list ? this.intl.t('pallet.ui.selling.name-has-no-price-on-the', { name: row.name, list }) : this.intl.t('pallet.ui.selling.name-has-no-price', { name: row.name }),
            }));
        const credit = this.overCredit && {
            kind: this.intl.t('pallet.ui.selling.credit-limit-2'),
            text: this.intl.t('pallet.ui.selling.this-order-takes-name-over-over', {
                name: this.customer?.name,
                over: this.money(this.overCredit),
                limit: this.money(this.credit.limit),
            }),
        };
        return [...unpriced, ...(credit ? [credit] : []), ...(this.hasTried ? this.missing.map((text) => ({ kind: this.intl.t('pallet.ui.selling.missing'), text })) : [])];
    }

    get issueText() {
        return this.issues.map((issue) => issue.text).join(' ');
    }

    get issueKinds() {
        return [...new Set(this.issues.map((issue) => issue.kind))].join(', ');
    }

    get now() {
        const can = this.rows.reduce((sum, row) => sum + row.can, 0);
        const { units } = this.totals;
        if (!units || !this.warehouse) {
            return null;
        }
        return can >= units
            ? this.intl.t('pallet.ui.selling.all-can-can-be-allocated-now', { can: this.f.num(can) })
            : this.intl.t('pallet.ui.selling.can-can-be-allocated-now-rest', { can: this.f.num(can), rest: this.f.num(units - can) });
    }

    /* ── Templates ──────────────────────────────────────────────────────── */

    useTemplate = async ({ data }) => {
        const [customer] = data.customer_uuid ? ((await this.api.get('sales-orders/customers', { uuid: data.customer_uuid }).catch(() => [])) ?? []) : [];
        this.customer = customer ?? this.customer;
        this.warehouse = this.form.warehouses.find((house) => house.uuid === data.warehouse_uuid) ?? this.warehouse;
        const kept = Object.fromEntries(Object.entries(data).filter(([key, value]) => key in this.draft && value !== null && value !== undefined));
        this.draft = { ...this.draft, ...kept, shipping: data.shipping ? String(data.shipping / 100) : this.draft.shipping };
        const rows = await this.findProducts([...new Set((data.lines ?? []).map((line) => line.product_uuid))]);
        const known = new Map(rows.map((row) => [keyOf(row), row]));
        this.lines = (data.lines ?? [])
            .filter((line) => known.has(keyOf(line)))
            .map((line) => this.lineOf({ ...known.get(keyOf(line)), ...line, unit_price: line.unit_price ?? known.get(keyOf(line)).unit_price, uuid: null }));
        this.check();
    };

    saveTemplate = () =>
        this.selling.dialog(
            'save-as-template',
            { data: this.payload },
            {
                width: 440,
                label: this.intl.t('pallet.ui.selling.save-as-a-template'),
                onClose: (template) => {
                    if (template?.uuid) {
                        this.form = { ...this.form, templates: [...this.form.templates.filter((one) => one.uuid !== template.uuid), template] };
                        this.flow.toast(this.intl.t('pallet.ui.selling.template-name-saved', { name: template.name }));
                    }
                },
            }
        );

    dropTemplate = async (template, event) => {
        event.stopPropagation();
        if (await this.act('template', () => this.api.delete(`sales-orders/templates/${template.uuid}`))) {
            this.form = { ...this.form, templates: this.form.templates.filter((one) => one.uuid !== template.uuid) };
        }
    };

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get channelPicks() {
        return [...new Set(['manual', this.draft.channel])].map((id) => ({ id, name: id === 'manual' ? this.intl.t('pallet.ui.selling.manual') : (this.order?.channel.label ?? id) }));
    }

    get channel() {
        return this.channelPicks.find((row) => row.id === this.draft.channel);
    }

    get canSave() {
        return Boolean(this.customer || this.lines.length);
    }

    finish(answer, text) {
        this.saved = this.shape;
        this.selling.changed();
        this.flow.toast({ text, action: answer.allocated ? this.selling.viewHolds(answer) : undefined });
        this.args.close(answer);
        this.selling.open(answer);
    }

    save = async () => {
        if (this.busy || !this.canSave) {
            return;
        }
        const answer = await this.store();
        answer && this.finish(answer, this.intl.t('pallet.ui.selling.number-saved-as-a-draft', { number: answer.number }));
    };

    place = async () => {
        this.hasTried = true;
        if (this.issues.length) {
            this.error = null;
            return;
        }
        const allocate = this.form.can_allocate;
        this.selling.dialog(
            'review',
            { order: this.payload, uuid: this.order?.uuid ?? null, allocate, customer: this.customer.name, currency: this.currency },
            {
                width: 600,
                label: this.intl.t('pallet.ui.selling.create-and-allocate'),
                onClose: async (choice) => {
                    if (!choice?.isSure) {
                        return;
                    }
                    const answer = await this.store({ place: true, allocate, tell: choice.tell });
                    if (answer) {
                        const { held, short } = answer.allocated ?? {};
                        this.finish(
                            answer,
                            !allocate
                                ? this.intl.t('pallet.ui.selling.number-created', { number: answer.number })
                                : short
                                  ? this.intl.t('pallet.ui.selling.number-created-held-held-short-short', { number: answer.number, held: this.f.num(held), short: this.f.num(short) })
                                  : this.intl.t('pallet.ui.selling.number-created-held-held', { number: answer.number, held: this.f.num(held) })
                        );
                        answer.told === null && choice.tell && this.flow.toast({ text: this.intl.t('pallet.ui.selling.the-confirmation-email-did-not-go'), tone: 'crit' });
                    }
                },
            }
        );
    };

    /** Over the limit: saved as a draft, and whoever may approve is asked; somebody who may agrees at once. */
    askCredit = async () => {
        const isMine = this.form.can_approve;
        this.selling.dialog(
            'credit',
            { credit: this.credit, customer: this.customer.name, isMine },
            {
                width: 480,
                label: this.intl.t('pallet.ui.selling.credit-limit'),
                onClose: async (choice) => {
                    if (!choice?.isSure) {
                        return;
                    }
                    const answer = await this.store();
                    if (!answer) {
                        return;
                    }
                    this.order = { ...this.order, ...answer };
                    const asked = await this.act('credit', async () => {
                        await this.api.post(`sales-orders/${answer.uuid}/credit`, { why: choice.why });
                        return isMine ? this.api.post(`sales-orders/${answer.uuid}/approval`, { answer: 'approve' }) : true;
                    });
                    const problem = this.error;
                    await this.readAgain(answer.uuid);
                    this.error = problem;
                    this.selling.changed();
                    asked &&
                        this.flow.toast(isMine ? this.intl.t('pallet.ui.selling.approved-the-order-can-be-created') : this.intl.t('pallet.ui.selling.asked-the-draft-waits-until-somebody'));
                },
            }
        );
    };

    get isWaiting() {
        return this.order?.credit_state === 'waiting';
    }
}
