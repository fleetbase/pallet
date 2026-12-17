import PkDocRoute from '../../utils/pk-doc-route';

/** One order on the pack station. */
export default class OperationsPackRoute extends PkDocRoute {
    path = 'packing';

    nameOf(record) {
        return record.order.number;
    }
}
