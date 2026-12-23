import PkComponent from '../utils/pk-component';

/**
 * A place only one carrier's extension fills: `<PkCarrierSlot @carrier="its-key" @name="ship" @subject={{…}} @with={{…}} />`.
 * The extension registers under `pallet:carrier` with the key of its driver (see `services/pallet-extensions.js`).
 * Draws nothing when that carrier has nothing for the place.
 */
export default class PkCarrierSlotComponent extends PkComponent {
    get components() {
        const { carrier, name } = this.args;
        return this.extensions
            .for('carrier')
            .filter((contribution) => contribution.key === carrier)
            .map((contribution) => contribution.slots?.[name])
            .filter(Boolean);
    }
}
