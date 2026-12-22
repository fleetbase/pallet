import PkComponent from '../utils/pk-component';

/** The question `pallet-flow.confirm` asks. */
export default class PkConfirmComponent extends PkComponent {
    get question() {
        return this.args.args;
    }

    yes = () => this.args.close(true);
}
