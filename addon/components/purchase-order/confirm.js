import PkComponent, { tracked } from '../../utils/pk-component';

/** What the supplier said they will deliver, and when. Nothing ordered changes. `@args`: `order`. */
export default class PurchaseOrderConfirmComponent extends PkComponent {
    @tracked order = null;
    @tracked draft = { reference: '', expected_at: '' };
    @tracked lines = [];
    @tracked file = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    load = async () => {
        const order = await this.read('body', () => this.api.get(`purchase-orders/${this.args.args.order.uuid}/document`));
        if (order && !this.isDestroying) {
            this.order = order;
            this.draft = { reference: order.supplier_reference ?? '', expected_at: order.expected_at ?? '' };
            this.lines = order.lines.map((line) => ({ ...line, confirmedUnits: line.confirmed?.quantity ?? line.quantity, date: line.confirmed?.date ?? '' }));
        }
    };

    get sub() {
        const { contact, supplier, number } = this.order;
        return `${number} · ${contact?.name ?? supplier?.name ?? '—'}`;
    }

    get rows() {
        return this.lines.map((line) => {
            const units = line.confirmedUnits === '' ? 0 : line.confirmedUnits;
            return { ...line, line, later: line.quantity - units, isShort: units < line.quantity };
        });
    }

    get short() {
        return this.rows
            .filter((row) => row.isShort)
            .map((row) => {
                const words = {
                    units: this.f.num(row.quantity - row.later),
                    ordered: this.f.num(row.quantity),
                    name: row.name,
                    rest: this.f.num(row.later),
                    date: this.f.date(this.draft.expected_at),
                    later: this.f.date(row.date),
                };
                return row.date
                    ? this.intl.t('pallet.ui.purchasing.confirming-units-of-ordered-name-by', words)
                    : this.intl.t('pallet.ui.purchasing.confirming-units-of-ordered-name-by-2', words);
            });
    }

    change(line, patch) {
        this.lines = this.lines.map((one) => (one.uuid === line.uuid ? { ...one, ...patch } : one));
        this.error = null;
    }

    setUnits = (line, event) => this.change(line, { confirmedUnits: event.target.value === '' ? '' : Math.max(0, Math.min(line.quantity, parseInt(event.target.value, 10) || 0)) });
    setDate = (line, event) => this.change(line, { date: event.target.value });

    chooseFile = (event) => {
        [this.file] = event.target.files;
    };

    save = async (event) => {
        event.preventDefault();
        const { order } = this;
        const answer = await this.act('save', async () => {
            const file = this.file
                ? await this.api.attach(this.file, { subject: { uuid: order.uuid, type: 'pallet:purchase-order' }, type: 'pallet_purchase_order', path: 'pallet-purchase-orders' })
                : null;
            return this.api.post(`purchase-orders/${order.uuid}/confirm`, {
                reference: this.draft.reference.trim(),
                expected_at: this.draft.expected_at || null,
                file_uuid: file?.uuid ?? null,
                lines: this.rows.map((row) => ({ uuid: row.uuid, quantity: row.quantity - row.later, date: row.isShort ? row.date || null : null })),
            });
        });
        if (answer) {
            this.api.changed('purchase-orders', 'stock');
            this.flow.toast(this.intl.t('pallet.ui.purchasing.number-marked-confirmed', { number: order.number }));
            this.args.close(answer);
        }
    };
}
