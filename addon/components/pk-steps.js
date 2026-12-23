import Component from '@glimmer/component';

/**
 * The steps of a flow. `@steps` is the labels in order, `@at` the one being worked on (from 0); the ones before it are
 * done. `@onGo(index)` makes the done ones buttons.
 */
export default class PkStepsComponent extends Component {
    get steps() {
        const at = Number(this.args.at ?? 0);
        return (this.args.steps ?? []).map((label, index) => ({
            label,
            index,
            isFirst: index === 0,
            isDone: index < at || (this.args.allDone && index <= at),
            isOn: index === at && !this.args.allDone,
        }));
    }

    go = (step) => this.args.onGo?.(step.index);
}
