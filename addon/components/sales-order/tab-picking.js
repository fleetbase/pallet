import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';
import { createPickList } from '../../utils/pk-open';

/** The pick lists an order is on. `@doc` is the sales order's document. */
export default class SalesOrderTabPickingComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked lists = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['picks', 'waves'], this.load);
    }

    load = async () => {
        await Promise.resolve();
        await this.read('lists', () => this.api.get('picking/lists', { order: this.args.doc.id, limit: 50 }).then((body) => body.data ?? body));
    };

    /** An empty list reads as false in a template, so it is asked for here. */
    get isRead() {
        return this.lists !== null;
    }

    get rows() {
        return (this.lists ?? []).map((list) => ({
            ...list,
            zoneName: this.words.zone(list.zone),
            share: list.units ? (list.picked / list.units) * 100 : 0,
            barTone: list.state === 'done' ? 'pk-ok' : list.state === 'short' ? 'pk-warn' : 'pk-info',
            status: this.words.list(list),
        }));
    }

    open = (list) => this.openRoute('operations.pick-lists.details', list.public_id);
    openWave = (list) => this.openRoute('operations.waves.details', list.wave.id);
    create = () => createPickList(this.flow, { order: this.args.doc.record?.uuid }, { onClose: (made) => made && this.api.changed('sales-orders') });
}
