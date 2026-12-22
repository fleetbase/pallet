import PkComponent from '../../utils/pk-component';
import Selling from '../../utils/selling';

/** What each status of a sales order means for the next step, behind the mark in the Status column. */
export default class SalesOrderLegendComponent extends PkComponent {
    selling = new Selling(this);

    get rows() {
        return [
            ['to_allocate', this.intl.t('pallet.ui.selling.allocate-stock')],
            ['backordered', this.intl.t('pallet.ui.selling.decide-ship-part-wait-substitute')],
            ['part_allocated', this.intl.t('pallet.ui.selling.pick-what-is-allocated')],
            ['ready', this.intl.t('pallet.ui.selling.add-to-a-wave')],
            ['picking', this.intl.t('pallet.ui.selling.finish-the-pick-list')],
            ['to_pack', this.intl.t('pallet.ui.selling.pack')],
            ['packed', this.intl.t('pallet.ui.selling.ship-or-hand-to-fleet-ops')],
            ['shipped', this.intl.t('pallet.ui.selling.track-to-delivery')],
            ['out_for_delivery', this.intl.t('pallet.ui.selling.wait-for-proof-of-delivery')],
            ['delivered', this.intl.t('pallet.ui.selling.done-returns-stay-open')],
        ].map(([status, next]) => ({ ...this.selling.badge({ status, short: 0 }), next }));
    }
}
