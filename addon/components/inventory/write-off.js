import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * Takes expired units off the books: every row with what it holds now, then one adjustment each. `@args`: `{ rows }`,
 * stock rows, or a lot with the rows it is in (`stock`).
 */
export default class InventoryWriteOffComponent extends PkComponent {
    @tracked look = null;
    @tracked reasons = [];
    @tracked draft = { reason: 'Expired', disposal: '', reference: '', note: '' };

    constructor() {
        super(...arguments);
        this.load();
    }

    get ids() {
        return this.args.args.rows.flatMap((row) => row.stock ?? [row.uuid]);
    }

    get payload() {
        const { reason, disposal, reference, note } = this.draft;
        return { rows: this.ids, reason_code: reason, disposal: disposal || null, reference: reference || null, note: note || null };
    }

    async load() {
        const settings = await this.api.get('settings').catch(() => null);
        this.reasons = (settings?.settings ?? settings)?.adjustments?.reason_codes ?? [];
        this.read('look', () => this.api.post('stock/write-off', { ...this.payload, dry_run: true }));
    }

    didPut(field, key) {
        if (key === 'reason') {
            this.read('look', () => this.api.post('stock/write-off', { ...this.payload, dry_run: true }));
        }
    }

    get picks() {
        return [...new Set([this.draft.reason, ...this.reasons])];
    }

    get disposals() {
        return [
            this.intl.t('pallet.ui.stock.destroyed-on-site'),
            this.intl.t('pallet.ui.stock.collected-by-a-waste-contractor'),
            this.intl.t('pallet.ui.stock.returned-to-the-supplier'),
            this.intl.t('pallet.ui.stock.donated'),
        ];
    }

    get lines() {
        return this.look?.rows ?? [];
    }

    get units() {
        return this.lines.reduce((sum, line) => sum + line.quantity, 0);
    }

    get held() {
        return this.lines.reduce((sum, line) => sum + Math.min(line.reserved, line.before), 0);
    }

    get asking() {
        return this.lines.filter((line) => line.approval.required);
    }

    worth = (value, currency) => (value === null ? '—' : `${value < 0 ? '−' : ''}${this.f.money(Math.abs(value), currency)}`);

    get sub() {
        const { lines } = this;
        const known = lines.filter((line) => line.value !== null);
        return [
            this.intl.t('pallet.ui.stock.count-rows', { count: lines.length }),
            this.intl.t('pallet.ui.stock.count-warehouses', { count: new Set(lines.map((line) => line.warehouse)).size }),
            known.length > 0 && this.f.money(Math.abs(known.reduce((sum, line) => sum + line.value, 0)), known[0].currency),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    post = async () => {
        const answer = await this.act('post', () => this.api.post('stock/write-off', this.payload));
        if (answer) {
            this.api.changed('adjustments', 'stock', 'products');
            this.flow.toast({
                text: answer.waiting
                    ? this.intl.t('pallet.ui.stock.units-units-posted-posted-waiting-waiting', { units: this.f.num(answer.units), posted: answer.posted, waiting: answer.waiting })
                    : this.intl.t('pallet.ui.stock.wrote-off-units-units', { units: answer.units }),
                action: { label: this.intl.t('pallet.ui.stock.adjustments'), fn: () => this.openRoute('inventory.adjustments') },
            });
            this.args.close(answer);
        }
    };
}
