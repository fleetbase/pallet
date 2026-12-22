import PkDocRoute from '../../../utils/pk-doc-route';

/** The count screen. It reads what it shows itself, so nothing a blind counter should not see passes through here. */
export default class OperationsCycleCountsCountRoute extends PkDocRoute {
    path = 'counts';

    nameOf(record) {
        return record.number;
    }
}
