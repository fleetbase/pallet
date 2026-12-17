import PkComponent from '../../utils/pk-component';

/** Leaving with edits: what would be lost, and save, stay or throw them away. Closes with true when it may go. */
export default class ProductLeaveComponent extends PkComponent {
    get options() {
        return this.args.args;
    }

    discard = () => this.args.close(true);

    save = async () => {
        if (await this.act('save', () => this.options.save())) {
            this.args.close(true);
        }
    };
}
