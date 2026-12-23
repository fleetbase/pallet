import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';

/** What of an order is packed and not shipped yet. `@doc` is the sales order's document. */
export default class SalesOrderTabPackingComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked packing = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['packing', 'picks'], this.load);
    }

    load = async () => {
        await Promise.resolve();
        await this.read('packing', () => this.api.get(`packing/${this.args.doc.id}`));
    };

    get cartons() {
        return (this.packing?.cartons ?? [])
            .filter((carton) => !carton.shipment)
            .map((carton) => ({
                ...carton,
                boxName: carton.box.name ?? this.intl.t('pallet.ui.fulfil.own-packaging'),
                size: this.words.size(carton.box) ?? '—',
                weightText: this.words.weight(carton.weight),
                state:
                    carton.status === 'open'
                        ? { text: this.intl.t('pallet.ui.fulfil.open'), tone: 'pk-info', dot: true }
                        : { text: this.intl.t('pallet.ui.fulfil.closed'), tone: 'pk-ok', dot: true },
            }));
    }

    get hasWork() {
        return Boolean(this.packing?.picked);
    }

    get summary() {
        const { packing, f } = this;
        return packing.status === 'finished'
            ? [this.intl.t('pallet.ui.fulfil.packed-at', { at: f.when(packing.finished_at) }), packing.finished_by].filter(Boolean).join(' · ')
            : [this.intl.t('pallet.ui.fulfil.n-of-all-packed', { n: f.num(packing.packed), all: f.num(packing.picked) }), packing.station].filter(Boolean).join(' · ');
    }

    open = () => this.openRoute('operations.pack', this.args.doc.id);
}
