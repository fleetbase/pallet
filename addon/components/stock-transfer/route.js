import PkComponent, { tracked } from '../../utils/pk-component';
import { getOwner } from '@ember/application';
import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';

/** The two warehouses of a transfer on a map with the way between them. Says which one has no address when one has none. */
export default class StockTransferRouteComponent extends PkComponent {
    @tracked leaflet = null;

    constructor() {
        super(...arguments);
        registerThemedTileLayer(getOwner(this));
    }

    get ends() {
        const { points, from, to, shipped, eta_at: eta } = this.args.record;
        const n = this.f.num(shipped);
        return [
            { id: 'from', name: from?.name, point: points.from, tone: 'pk-ctl-out', note: this.intl.t('pallet.ui.transfers.n-in-transit-out', { n }) },
            {
                id: 'to',
                name: to?.name,
                point: points.to,
                tone: 'pk-ctl-in',
                note: [this.intl.t('pallet.ui.transfers.n-in-transit-in', { n }), eta && this.intl.t('pallet.ui.transfers.eta-at', { at: this.f.when(eta) })].filter(Boolean).join(' · '),
            },
        ].map((end) => ({ ...end, at: end.point ? [end.point.lat, end.point.lng] : null, icon: end.point ? this.iconFor(end) : null }));
    }

    get placed() {
        return this.ends.filter((end) => end.at);
    }

    get line() {
        return this.placed.length === 2 ? this.placed.map((end) => end.at) : null;
    }

    get missing() {
        return this.ends.filter((end) => !end.at).map((end) => end.name);
    }

    get centre() {
        return this.placed[0]?.at ?? [12, 105];
    }

    iconFor({ tone }) {
        const pin = document.createElement('span');
        pin.className = `pk-ctl-pin ${tone}`;
        return window.L?.divIcon({ html: pin, className: 'pk-ctl-pin-box', iconSize: [18, 18], iconAnchor: [9, 9] });
    }

    ready = ({ target }) => {
        this.leaflet = target;
        setTimeout(() => {
            if (this.isDestroying) {
                return;
            }
            target.invalidateSize();
            if (this.line) {
                target.fitBounds(this.line, { padding: [48, 48] });
            }
        }, 250);
    };
}
