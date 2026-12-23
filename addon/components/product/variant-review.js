import PkComponent, { tracked } from '../../utils/pk-component';

/** Every change in the variant sheet, old → new, before it is saved; what would be refused, and what the product could hold instead. */
export default class ProductVariantReviewComponent extends PkComponent {
    @tracked lifted = [];

    get sheet() {
        return this.args.args.sheet;
    }

    get changes() {
        return this.sheet.changes.map((change) => (this.lifted.includes(change.field) ? { ...change, to: this.intl.t('pallet.ui.variants.inherits-value', { value: change.to }) } : change));
    }

    get problems() {
        return this.sheet.problems;
    }

    get variants() {
        return new Set(this.changes.map((change) => change.uuid)).size;
    }

    get count() {
        return this.changes.filter((change) => !change.problem).length;
    }

    get lifts() {
        return this.sheet.lifts.map((lift) => ({ ...lift, isOn: this.lifted.includes(lift.field) }));
    }

    toggleLift = (lift) => {
        this.lifted = lift.isOn ? this.lifted.filter((field) => field !== lift.field) : [...this.lifted, lift.field];
    };

    drop = () => {
        this.sheet.dropBad();
        if (!this.sheet.changes.length) {
            this.args.close();
        }
    };

    fix = (problem) => this.act('fix', () => this.sheet.fix(problem));

    save = async () => {
        if (await this.act('save', () => this.sheet.save(this.lifted))) {
            this.args.close(true);
        }
    };
}
