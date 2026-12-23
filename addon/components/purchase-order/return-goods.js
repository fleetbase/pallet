import PkComponent, { tracked } from '../../utils/pk-component';

/** Sends received goods back: which units, whose authorisation, and what is expected for them. `@args`: `order`, and
 * `discrepancy` (its uuid) or `draft` (a return kept as a draft). */
export default class PurchaseOrderReturnGoodsComponent extends PkComponent {
    @tracked body = null;
    @tracked draft = { rma_number: '', ship_by: 'collects', pickup_at: '', settle_as: 'credit_note' };
    /** What goes back, by receipt line: `{ quantity, reason }`. */
    @tracked typed = {};
    @tracked shown = [];
    isDirty = false;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.isDirty
                ? {
                      title: this.intl.t('pallet.ui.receiving.leave-without-saving'),
                      body: this.intl.t('pallet.ui.receiving.this-return-has-not-been-created'),
                      accept: this.intl.t('pallet.ui.receiving.leave'),
                      cancel: this.intl.t('pallet.ui.receiving.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    get order() {
        return this.args.args.order;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/returnable`));
        if (!body || this.isDestroying) {
            return;
        }
        const { discrepancy, draft } = this.args.args;
        if (draft) {
            this.draft = { rma_number: draft.rma_number ?? '', ship_by: draft.ship_by ?? 'collects', pickup_at: draft.pickup_at ?? '', settle_as: draft.settle_as };
            this.typed = Object.fromEntries(draft.lines.map((line) => [line.receipt_line, { quantity: line.quantity, reason: line.reason ?? '' }]));
            this.shown = Object.keys(this.typed);
            return;
        }
        const about = body.lines.filter((line) => line.discrepancy && (!discrepancy || line.discrepancy.uuid === discrepancy) && line.state === 'damaged');
        const first = about.length ? about : body.lines.filter((line) => discrepancy && line.discrepancy?.uuid === discrepancy);
        this.typed = Object.fromEntries(first.map((line) => [line.receipt_line, { quantity: Math.min(line.most, line.discrepancy.quantity), reason: line.discrepancy.reason ?? '' }]));
        this.shown = first.map((line) => line.receipt_line);
    };

    get about() {
        return this.lines.find((line) => line.discrepancy?.uuid === this.args.args.discrepancy)?.discrepancy ?? null;
    }

    get lines() {
        return (this.body?.lines ?? [])
            .filter((line) => this.shown.includes(line.receipt_line))
            .map((line) => {
                const { quantity = 0, reason = '' } = this.typed[line.receipt_line] ?? {};
                return { ...line, quantity, reason, credit: this.isReplacement ? 0 : quantity * (line.unit_cost ?? 0) };
            });
    }

    get others() {
        return (this.body?.lines ?? [])
            .filter((line) => !this.shown.includes(line.receipt_line))
            .map((line) => ({ ...line, uuid: line.receipt_line, name: line.product, about: [line.receipt, line.location, line.lot ?? line.serial].filter(Boolean).join(' · ') }));
    }

    metaOf = (line) => line.about;
    show = (line) => line && (this.shown = [...this.shown, line.receipt_line]);

    get reasons() {
        return [
            this.intl.t('pallet.ui.receiving.damaged'),
            this.intl.t('pallet.ui.receiving.wrong-item'),
            this.intl.t('pallet.ui.receiving.faulty'),
            this.intl.t('pallet.ui.receiving.short-shelf-life'),
            this.intl.t('pallet.ui.receiving.not-ordered'),
            this.intl.t('pallet.ui.receiving.no-longer-needed'),
        ];
    }

    reasonsOf = (line) => (line.reason && !this.reasons.includes(line.reason) ? [line.reason, ...this.reasons] : this.reasons);

    get isReplacement() {
        return this.draft.settle_as === 'replacement';
    }

    get units() {
        return this.lines.reduce((sum, line) => sum + line.quantity, 0);
    }

    get credit() {
        return Math.round(this.lines.reduce((sum, line) => sum + line.credit, 0));
    }

    get tax() {
        return this.isReplacement ? 0 : Math.round((this.credit * (this.body?.tax?.rate ?? 0)) / 100);
    }

    get total() {
        return this.credit + this.tax;
    }

    get staging() {
        return this.body?.warehouse?.returns?.name ?? null;
    }

    get moves() {
        return this.lines.filter((line) => line.quantity);
    }

    get ships() {
        return [
            { id: 'collects', name: this.intl.t('pallet.ui.receiving.supplier-collects') },
            { id: 'we_ship', name: this.intl.t('pallet.ui.receiving.we-ship-it') },
            { id: 'carrier', name: this.intl.t('pallet.ui.receiving.carrier') },
        ];
    }

    get settles() {
        return [
            { id: 'credit_note', name: this.intl.t('pallet.ui.receiving.credit-note') },
            { id: 'refund', name: this.intl.t('pallet.ui.receiving.refund') },
            { id: 'replacement', name: this.intl.t('pallet.ui.receiving.replacement') },
        ];
    }

    didPut() {
        this.isDirty = true;
    }

    setLine = (line, key, event) => {
        const raw = event.target.value;
        const value = key === 'quantity' ? Math.min(line.most, Math.max(0, parseInt(raw, 10) || 0)) : raw;
        if (key === 'quantity') {
            event.target.value = value;
        }
        this.typed = { ...this.typed, [line.receipt_line]: { quantity: line.quantity, reason: line.reason, [key]: value } };
        this.isDirty = true;
        this.error = null;
    };

    get isReady() {
        return this.units > 0 && this.draft.rma_number.trim() && this.moves.every((line) => line.reason);
    }

    save = async (isDraft) => {
        const answer = await this.act(isDraft ? 'keep' : 'post', () =>
            this.api.post(`purchase-orders/${this.order.uuid}/returns`, {
                ...this.draft,
                ship_by: this.ships.find((one) => one.id === this.draft.ship_by)?.name ?? this.draft.ship_by,
                is_draft: isDraft,
                return: this.args.args.draft?.uuid ?? null,
                lines: this.moves.map(({ receipt_line, quantity, reason }) => ({ receipt_line, quantity, reason })),
            })
        );
        if (answer) {
            this.isDirty = false;
            this.api.changed('purchase-orders', 'stock', 'locations');
            this.flow.toast(
                isDraft
                    ? this.intl.t('pallet.ui.receiving.number-is-kept-as-a-draft', { number: answer.number })
                    : this.intl.t('pallet.ui.receiving.number-created-it-waits-for-pickup', { number: answer.number })
            );
            this.args.close(answer);
        }
    };
}
