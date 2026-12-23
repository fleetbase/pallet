import PkComponent from '../utils/pk-component';

/**
 * Draws a component of another extension in Pallet: `<PkExtension @component={{tab.component}} @doc={{this}} />`.
 * It gets `@kit` (Pallet's components), `@host` (this: `api`, `flow`, `f`, `openRoute`) and the arguments given here.
 */
export default class PkExtensionComponent extends PkComponent {}
