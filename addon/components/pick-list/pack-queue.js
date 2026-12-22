import PkDocBase from '../../utils/pk-doc';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { fulfilSettings } from '../../utils/pk-open';

const KEY = 'pallet-pack-station';

/** Where this browser packs; each station keeps its own. */
export const stationHere = () => {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
};

/** The orders that wait to be packed. Scanning a tote or an order opens it. */
export default class PickListPackQueueComponent extends PkDocBase {
    icon = 'box';
    topic = 'packing';
    alsoOn = ['picks', 'sales-orders', 'settings'];
    words = new FulfilWords(this.intl);

    @tracked code = '';
    @tracked unknown = null;
    @tracked station = stationHere();

    async load() {
        await Promise.resolve();
        await this.read('record', () => this.api.get('packing'));
    }

    get here() {
        return this.record?.stations.includes(this.station) ? this.station : null;
    }

    get rows() {
        return (this.record?.data ?? []).map((order) => ({ ...order, from: order.totes.join(', '), by: this.words.delivery(order.delivery) }));
    }

    setStation = (event) => {
        this.station = event.target.value || null;
        this.station ? localStorage.setItem(KEY, this.station) : localStorage.removeItem(KEY);
    };

    open = (order) => this.openRoute('operations.pack', order.id);

    enter = async (event) => {
        event.preventDefault();
        const code = this.code.trim();
        if (!code) {
            return;
        }
        const found = await this.act('scan', () => this.api.post('packing/scan', { code }));
        this.code = '';
        this.unknown = found?.result === 'unknown' ? code : null;
        if (found?.id) {
            this.open(found);
        }
    };

    settings = () => fulfilSettings(this.flow);
}
