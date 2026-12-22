import PkComponent from '../../utils/pk-component';

/** What allocating several orders did. `@args`: `answer` from the server, and `onWave` when a wave was asked for too. */
export default class SalesOrderAllocatedComponent extends PkComponent {
    get answer() {
        return this.args.args.answer;
    }

    get isClean() {
        return !this.answer.failed.length && !this.answer.short;
    }

    toWave = () => {
        this.args.close(true);
        this.args.args.onWave();
    };
}
