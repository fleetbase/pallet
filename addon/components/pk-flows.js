import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/**
 * `<PkFlows />` — draws what `pallet-flow` opened: each sheet or dialog over a scrim, newest on top, and the toasts.
 * It sits once, in the application template.
 */
export default class PkFlowsComponent extends Component {
    @service('pallet-flow') flow;

    isTop = (entry) => this.flow.entries[this.flow.entries.length - 1] === entry;

    dismiss = (toast) => this.flow.dismiss(toast.id);

    run = (toast) => {
        this.flow.dismiss(toast.id);
        toast.action.fn();
    };
}
