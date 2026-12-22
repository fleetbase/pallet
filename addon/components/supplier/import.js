import PkComponent, { tracked } from '../../utils/pk-component';
import { countryName } from '../../utils/supplier';

/** Suppliers from a spreadsheet: its first row names the columns, and every row is shown before anything is written. */
export default class SupplierImportComponent extends PkComponent {
    @tracked plan = null;
    @tracked isOver = false;
    file = null;

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    out = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.look(event.dataTransfer.files[0]);
    };

    choose = (event) => {
        this.look(event.target.files[0]);
        event.target.value = '';
    };

    look = async (file) => {
        if (file) {
            this.file = file;
            this.plan = (await this.act('look', () => this.api.upload('suppliers/import', file))) ?? null;
        }
    };

    countryOf = (code) => countryName(code) ?? '—';
    toneOf = (result) => ({ new: 'pk-ok', changed: 'pk-info' })[result] ?? 'pk-crit';

    get ready() {
        const { counts } = this.plan ?? {};
        return counts ? counts.new + counts.changed : 0;
    }

    get ignored() {
        return this.plan?.ignored.length ? this.intl.t('pallet.ui.suppliers.not-used-columns', { columns: this.plan.ignored.join(', ') }) : null;
    }

    back = () => {
        this.plan = null;
        this.error = null;
    };

    apply = async () => {
        const done = await this.act('apply', () => this.api.upload('suppliers/import', this.file, { apply: 1 }));
        if (done) {
            this.api.changed('suppliers');
            this.flow.toast(this.intl.t('pallet.ui.suppliers.fresh-added-changed-changed', { fresh: done.counts.new, changed: done.counts.changed }));
            this.args.close(true);
        }
    };
}
