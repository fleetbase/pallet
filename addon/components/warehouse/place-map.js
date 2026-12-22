import PkComponent, { tracked } from '../../utils/pk-component';
import { getOwner } from '@ember/application';
import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';

/**
 * A small map of one place. `@point` is `{ lat, lng }` or null, `@note` what to say while there is none; with `@onMove`
 * the pin can be dragged, or put down by a click.
 */
export default class WarehousePlaceMapComponent extends PkComponent {
    @tracked leaflet = null;

    constructor() {
        super(...arguments);
        registerThemedTileLayer(getOwner(this));
    }

    get at() {
        const { point } = this.args;
        return point ? [point.lat, point.lng] : null;
    }

    get icon() {
        const pin = document.createElement('span');
        pin.className = 'pk-wh-pin';
        return window.L?.divIcon({ html: pin, className: 'pk-wh-pin-box', iconSize: [18, 18], iconAnchor: [9, 9] });
    }

    get zoom() {
        return this.args.point ? 14 : 4;
    }

    ready = ({ target }) => {
        this.leaflet = target;
        setTimeout(() => !this.isDestroying && target.invalidateSize(), 250);
    };

    /** A new address moves the map; dragging the pin does not. */
    follow = () => {
        if (this.leaflet && this.at && !this.leaflet.getBounds().pad(-0.1).contains(this.at)) {
            this.leaflet.setView(this.at, Math.max(this.leaflet.getZoom(), 14));
        }
    };

    moved = (event) => this.tell(event.target.getLatLng());
    clicked = (event) => this.args.onMove && this.tell(event.latlng);

    tell({ lat, lng }) {
        this.args.onMove({ lat: Number(lat.toFixed(6)), lng: Number(lng.toFixed(6)) });
    }
}
