import PkDocRoute from '../../../utils/pk-doc-route';

/** The pick screen: one stop at a time, scan first. */
export default class OperationsPickListsPickRoute extends PkDocRoute {
    path = 'picking/lists';

    nameOf(record) {
        return record.number;
    }
}
