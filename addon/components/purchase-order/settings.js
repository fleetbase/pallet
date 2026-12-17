import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';
import Purchasing from '../../utils/purchasing';

const PAGES = ['approvals', 'numbering', 'paper'];

/** How purchase orders are approved, numbered and sent. Kept with Pallet’s settings. `@controller` holds the open page. */
export default class PurchaseOrderSettingsComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked body = null;
    @tracked rules = [];
    @tracked draft = null;
    @tracked taxes = [];
    @tracked rates = [];
    saved = null;

    constructor() {
        super(...arguments);
        this.load();
        document.addEventListener('keydown', this.onKey);
        registerDestructor(this, () => document.removeEventListener('keydown', this.onKey));
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get('purchase-orders/settings'));
        body && !this.isDestroying && this.fill(body);
    };

    fill(body) {
        const { approval, pdf, email, taxes } = body.settings;
        this.rules = body.rules.map((rule, index) => ({ ...rule, id: rule.id ?? `rule-${index}` }));
        this.taxes = (taxes ?? []).map((tax, key) => ({ ...tax, key }));
        this.rates = (approval.rates ?? []).map((rate, key) => ({ ...rate, key }));
        this.draft = {
            again_over: approval.again_over ?? 5,
            expires_days: approval.expires_days ?? 14,
            by_email: Boolean(approval.by_email),
            notify_console: body.notify?.console !== false,
            notify_email: Boolean(body.notify?.email),
            number: body.number,
            company_name: pdf.company_name ?? '',
            address: pdf.address ?? '',
            tax_number: pdf.tax_number ?? '',
            footer: pdf.footer ?? '',
            show_logo: pdf.show_logo !== false,
            reply_to: email.reply_to ?? '',
            subject: email.subject ?? '',
            message: email.message ?? '',
            cc_buyer: email.cc_buyer !== false,
            ask_confirm: email.ask_confirm !== false,
        };
        this.saved = this.parts;
    }

    /** Everything that can change, each part as text, so the foot can count what did. */
    get parts() {
        const list = (rows) => JSON.stringify(rows.map(({ key, ...row }) => row)); // eslint-disable-line no-unused-vars
        return {
            ...Object.fromEntries(Object.entries(this.draft).map(([key, value]) => [key, String(value)])),
            rules: JSON.stringify(this.rules),
            taxes: list(this.taxes),
            rates: list(this.rates),
        };
    }

    get changed() {
        const { saved } = this;
        return saved ? Object.fromEntries(Object.entries(this.parts).map(([key, value]) => [key, value !== saved[key]])) : {};
    }

    get changeCount() {
        return Object.values(this.changed).filter(Boolean).length;
    }

    get canEdit() {
        return Boolean(this.body?.can_edit);
    }

    get page() {
        const { page } = this.args.controller ?? {};
        return PAGES.includes(page) ? page : 'approvals';
    }

    go = (page) => {
        this.args.controller.page = page;
    };

    get home() {
        return this.f.homeCurrency();
    }

    get symbol() {
        return this.f.symbol();
    }

    /* ── Approvals ──────────────────────────────────────────────────────── */

    nameIn(list, uuid) {
        return this.body[list].find((row) => row.uuid === uuid)?.name ?? '—';
    }

    get rows() {
        return this.rules.map((rule) => {
            const { approval, kind } = rule;
            const only = [rule.supplier_uuid && this.nameIn('suppliers', rule.supplier_uuid), rule.category_uuid && this.nameIn('categories', rule.category_uuid)].filter(Boolean);
            return {
                ...rule,
                rule,
                name: [this.buying.ruleName(kind === 'first' ? 'first' : `total:${rule.from ?? ''}:${rule.to ?? ''}`), ...only].join(' · '),
                house: rule.warehouse_uuid ? this.nameIn('warehouses', rule.warehouse_uuid) : this.intl.t('pallet.ui.purchasing.any'),
                answer: approval ? this.intl.t('pallet.ui.purchasing.waits-for-approval') : this.intl.t('pallet.ui.purchasing.approved-when-submitted'),
            };
        });
    }

    editRule = (rule) =>
        this.buying.dialog(
            'rule',
            { rule, body: this.body },
            {
                width: 520,
                label: rule ? this.intl.t('pallet.ui.purchasing.edit-rule') : this.intl.t('pallet.ui.purchasing.add-rule'),
                onClose: (answer) => {
                    if (answer) {
                        this.rules = rule ? this.rules.map((one) => (one.id === rule.id ? answer : one)) : [...this.rules, answer];
                    }
                },
            }
        );

    dropRule = (rule) => {
        this.rules = this.rules.filter((one) => one.id !== rule.id);
    };

    test = () => this.buying.dialog('test-total', { rules: this.rules, body: this.body }, { width: 520, label: this.intl.t('pallet.ui.purchasing.test-a-total') });

    /** Totals no rule covers: then nobody is asked, which may not be what was meant. */
    get hole() {
        const bands = this.rules.filter((rule) => rule.kind !== 'first' && !rule.warehouse_uuid && !rule.supplier_uuid && !rule.category_uuid).sort((a, b) => (a.from ?? 0) - (b.from ?? 0));
        let at = 0;
        for (const { from, to } of bands) {
            if ((from ?? 0) > at) {
                break;
            }
            if (to === null || to === undefined) {
                return null;
            }
            at = Math.max(at, to);
        }
        return this.intl.t('pallet.ui.purchasing.totals-over-amount-are-covered-by', { amount: this.buying.round(at) });
    }

    flip = (key) => this.put('draft', key, !this.draft[key]);

    get approvers() {
        return this.body.approvers.map((person) => person.name).join(', ') || this.intl.t('pallet.ui.purchasing.nobody-yet-so-an-order-over');
    }

    openIam = () => this.hostRouter.transitionTo('console.iam.roles');

    setRow = (list, row, key, event) => {
        const { value } = event.target;
        this[list] = this[list].map((one) => (one.key === row.key ? { ...one, [key]: value } : one));
        this.error = null;
    };

    addRow = (list) => {
        const key = Math.max(-1, ...this[list].map((row) => row.key)) + 1;
        this[list] = [...this[list], list === 'taxes' ? { name: '', rate: '', key } : { currency: '', rate: '', key }];
    };

    dropRow = (list, row) => {
        this[list] = this[list].filter((one) => one.key !== row.key);
    };

    /* ── Numbering ──────────────────────────────────────────────────────── */

    /** The next number as the pattern in the field would make it; a pattern that was not changed shows the server’s own. */
    get example() {
        const { number } = this.draft;
        if (number === this.body.number) {
            return this.body.next_number;
        }
        const now = new Date();
        const two = (value) => String(value).padStart(2, '0');
        return number
            .replace('{yyyy}', now.getFullYear())
            .replace('{yy}', two(now.getFullYear() % 100))
            .replace('{mm}', two(now.getMonth() + 1))
            .replace('{dd}', two(now.getDate()))
            .replace(/\{seq(?::(\d+))?\}/, (_, width) => '1'.padStart(Number(width) || 1, '0'));
    }

    get hasSequence() {
        return /\{seq(:\d+)?\}/.test(this.draft.number);
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    discard = () => {
        this.error = null;
        this.fill(this.body);
    };

    onKey = (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 's' && this.changeCount && this.canEdit && !this.flow.entries.length) {
            event.preventDefault();
            this.save();
        }
    };

    save = async (event) => {
        event?.preventDefault();
        const { draft } = this;
        const text = (value) => value.trim() || null;
        const saved = await this.act('save', () =>
            this.api.put('settings', {
                settings: {
                    numbers: { purchase_order: draft.number.trim() },
                    notifications: { purchase_approval: { ...this.body.notify, console: draft.notify_console, email: draft.notify_email } },
                    purchasing: {
                        approval: {
                            rules: this.rules,
                            again_over: Number(draft.again_over) || 0,
                            expires_days: Number(draft.expires_days) || 0,
                            by_email: draft.by_email,
                            rates: this.rates.map(({ currency, rate }) => ({ currency, rate })),
                        },
                        taxes: this.taxes.map(({ name, rate }) => ({ name, rate })),
                        pdf: {
                            company_name: text(draft.company_name),
                            address: text(draft.address),
                            tax_number: text(draft.tax_number),
                            footer: text(draft.footer),
                            show_logo: draft.show_logo,
                        },
                        email: { reply_to: text(draft.reply_to), subject: text(draft.subject), message: text(draft.message), cc_buyer: draft.cc_buyer, ask_confirm: draft.ask_confirm },
                    },
                },
            })
        );
        if (saved) {
            await this.load();
            this.api.changed('settings');
            this.flow.toast(this.intl.t('pallet.ui.purchasing.purchasing-settings-saved'));
        }
    };

    back = () => this.openRoute('orders.purchase-orders.index');
}
