import PkComponent, { tracked } from '../../utils/pk-component';
import HoldWords from '../../utils/hold-words';

/** Lets several holds go for one reason. Each is released on its own, so one that cannot go does not stop the rest. */
export default class InventoryHoldReleaseManyComponent extends PkComponent {
    words = new HoldWords(this.intl);
    @tracked reason = '';
    @tracked failed = [];

    get rows() {
        return this.args.args.rows;
    }

    get units() {
        return this.f.num(this.rows.reduce((sum, row) => sum + row.quantity, 0));
    }

    release = async () => {
        const done = await this.act('release', () => this.api.post('holds/release', { ids: this.rows.map((row) => row.uuid), reason: this.reason }));
        if (!done) {
            return;
        }
        this.api.changed('holds', 'stock', 'locations', 'products');
        this.flow.toast({ text: this.intl.t('pallet.ui.reservations.n-reservations-released-freed-units-back', { n: done.released, freed: this.f.num(done.freed) }) });
        if (done.failed.length) {
            this.failed = done.failed;
        } else {
            this.args.close(done);
        }
    };
}
