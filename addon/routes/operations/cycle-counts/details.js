import PkDocRoute from '../../../utils/pk-doc-route';

export default class OperationsCycleCountsDetailsRoute extends PkDocRoute {
    path = 'counts';

    nameOf(record) {
        return record.number;
    }
}
