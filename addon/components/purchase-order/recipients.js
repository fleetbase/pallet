import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';

/** Email addresses as chips: type one and press Enter, comma or Tab. `@value` is the list, `@onChange(list)`, `@name(address)` may word one. */
export default class PurchaseOrderRecipientsComponent extends Component {
    @tracked typed = '';

    get chips() {
        return this.args.value.map((address) => ({ address, text: this.args.name?.(address) ?? address }));
    }

    type = (event) => {
        this.typed = event.target.value;
    };

    take = () => {
        const added = this.typed
            .split(/[,;\s]+/)
            .map((address) => address.trim())
            .filter((address) => address && !this.args.value.includes(address));
        this.typed = '';
        added.length && this.args.onChange([...this.args.value, ...added]);
    };

    drop = (address) => this.args.onChange(this.args.value.filter((one) => one !== address));

    onKeydown = (event) => {
        if (['Enter', ','].includes(event.key) && this.typed.trim()) {
            event.preventDefault();
            this.take();
        } else if (event.key === 'Enter') {
            event.preventDefault();
        } else if (event.key === 'Backspace' && !this.typed && this.args.value.length) {
            this.drop(this.args.value[this.args.value.length - 1]);
        }
    };
}
