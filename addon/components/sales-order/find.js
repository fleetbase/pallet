import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';

/**
 * A search box whose answers are a table under it: products for a line, with what is free at the warehouse and what they
 * sell for. ↑ ↓ move, ↵ picks, Escape closes, and a scanned barcode that fits one product adds it at once.
 */
export default class SalesOrderFindComponent extends PkComponent {
    @tracked rows = null;
    @tracked query = '';
    @tracked isOpen = false;
    @tracked at = 0;
    #timer = null;
    #last = 0;

    constructor() {
        super(...arguments);
        registerDestructor(this, () => {
            clearTimeout(this.#timer);
            this.unplace();
        });
    }

    get text() {
        return this.isOpen ? this.query : '';
    }

    get hits() {
        return (this.rows ?? []).map((row, index) => {
            const [other] = row.elsewhere;
            return { ...row, index, isOn: index === this.at, row, key: `${row.product_uuid}|${row.variant_uuid}`, other: other ? `${other.name} ${this.f.num(other.free)}` : '—' };
        });
    }

    /** An empty list reads as false in a template, so it is asked for here. */
    get isNone() {
        return this.rows !== null && !this.rows.length;
    }

    load = () => {
        // a search that works again takes the last failure away
        this.loadError = null;
        return this.read('rows', () => this.api.get('sales-orders/products', { warehouse: this.args.warehouse, price_list: this.args.priceList, query: this.query.trim() }));
    };

    setInput = (element) => {
        this.input = element;
    };

    open = () => {
        // the box keeps the focus after a pick, for the next one; its table waits until something is typed
        if (!this.isOpen && !this.isPicking) {
            this.query = '';
            this.at = 0;
            this.isOpen = true;
            this.load();
        }
    };

    close = () => {
        this.isOpen = false;
        this.query = '';
        if (this.input) {
            this.input.value = '';
        }
    };

    type = (event) => {
        const isFast = Date.now() - this.#last < 40;
        this.#last = Date.now();
        this.isScan = isFast && this.query.length > 5;
        this.query = event.target.value;
        this.isOpen = true;
        this.at = 0;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.load(), 180);
    };

    onKeydown = async (event) => {
        const { key } = event;
        if (key === 'Escape' && this.isOpen) {
            event.preventDefault();
            event.stopPropagation();
            this.close();
        } else if (key === 'ArrowDown' || key === 'ArrowUp') {
            event.preventDefault();
            this.open();
            const count = this.rows?.length ?? 0;
            this.at = count ? (this.at + (key === 'ArrowDown' ? 1 : -1) + count) % count : 0;
        } else if (key === 'Enter') {
            event.preventDefault();
            // a scanner types faster than the search waits, so ask now for what it typed
            clearTimeout(this.#timer);
            const typed = this.query.trim();
            if (typed) {
                await this.load();
            }
            const row = this.rows?.[Math.min(this.at, this.rows.length - 1)];
            row && this.pick(row);
        } else if (key === 'Tab') {
            this.close();
        }
    };

    pick = (row) => {
        this.close();
        this.args.onPick(row);
        this.isPicking = true;
        this.input?.focus({ preventScroll: true });
        this.isPicking = false;
    };

    /* ── Where the table stands ─────────────────────────────────────────── */

    place = (element) => {
        this.card = element;
        element.showPopover?.();
        this.settle();
        window.addEventListener('scroll', this.settle, true);
        window.addEventListener('resize', this.settle);
        document.addEventListener('pointerdown', this.onPointerDown, true);
    };

    unplace = () => {
        window.removeEventListener('scroll', this.settle, true);
        window.removeEventListener('resize', this.settle);
        document.removeEventListener('pointerdown', this.onPointerDown, true);
        this.card = null;
    };

    settle = () => {
        const { card, input } = this;
        if (!card || !input) {
            return;
        }
        const box = input.closest('.pk-in').getBoundingClientRect();
        const below = box.bottom + 4;
        const top = below + card.offsetHeight > window.innerHeight - 8 && box.top - 4 - card.offsetHeight > 8 ? box.top - 4 - card.offsetHeight : below;
        card.style.left = `${Math.max(8, Math.min(box.left, window.innerWidth - card.offsetWidth - 8))}px`;
        card.style.top = `${Math.max(8, top)}px`;
    };

    onPointerDown = (event) => {
        if (!this.card?.contains(event.target) && event.target !== this.input) {
            this.close();
        }
    };
}
