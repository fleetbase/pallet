import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';

/**
 * A search box whose answers are a table under it: products for a line, or suppliers for the order. ↑ ↓ move, ↵ picks,
 * Escape closes, and a scanned barcode that fits one product adds it at once.
 *
 * - `@kind` `product` or `supplier`; `@supplier`, `@warehouse` for products; `@onPick(row)`
 * - `@value` the text to show while closed (a supplier already picked), `@onCreate(text)` adds "New supplier"
 */
export default class PurchaseOrderFindComponent extends PkComponent {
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

    get isSupplier() {
        return this.args.kind === 'supplier';
    }

    get text() {
        return this.isOpen ? this.query : (this.args.value ?? '');
    }

    get hits() {
        return (this.rows ?? []).map((row, index) => ({ ...row, index, isOn: index === this.at, row }));
    }

    /** An empty list reads as false in a template, so it is asked for here. */
    get isNone() {
        return this.rows !== null && !this.rows.length;
    }

    load = () => {
        // a search that works again takes the last failure away
        this.loadError = null;
        return this.read('rows', () =>
            this.isSupplier
                ? this.api.get('purchase-orders/suppliers', { query: this.query.trim() })
                : this.api.get('purchase-orders/products', { supplier: this.args.supplier, warehouse: this.args.warehouse, query: this.query.trim() })
        );
    };

    setInput = (element) => {
        this.input = element;
        this.args.autofocus && element.focus({ preventScroll: true });
    };

    open = () => {
        if (!this.isOpen && !this.args.disabled) {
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
            this.input.value = this.args.value ?? '';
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
        if (!this.isSupplier) {
            this.input?.focus({ preventScroll: true });
        }
    };

    create = () => {
        const { query } = this;
        this.close();
        this.args.onCreate(query.trim());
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
