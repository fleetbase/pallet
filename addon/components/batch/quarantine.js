import PkComponent, { tracked } from '../../utils/pk-component';

/** Puts units of one stock row in quality control, or hands over to the whole lot. `@args.row` is a stock row. */
export default class BatchQuarantineComponent extends PkComponent {
    @tracked draft = { quantity: this.args.args.row.available, reason: '', to: '' };
    @tracked unit = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    /** Where the warehouse keeps what it holds back, to offer as the place to put them. */
    async load() {
        await Promise.resolve();
        await this.read('unit', () => this.api.get(`lots/quality/${this.row.public_id}`));
    }

    get row() {
        return this.args.args.row;
    }

    get place() {
        return this.row.location ?? this.intl.t('pallet.ui.lots.unbinned');
    }

    get apart() {
        const { apart } = this.unit ?? {};
        return apart && apart.name !== this.row.location ? apart : null;
    }

    get isReady() {
        const { quantity, reason } = this.draft;
        return Boolean(reason.trim()) && quantity >= 1 && quantity <= this.row.available;
    }

    save = async (event) => {
        event.preventDefault();
        const held = await this.act('save', () => this.api.post(`lots/quality/${this.row.public_id}/hold`, this.draft));
        if (held) {
            this.api.changed('stock', 'lots', 'locations', 'products');
            this.flow.toast({
                text: this.intl.t('pallet.ui.lots.n-units-in-quality-control', { n: this.draft.quantity }),
                action: { label: this.intl.t('pallet.ui.lots.open'), fn: () => this.openRoute('inventory.quality') },
            });
            this.args.close(held);
        }
    };

    wholeLot = () => {
        const { row, api } = this;
        const status = ['quarantine', 'hold', 'recalled'].includes(row.lot_status) ? row.lot_status : 'released';
        this.args.close();
        this.flow.sheet(
            'batch/status',
            { record: { public_id: row.lot_id, number: row.lot, status, product: { name: row.product } }, status: 'quarantine' },
            { width: 560, label: this.intl.t('pallet.ui.lots.put-in-quarantine'), onClose: (done) => done && api.changed('lots', 'stock', 'locations') }
        );
    };
}
