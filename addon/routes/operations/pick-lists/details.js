import PkDocRoute from '../../../utils/pk-doc-route';

export default class OperationsPickListsDetailsRoute extends PkDocRoute {
    path = 'picking/lists';

    nameOf(record) {
        return record.number;
    }
}
