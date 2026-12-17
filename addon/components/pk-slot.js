import PkComponent from '../utils/pk-component';

/** A named place other extensions may fill: `<PkSlot @resource="product" @name="edit" @subject={{this.product}} />`. Draws nothing without them. */
export default class PkSlotComponent extends PkComponent {
    get components() {
        return this.extensions.slot(this.args.resource, this.args.name);
    }
}
