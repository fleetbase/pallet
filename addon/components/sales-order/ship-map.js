import PkComponent from '../../utils/pk-component';
import { getOwner } from '@ember/application';
import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';

/** Where a delivery starts and ends, with the straight line between: Fleet-Ops plans the road. `@ends` [{ id, name, note, point }]. */
export default class SalesOrderShipMapComponent extends PkComponent {
    constructor() {
        super(...arguments);
        registerThemedTileLayer(getOwner(this));
    }

    get placed() {
        return this.args.ends.filter((end) => end.point).map((end) => ({ ...end, at: [end.point.lat, end.point.lng], icon: this.iconFor(end) }));
    }

    get missing() {
        return this.args.ends.filter((end) => !end.point);
    }

    get line() {
        return this.placed.length === 2 ? this.placed.map((end) => end.at) : null;
    }

    get centre() {
        return this.placed[0]?.at ?? [0, 0];
    }

    iconFor({ id, name, note }) {
        const pin = document.createElement('span');
        pin.className = `pk-ful-pin ${id === 'to' ? 'pk-on' : ''}`;
        const card = document.createElement('span');
        const lead = document.createElement('b');
        lead.textContent = name;
        const under = document.createElement('i');
        under.textContent = note;
        card.append(lead, under);
        pin.append(card, document.createElement('em'));
        return window.L?.divIcon({ html: pin, className: 'pk-ful-pin-box', iconSize: [0, 0], iconAnchor: [0, 0] });
    }

    ready = ({ target }) =>
        setTimeout(() => {
            if (!this.isDestroying) {
                target.invalidateSize();
                this.line && target.fitBounds(this.line, { paddingTopLeft: [70, 64], paddingBottomRight: [70, 20] });
            }
        }, 250);
}
