import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';
import TransferWords from '../../utils/transfer-words';
import { fromField, toField } from '../../utils/local-time';

let lastKey = 0;

/**
 * Writes a transfer, or changes one nobody has approved yet (`id`). `@args` may start it: `product` with `quantity`,
 * `from`, `to`, or `lines`. Every line is checked against what is free at the source as it is typed.
 */
export default class StockTransferCreateComponent extends PkComponent {
    words = new TransferWords(this.intl);

    @tracked draft = { from: null, to: null, type: 'standard', needed: '', reference: '', notes: '' };
    @tracked lines = [];
    @tracked preview = null;
    @tracked number = null;
    @tracked state = 'draft';
    @tracked pasting = null;
    @tracked unknown = [];
    @tracked isReady = false;
    @tracked isChanged = false;
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.isChanged && this.lines.length
                ? {
                      title: this.intl.t('pallet.ui.transfers.leave-without-saving'),
                      body: this.intl.t('pallet.ui.transfers.the-lines-you-entered-are-not'),
                      accept: this.intl.t('pallet.ui.transfers.leave'),
                      cancel: this.intl.t('pallet.ui.transfers.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
        registerDestructor(this, () => clearTimeout(this.#timer));
    }

    async start() {
        await Promise.resolve();
        const { id, product, quantity, from, to, lines, reference } = this.args.args;
        if (id) {
            const record = await this.read('record', () => this.api.get(`transfers/${id}`));
            if (!record || this.isDestroying) {
                return;
            }
            this.number = record.number;
            this.state = record.state;
            this.draft = { from: record.from, to: record.to, type: record.type, needed: toField(record.needed_by_at, false), reference: record.reference ?? '', notes: record.notes ?? '' };
            this.lines = record.items.map((item) => ({ ...item, key: `line-${(lastKey += 1)}`, lot_number: item.lot || null }));
        } else {
            this.draft = { ...this.draft, from: from ?? null, to: to ?? null, reference: reference ?? '' };
            this.lines = [...(lines ?? []), ...(product ? [{ product, quantity: quantity ?? 1 }] : [])].map((line) => ({ ...line, key: `line-${(lastKey += 1)}` }));
            this.isChanged = this.lines.length > 0;
        }
        this.isReady = true;
        this.look();
    }

    /* ── What was typed ─────────────────────────────────────────────────── */

    didPut() {
        this.isChanged = true;
        this.look();
    }

    setFrom = (warehouse) => {
        this.lines = this.lines.map((line) => ({ ...line, inventory_uuid: null, lot_number: null }));
        this.put('draft', 'from', warehouse);
    };

    setLine(key, patch) {
        this.lines = this.lines.map((line) => (line.key === key ? { ...line, ...patch } : line));
        this.isChanged = true;
        this.look();
    }

    setQuantity = (line, event) => this.setLine(line.key, { quantity: event.target.value === '' ? '' : Math.max(0, parseInt(event.target.value, 10) || 0) });

    setLot = (line, event) => {
        const choice = line.choices.find((one) => one.inventory_uuid === event.target.value);
        this.setLine(line.key, { inventory_uuid: choice?.inventory_uuid ?? null, lot_number: choice?.lot ?? null });
    };

    setToFree = (line) => this.setLine(line.key, { quantity: line.error.free });

    remove = (line) => {
        this.lines = this.lines.filter((one) => one.key !== line.key);
        this.isChanged = true;
        this.look();
    };

    /** More of a line already there, or a new one. */
    add = (product, quantity = 1, patch = {}) => {
        const there = this.lines.find(
            (line) => line.product.uuid === product.uuid && (line.lot_number ?? null) === (patch.lot_number ?? null) && (line.variant_uuid ?? null) === (patch.variant_uuid ?? null)
        );
        if (there) {
            this.setLine(there.key, { quantity: Number(there.quantity || 0) + quantity });
            return this.lines.findIndex((line) => line.key === there.key) + 1;
        }
        this.lines = [...this.lines, { key: `line-${(lastKey += 1)}`, product, quantity, ...patch }];
        this.isChanged = true;
        this.look();
        return this.lines.length;
    };

    pickProduct = (product) => product && this.add(product);

    found = ({ kind, record }) => {
        const made = {
            product: () => this.add(record),
            variant: () => this.add(record.product, 1, { variant_uuid: record.uuid }),
            lot: () => this.add(record.product, 1, { lot_number: record.name }),
            stock: () => record.product && this.add(record.product, 1, { inventory_uuid: record.uuid }),
        }[kind]?.();
        return made ? { text: this.intl.t('pallet.ui.transfers.line-n', { n: made }), tone: 'pk-ok' } : { text: this.intl.t('pallet.ui.transfers.not-a-product-or-a-lot'), tone: 'pk-warn' };
    };

    /* ── Many at once ───────────────────────────────────────────────────── */

    get hasBoth() {
        return Boolean(this.draft.from && this.draft.to);
    }

    async addMany(lines) {
        const body = await this.api.post('transfers/preview', { from: this.draft.from.uuid, to: this.draft.to?.uuid, lines });
        body.lines.forEach((line, index) => this.add(line.product, line.quantity, { lot_number: lines[index].lot_number ?? null }));
        return body.lines.length;
    }

    addLow = () =>
        this.act('low', async () => {
            const { lines } = await this.api.get('transfers/low', { from: this.draft.from.uuid, to: this.draft.to.uuid });
            const fresh = lines.filter((line) => !this.lines.some((one) => one.product.uuid === line.product_uuid));
            if (fresh.length) {
                await this.addMany(fresh);
            }
            this.flow.toast({
                text: fresh.length
                    ? this.intl.t('pallet.ui.transfers.n-lines-added', { n: fresh.length })
                    : this.intl.t('pallet.ui.transfers.nothing-to-is-low-on-is', { to: this.draft.to.name, from: this.draft.from.name }),
            });
        });

    togglePaste = () => {
        this.pasting = this.pasting === null ? '' : null;
        this.unknown = [];
    };

    typePaste = (event) => {
        this.pasting = event.target.value;
    };

    readPaste = () =>
        this.act('paste', async () => {
            const { lines, unknown } = await this.api.post('transfers/read-lines', { text: this.pasting });
            if (lines.length) {
                await this.addMany(lines);
            }
            this.unknown = unknown;
            this.pasting = unknown.length ? unknown.join('\n') : null;
        });

    /* ── Checked against the source ─────────────────────────────────────── */

    get payload() {
        const { from, to, type } = this.draft;
        return {
            from: from?.uuid,
            to: to?.uuid,
            type,
            lines: this.lines.map((line) => ({
                uuid: line.uuid ?? null,
                product_uuid: line.product.uuid,
                variant_uuid: line.variant_uuid ?? null,
                inventory_uuid: line.inventory_uuid ?? null,
                lot_number: line.lot_number ?? null,
                quantity: Number(line.quantity) || 0,
            })),
        };
    }

    look() {
        clearTimeout(this.#timer);
        if (!this.draft.from || !this.lines.length) {
            this.preview = null;
            return;
        }
        this.#timer = setTimeout(() => {
            const { payload } = this;
            this.read('preview', async () => ({ ...(await this.api.post('transfers/preview', payload)), keys: this.lines.map((line) => line.key) }));
        }, 220);
    }

    get rows() {
        return this.lines.map((line, index) => {
            const at = this.preview?.keys.indexOf(line.key) ?? -1;
            const seen = at === -1 ? null : this.preview.lines[at];
            const places = [...new Set((seen?.picks ?? []).map((pick) => pick.location ?? this.intl.t('pallet.ui.transfers.unbinned')))];
            return {
                ...line,
                number: index + 1,
                free: seen ? this.f.num(seen.free) : '—',
                there: seen ? this.f.num(seen.there) : '—',
                error: seen?.error ?? null,
                gives: seen?.gives_way ?? 0,
                choices: seen?.choices ?? [],
                hasLots: Boolean(seen?.choices?.some((choice) => choice.lot)),
                places: places.join(' · ') || '—',
            };
        });
    }

    get issues() {
        return this.rows.filter((row) => row.error);
    }

    get giving() {
        return this.rows.filter((row) => !row.error && row.gives);
    }

    choiceName = (choice) =>
        [
            choice.lot ?? this.intl.t('pallet.ui.transfers.no-lot'),
            choice.location ?? this.intl.t('pallet.ui.transfers.unbinned'),
            this.intl.t('pallet.ui.transfers.n-free', { n: this.f.num(choice.free) }),
        ].join(' · ');

    get toName() {
        return this.draft.to?.code || this.draft.to?.name || this.intl.t('pallet.ui.transfers.the-destination');
    }

    get totals() {
        const { preview, f } = this;
        const n = this.issues.length;
        return [
            {
                name: this.intl.t('pallet.ui.transfers.lines'),
                value: n ? this.intl.t('pallet.ui.transfers.lines-n-with-an-issue', { lines: this.lines.length, n }) : f.num(this.lines.length),
            },
            { name: this.intl.t('pallet.ui.transfers.units'), value: f.num(this.lines.reduce((sum, line) => sum + (Number(line.quantity) || 0), 0)) },
            {
                name: this.intl.t('pallet.ui.transfers.value'),
                value: f.money(preview?.value, preview?.currency),
                note: preview?.value_partial ? this.intl.t('pallet.ui.transfers.some-units-have-no-cost') : null,
            },
            { name: this.intl.t('pallet.ui.transfers.weight'), value: preview?.weight ? this.intl.t('pallet.ui.transfers.kilos-kg', { kilos: f.num(preview.weight) }) : '—' },
        ];
    }

    get approval() {
        const { approval, currency } = this.preview ?? {};
        if (!approval) {
            return null;
        }
        const why = {
            no_limit: this.intl.t('pallet.ui.transfers.warehouse-has-set-no-limit-for', { warehouse: approval.warehouse }),
            unknown: this.intl.t('pallet.ui.transfers.some-units-have-no-cost-so'),
            over: this.intl.t('pallet.ui.transfers.transfers-out-of-warehouse-worth-over', { warehouse: approval.warehouse, limit: this.f.money(approval.over, currency) }),
        };
        return {
            ...approval,
            text: approval.required ? why[approval.why] : this.intl.t('pallet.ui.transfers.under-the-limit-of-limit-it', { limit: this.f.money(approval.over, currency) }),
        };
    }

    get sub() {
        const { from, to } = this.draft;
        return from && to ? `${from.name} → ${to.name}` : this.intl.t('pallet.ui.transfers.move-stock-to-another-warehouse');
    }

    get canSave() {
        return this.hasBoth && this.lines.length > 0 && this.lines.every((line) => Number(line.quantity) > 0);
    }

    get canSubmit() {
        return this.canSave && this.preview && !this.issues.length;
    }

    save = async (submit) => {
        const { needed, reference, notes } = this.draft;
        const { id } = this.args.args;
        const body = { ...this.payload, needed_by_at: fromField(needed), reference, notes, submit };
        const made = await this.act(submit ? 'submit' : 'save', () => (id ? this.api.put(`transfers/${id}`, body) : this.api.post('transfers', body)));
        if (!made) {
            return;
        }
        const { transfer } = made;
        this.isChanged = false;
        this.api.changed('transfers', 'stock', 'reservations');
        this.flow.toast({
            text:
                submit && transfer.state === 'approved'
                    ? this.intl.t('pallet.ui.transfers.number-approved-ready-to-pick', { number: transfer.number })
                    : submit
                      ? this.intl.t('pallet.ui.transfers.number-sent-for-approval', { number: transfer.number })
                      : this.intl.t('pallet.ui.transfers.number-saved', { number: transfer.number }),
        });
        this.args.close(transfer);
    };
}
