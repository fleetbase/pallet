import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import { htmlSafe } from '@ember/template';
import LotWords from '../../utils/lot-words';

const DAY = 86400000;
const BARS = { expired: 'pk-crit', short: 'pk-warn', soon: 'pk-warn', ok: 'pk-ok', none: 'pk-neu' };

/** A product's lots on one time line, which of them an order takes next, and the rules that decide it. `@id` is the product. */
export default class BatchExpiryComponent extends PkDocBase {
    icon = 'calendar';
    topic = 'lot-expiry';
    alsoOn = ['lots', 'stock'];
    words = new LotWords(this.intl);

    @tracked by = 'expiry';
    @tracked warehouse = '';
    @tracked quantity = null;
    @tracked rules = null;
    #timer = null;

    get params() {
        return { by: this.by, warehouse: this.warehouse, quantity: this.quantity };
    }

    async load() {
        // the first reading waits for the fields below the constructor
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`lots/expiry/${this.id}`, this.params));
        if (record && !this.isDestroying) {
            this.rules ??= this.rulesOf(record);
            this.quantity ??= record.allocation.quantity;
        }
    }

    rulesOf = ({ rules }) => ({ ...rules, pick_order: rules.pick_order ?? '' });

    close = () => {
        const { controller } = this.args;
        controller.show = '';
        controller.open = '';
    };

    get title() {
        return this.record?.product.name ?? '';
    }

    get badges() {
        return [{ text: this.intl.t('pallet.ui.lots.expiry-and-pick-order'), tone: 'pk-neu' }];
    }

    get facts() {
        const { record } = this;
        if (!record) {
            return [];
        }
        const { product } = record;
        return [
            { text: product.sku, mono: true, copy: true },
            ...(product.is_perishable ? [{ text: this.intl.t('pallet.ui.lots.perishable') }] : []),
            ...(product.shelf_life_days ? [{ text: this.intl.t('pallet.ui.lots.shelf-life-n-days', { n: product.shelf_life_days }) }] : []),
        ];
    }

    get actions() {
        return this.isChanged ? [{ label: this.intl.t('pallet.ui.lots.save-rules'), icon: 'check', primary: true, run: this.save, disabled: Boolean(this.busy) }] : [];
    }

    setBy = (by) => {
        this.by = by;
        this.load();
    };

    setWarehouse = (event) => {
        this.warehouse = event.target.value;
        this.load();
    };

    setQuantity = (event) => {
        this.quantity = Math.max(1, parseInt(event.target.value, 10) || 1);
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.load(), 300);
    };

    /* ── The time line ──────────────────────────────────────────────────── */

    get span() {
        const times = this.record.lots
            .flatMap((lot) => [lot.made, lot.received, lot.expires])
            .filter(Boolean)
            .map((at) => Date.parse(at));
        const from = Math.min(Date.now() - 30 * DAY, ...times);
        const to = Math.max(Date.now() + 30 * DAY, ...times);
        const edge = (to - from) * 0.04;
        return { from: from - edge, size: to - from + edge * 2 };
    }

    at(time) {
        const { from, size } = this.span;
        return Math.min(100, Math.max(0, ((time - from) / size) * 100));
    }

    get today() {
        return htmlSafe(`left: ${this.at(Date.now())}%`);
    }

    get axis() {
        const { from, size } = this.span;
        return [0, 1, 2, 3].map((step) => {
            const time = from + (size * (step + 0.5)) / 4;
            return { key: step, text: this.f.date(time), style: htmlSafe(`left: ${this.at(time)}%`) };
        });
    }

    get lots() {
        return this.record.lots.map((lot, index) => {
            const start = this.at(Date.parse(lot.received ?? lot.made ?? Date.now()));
            const end = lot.expires ? this.at(Date.parse(lot.expires)) : 100;
            return {
                ...lot,
                key: lot.id ?? `row-${index}`,
                name: lot.lot ?? this.intl.t('pallet.ui.lots.without-a-lot'),
                tone: BARS[lot.shelf.state],
                style: htmlSafe(`left: ${Math.min(start, end)}%; width: ${Math.max(1, Math.abs(end - start))}%`),
                state: lot.status === 'released' ? this.words.shelf(lot.shelf) : this.words.state(lot.status),
            };
        });
    }

    openLot = (lot) => {
        if (lot.id) {
            const { controller } = this.args;
            controller.show = '';
            controller.open = lot.id;
        }
    };

    /* ── What an order would take ───────────────────────────────────────── */

    get takes() {
        const { f } = this;
        const why = {
            first: (line) => (line.reserved ? this.intl.t('pallet.ui.lots.first-n-already-reserved', { n: f.num(line.reserved) }) : this.intl.t('pallet.ui.lots.first')),
            next: () => this.intl.t('pallet.ui.lots.next'),
            expired: () => this.intl.t('pallet.ui.lots.expired-blocked'),
            short: () => this.intl.t('pallet.ui.lots.too-little-shelf-life-left'),
            held: () => this.intl.t('pallet.ui.lots.held'),
            place: () => this.intl.t('pallet.ui.lots.not-where-orders-are-picked'),
        };
        return this.record.allocation.lines.map((line) => ({
            ...line,
            name: line.lot ?? this.intl.t('pallet.ui.lots.without-a-lot'),
            because: why[line.why]?.(line) ?? line.why,
            isStopped: !['first', 'next'].includes(line.why),
        }));
    }

    /* ── The rules ──────────────────────────────────────────────────────── */

    get orders() {
        return [
            { id: '', name: this.intl.t('pallet.ui.lots.as-the-warehouse-does') },
            { id: 'fefo', name: this.intl.t('pallet.ui.lots.fefo-first-to-expire') },
            { id: 'fifo', name: this.intl.t('pallet.ui.lots.fifo-first-received') },
            { id: 'lifo', name: this.intl.t('pallet.ui.lots.lifo-last-received') },
        ];
    }

    get endings() {
        return [
            { id: 'block', name: this.intl.t('pallet.ui.lots.block-list-for-write-off') },
            { id: 'quarantine', name: this.intl.t('pallet.ui.lots.move-to-quality-control') },
            { id: 'allow', name: this.intl.t('pallet.ui.lots.nothing-it-may-still-ship') },
        ];
    }

    get isChanged() {
        return Boolean(this.rules && this.record) && JSON.stringify(this.rules) !== JSON.stringify(this.rulesOf(this.record));
    }

    save = async () => {
        const record = await this.act('save', () => this.api.put(`lots/expiry/${this.id}`, { ...this.params, ...this.rules }));
        if (record) {
            this.rules = this.rulesOf(record);
            this.record = record;
            this.api.changed('lots', 'products');
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.rules-saved-for-name', { name: record.product.name }) });
        }
    };
}
