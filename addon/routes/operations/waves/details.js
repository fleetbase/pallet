import PkDocRoute from '../../../utils/pk-doc-route';

export default class OperationsWavesDetailsRoute extends PkDocRoute {
    path = 'picking/waves';

    nameOf(record) {
        return record.number;
    }
}
