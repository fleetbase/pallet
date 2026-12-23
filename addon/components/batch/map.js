import PkComponent from '../../utils/pk-component';
import { getOwner } from '@ember/application';
import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';

/** The warehouses a lot touched. `@pins` is [{ id, name, note, tone, point: { lat, lng } }]; those without a point are named beside the map. */
export default class BatchMapComponent extends PkComponent {
    constructor() {
        super(...arguments);
        registerThemedTileLayer(getOwner(this));
    }

    get placed() {
        return this.args.pins.filter((pin) => pin.point).map((pin) => ({ ...pin, at: [pin.point.lat, pin.point.lng], icon: this.iconFor(pin) }));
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
        setTimeout(() => {
            if (this.isDestroying) {
                return;
            }
            target.invalidateSize();
            if (this.placed.length > 1) {
                target.fitBounds(
                    this.placed.map((pin) => pin.at),
                    { padding: [48, 48] }
                );
            }
        }, 250);
    };
}
