import { tracked } from '@glimmer/tracking';
import PkComponent from '../utils/pk-component';

/**
 * Picks one record by searching the server: a product, supplier, warehouse, bin, customer.
 *
 * - `@endpoint` under `pallet/int/v1` (`warehouses`), `@params` sent with every search, `@options` a list instead
 * - `@value` the record picked (any object with a `name`), `@onPick(record | null)`
 * - `@label` (record) → its name, `@meta` (record) → the text at the right; `@allowClear`, `@placeholder`, `@disabled`
 * - `@onCreate(text)` adds "Create …" at the foot
 */
export default class PkPickComponent extends PkComponent {
    @tracked rows = null;
    @tracked query = '';
    #timer = null;

    get label() {
        return this.args.label ?? ((row) => row?.name ?? row?.code ?? row?.number ?? row?.public_id);
    }

    get value() {
        return this.args.value ? this.label(this.args.value) : null;
    }

    nameOf = (row) => this.label(row);
    metaOf = (row) => this.args.meta?.(row) ?? null;

    get visible() {
        if (!this.args.options) {
            return this.rows;
        }

        const needle = this.query.trim().toLowerCase();
        return needle ? this.args.options.filter((row) => `${this.label(row)} ${this.metaOf(row) ?? ''}`.toLowerCase().includes(needle)) : this.args.options;
    }

    open = () => {
        this.query = '';
        if (!this.args.options) {
            this.load();
        }
    };

    load() {
        return this.read('rows', async () => {
            const body = await this.api.get(this.args.endpoint, { limit: 25, ...(this.args.params ?? {}), query: this.query.trim() });
            const list = Array.isArray(body) ? body : (body.data ?? Object.values(body).find((value) => Array.isArray(value)));
            return list ?? [];
        });
    }

    search = (event) => {
        this.query = event.target.value;
        if (!this.args.options) {
            clearTimeout(this.#timer);
            this.#timer = setTimeout(() => !this.isDestroying && this.load(), 200);
        }
    };

    pick = (row, close) => {
        this.args.onPick?.(row);
        close();
    };

    create = (close) => {
        this.args.onCreate(this.query.trim());
        close();
    };

    isPicked = (row) => Boolean(this.args.value) && (row === this.args.value || (row.uuid && row.uuid === this.args.value.uuid) || (row.id && row.id === this.args.value.id));
}
