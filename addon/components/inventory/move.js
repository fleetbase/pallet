import PkComponent, { tracked } from '../../utils/pk-component';
import { transfer } from '../../utils/pk-open';

/** Moves units of one stock row to another location of the same warehouse. `@args`: `{ product, row }`; without a row it asks which. */
export default class InventoryMoveComponent extends PkComponent {
    @tracked rows = null;
    @tracked row = null;
    @tracked offer = null;
    @tracked to = null;
    @tracked look = null;
    @tracked draft = { quantity: '', reason: '', holds: false };
    @tracked allowed = [];
    @tracked code = '';

    constructor() {
        super(...arguments);
        const { row, product } = this.args.args;
        if (row?.uuid) {
            this.choose(row);
        } else {
            this.read('rows', async () => (await this.api.get('stock', { product: product.uuid, limit: 100 })).data.filter((one) => one.kind === 'row' && one.on_hand > 0));
        }
        this.args.guard?.(() =>
            this.to
                ? {
                      title: this.intl.t('pallet.ui.moves.leave-without-moving'),
                      body: this.intl.t('pallet.ui.moves.nothing-has-moved-yet'),
                      accept: this.intl.t('pallet.ui.moves.leave'),
                      cancel: this.intl.t('pallet.ui.moves.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    choose = async (row) => {
        const offer = await this.read('offer', () => this.api.get(`inventories/${row.uuid}/suggest-location`, { limit: 5 }));
        if (offer && !this.isDestroying) {
            this.row = offer.row;
            this.draft = { ...this.draft, quantity: offer.row.available || '', reason: this.intl.t('pallet.ui.moves.relocation') };
        }
    };

    get title() {
        return this.intl.t('pallet.ui.moves.move-name', { name: this.row?.product ?? this.args.args.product?.name ?? '' });
    }

    get sub() {
        const { row } = this;
        return row
            ? [this.intl.t('pallet.ui.moves.within-name', { name: row.warehouse }), row.sku, row.lot && this.intl.t('pallet.ui.moves.lot-lot', { lot: row.lot })].filter(Boolean).join(' · ')
            : null;
    }

    get reasons() {
        return [
            this.intl.t('pallet.ui.moves.relocation'),
            this.intl.t('pallet.ui.moves.consolidation'),
            this.intl.t('pallet.ui.moves.replenish-pick-face'),
            this.intl.t('pallet.ui.moves.damage-area'),
        ];
    }

    get most() {
        return this.draft.holds ? this.row.quantity : this.row.available;
    }

    get places() {
        return { warehouse: this.row?.warehouse_uuid };
    }

    binName = (bin) => bin.bin_number ?? bin.name ?? bin.public_id;

    setTo = (place) => {
        this.to = place;
        this.allowed = [];
        this.error = null;
        this.preview();
    };

    didPut(field, key, value) {
        if (key === 'holds' && !value) {
            this.draft = { ...this.draft, quantity: Math.min(Number(this.draft.quantity) || 0, this.row.available) || '' };
        }
        if (key !== 'reason') {
            this.preview();
        }
    }

    setHolds = (holds) => this.put('draft', 'holds', holds);

    get quantity() {
        return Number(this.draft.quantity) || 0;
    }

    get isOver() {
        return this.quantity > this.most;
    }

    get payload() {
        return {
            rows: [{ inventory: this.row.uuid, to: this.to.uuid, quantity: this.quantity }],
            reason: this.draft.reason || null,
            move_reservations: this.draft.holds,
            allow: this.allowed,
        };
    }

    preview() {
        this.look = null;
        if (this.to && this.quantity > 0 && !this.isOver) {
            this.read('look', () => this.api.post('inventories/move', { ...this.payload, dry_run: true }));
        }
    }

    scanned = async (event) => {
        if (event.key !== 'Enter' || !this.code.trim()) {
            return;
        }
        event.preventDefault();
        const found = await this.act('scan', () => this.api.get('scan', { code: this.code.trim(), warehouse: this.row.warehouse_uuid }));
        if (found?.kind === 'location') {
            this.code = '';
            this.setTo(found.record);
        } else if (found) {
            this.error = found.message ?? this.intl.t('pallet.ui.moves.that-is-not-a-location');
        }
    };

    get line() {
        return this.look?.rows[0];
    }

    get fill() {
        const { line } = this;
        return line?.capacity ? Math.round((line.to_after / line.capacity) * 100) : null;
    }

    get fillCell() {
        return { bar: this.fill, barTone: this.fill > 100 ? 'pk-crit' : this.fill > 90 ? 'pk-warn' : '', text: this.f.pct(this.fill) };
    }

    get issues() {
        return (this.look?.issues ?? []).filter((issue) => issue.level === 'stop' || !this.allowed.includes(issue.kind));
    }

    allow = (issue) => {
        this.allowed = [...this.allowed, issue.kind];
    };

    startTransfer = () => {
        const { row } = this;
        this.args.close();
        transfer(this.flow, {
            product: { uuid: row.product_uuid, public_id: row.product_id, name: row.product, sku: row.sku },
            quantity: row.available,
            from: { uuid: row.warehouse_uuid, name: row.warehouse },
        });
    };

    save = async () => {
        const { row, quantity, to, api, flow } = this;
        const answer = await this.act('save', () => api.post('inventories/move', this.payload));
        if (!answer) {
            return;
        }
        api.changed('stock', 'locations');
        const undone = this.intl.t('pallet.ui.moves.put-back-as-it-was');
        flow.toast({
            text: this.intl.t('pallet.ui.moves.moved-count-name-to-place', { count: this.f.num(quantity), name: row.product, place: this.binName(to) }),
            action: {
                label: this.intl.t('pallet.ui.moves.undo'),
                fn: () =>
                    api
                        .post(`change-sets/${answer.change_set.id}/undo`)
                        .then(() => {
                            api.changed('stock', 'locations');
                            flow.toast({ text: undone });
                        })
                        .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' })),
            },
        });
        this.args.close(answer);
    };
}
