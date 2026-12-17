import PkDocRoute from '../../../utils/pk-doc-route';

export default class OperationsTransfersDetailsRoute extends PkDocRoute {
    path = 'transfers';

    nameOf(record) {
        return record.number;
    }
}
