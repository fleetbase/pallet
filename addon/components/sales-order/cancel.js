import PkComponent, { tracked } from '../../utils/pk-component';
import Selling from '../../utils/selling';

/**
 * Cancels an order, or some units of it. The server tries it and takes it back for what is shown under "What cancelling
 * writes"; holds go back to free stock, and units already picked get a task that brings them back. `@args`: `order`, and
 * `isWhole` to start with all of it.
 */
export default class SalesOrderCancelComponent extends PkComponent {
    selling = new Selling(this);

    @tracked found = null;
    @tracked isWhole = this.args.args.isWhole ?? true;
    @tracked units = {};
    @tracked picks = {};
    @tracked reason = '';
    @tracked note = '';
    @tracked picked = 'return';
    @tracked tell = false;
    @tracked result = null;
    #timer = null;
    #turn = 0;

    constructor() {
        super(...arguments);
        this.load();
    }

    get order() {
        return this.args.args.order;
    }

    load = async () => {
        this.loadError = null;
        const found = await this.read('found', () => this.api.get(`sales-orders/${this.order.uuid}/cancellable`));
        found && !this.isDestroying && this.tryIt();
    };

    get lines() {
        return (this.found?.lines ?? []).map((line) => {
            const units = this.isWhole ? line.can : Math.min(this.units[line.uuid] ?? 0, line.can);
            const left = line.ordered - line.cancelled - units;
            const released = Math.min(line.held, Math.max(0, line.shipped + line.held - left));
            const back = Math.min(line.picked, Math.max(0, line.shipped + line.picked - left));
            const [pick] = line.picks;
            return {
                ...line,
                line,
                units,
                isOn: units > 0 || Boolean(this.picks[line.uuid]),
                isOff: !line.can,
                left,
                holds: released
                    ? this.intl.t('pallet.ui.selling.units-released', { units: this.f.num(released) })
                    : line.held
                      ? this.intl.t('pallet.ui.selling.units-held', { units: this.f.num(line.held) })
                      : this.intl.t('pallet.ui.selling.none-held'),
                back,
                backText: back
                    ? pick?.to
                        ? this.intl.t('pallet.ui.selling.units-in-place', { units: this.f.num(back), place: pick.to })
                        : this.intl.t('pallet.ui.selling.units-picked', { units: this.f.num(back) })
                    : null,
            };
        });
    }

    get total() {
        return this.lines.reduce((sum, line) => sum + line.units, 0);
    }

    get touched() {
        return this.lines.filter((line) => line.units).length;
    }

    get pickedLines() {
        return this.lines.filter((line) => line.back);
    }

    get sent() {
        return {
            ...(this.isWhole ? {} : { units: Object.fromEntries(this.lines.filter((line) => line.units).map((line) => [line.uuid, line.units])) }),
            reason: this.reason,
            note: this.note.trim() || null,
            picked: this.picked,
            tell: this.tell,
        };
    }

    get putTo() {
        const [first] = this.result?.put_backs ?? [];
        return first?.to ?? null;
    }

    get writes() {
        const { result, f } = this;
        if (!result || !this.total) {
            return [];
        }
        const money = (amount) => f.money(amount, this.found.currency);
        return [
            ...result.released.map((hold) => ({
                badge: this.intl.t('pallet.ui.selling.released-2'),
                tone: 'pk-neu',
                text: this.intl.t('pallet.ui.selling.units-product-back-to-free-stock', {
                    units: f.num(hold.units),
                    product: hold.sku ?? hold.product,
                    place: [hold.lot, hold.location, hold.warehouse].filter(Boolean).join(' · ') || '—',
                }),
            })),
            ...result.put_backs.map((task) => ({
                badge: this.intl.t('pallet.ui.selling.task'),
                tone: 'pk-warn',
                text: [
                    this.intl.t('pallet.ui.selling.put-back-units-product', { units: f.num(task.units), product: task.sku ?? task.product }),
                    task.lot,
                    task.to && this.intl.t('pallet.ui.selling.to-place', { place: task.to }),
                ]
                    .filter(Boolean)
                    .join(' · '),
            })),
            ...result.changes.map((change) => ({
                badge: this.intl.t('pallet.ui.selling.line'),
                tone: 'pk-neu',
                text: this.intl.t('pallet.ui.selling.name-from-to', { name: change.sku ?? change.line, from: f.num(change.from), to: f.num(change.to) }),
            })),
            {
                badge: this.intl.t('pallet.ui.selling.money'),
                tone: 'pk-neu',
                text:
                    result.before === result.after
                        ? this.intl.t('pallet.ui.selling.total-stays-amount-2', { amount: money(result.after) })
                        : this.intl.t('pallet.ui.selling.total-from-to-2', { from: money(result.before), to: money(result.after) }),
            },
            ...(this.tell
                ? [{ badge: this.intl.t('pallet.ui.selling.customer-2'), tone: 'pk-neu', text: this.intl.t('pallet.ui.selling.cancellation-email-to-email', { email: this.email }) }]
                : []),
        ];
    }

    get email() {
        return this.found?.contact?.email ?? null;
    }

    get refusal() {
        return this.found?.refusal ?? null;
    }

    get canGo() {
        return !this.busy && !this.refusal && this.total > 0 && Boolean(this.reason);
    }

    /** What it would write, from the server, a moment after the last change. */
    tryIt = () => {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(async () => {
            if (this.isDestroying || !this.total || this.refusal) {
                this.isDestroying || (this.result = null);
                return;
            }
            const turn = ++this.#turn;
            try {
                const data = { ...this.sent, tell: false };
                const result = await this.api.post(`sales-orders/${this.order.uuid}/cancel-units`, { ...data, reason: data.reason || this.found.reasons[0], dry_run: true });
                if (!this.isDestroying && turn === this.#turn) {
                    this.result = result;
                    this.error = null;
                }
            } catch (error) {
                if (!this.isDestroying && turn === this.#turn) {
                    this.result = null;
                    this.error = this.api.message(error);
                }
            }
        }, 200);
    };

    setWhole = (isWhole) => {
        this.isWhole = isWhole;
        this.tryIt();
    };

    pick = (line) => {
        const isOn = Boolean(this.picks[line.uuid]);
        this.picks = { ...this.picks, [line.uuid]: !isOn };
        this.units = { ...this.units, [line.uuid]: isOn ? 0 : line.can };
        this.tryIt();
    };

    setUnits = (line, event) => {
        const units = Math.min(line.can, Math.max(0, parseInt(event.target.value, 10) || 0));
        event.target.value = units;
        this.units = { ...this.units, [line.uuid]: units };
        this.picks = { ...this.picks, [line.uuid]: units > 0 };
        this.tryIt();
    };

    setPicked = (picked) => {
        this.picked = picked;
        this.tryIt();
    };

    cancel = async () => {
        const answer = await this.act('save', () => this.api.post(`sales-orders/${this.order.uuid}/cancel-units`, this.sent));
        if (!answer) {
            return;
        }
        this.selling.changed();
        const units = (list) => list.reduce((sum, row) => sum + row.units, 0);
        this.flow.toast(
            [
                this.intl.t('pallet.ui.selling.cancelled-units-units', { units: this.f.num(answer.units) }),
                answer.released.length && this.intl.t('pallet.ui.selling.units-released', { units: this.f.num(units(answer.released)) }),
                answer.put_backs.length && this.picked === 'return' && this.intl.t('pallet.ui.selling.units-to-put-away', { units: this.f.num(units(answer.put_backs)) }),
            ]
                .filter(Boolean)
                .join(' · ')
        );
        this.args.close(answer);
    };
}
