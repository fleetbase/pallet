import PkComponent from '../utils/pk-component';
import { CUSTOM_FIELD_KINDS } from './pk-custom-fields';

/**
 * The platform's custom fields manager for Pallet's records, in a dialog: groups and fields are made, changed
 * and removed there, by the platform's own endpoints. `{ for }` names the kind the person came from, shown first.
 */
export default class PkCustomFieldsManageComponent extends PkComponent {
    get subjects() {
        const labels = { product: this.intl.t('pallet.ui.kit.product'), warehouse: this.intl.t('pallet.ui.kit.warehouse') };
        const first = this.args.args?.for;
        return Object.entries(CUSTOM_FIELD_KINDS)
            .sort(([one], [other]) => Number(other === first) - Number(one === first))
            .map(([id, kind]) => ({ model: kind.model, type: kind.type, label: labels[id], groups: [] }));
    }
}
