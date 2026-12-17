import BinLocationMoveComponent from './move';

/** Everything in a location to one other, and the empty one retired: the move flow with those two choices made. */
export default class BinLocationMergeComponent extends BinLocationMoveComponent {
    get isMerge() {
        return true;
    }
}
