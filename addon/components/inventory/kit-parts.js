import PkComponent from '../../utils/pk-component';

/** What `@quantity` kits take: each component, where it comes from, how much is free and how many kits that allows. `@plan` from `kit-builds/plan`. */
export default class InventoryKitPartsComponent extends PkComponent {
    get lines() {
        return (this.args.plan?.lines ?? []).map((line) => ({ ...line, need: line.per_kit * this.args.quantity, short: Math.max(0, line.per_kit * this.args.quantity - line.free) }));
    }

    get tightest() {
        const { limited_by: least, buildable } = this.args.plan;
        if (!least || buildable >= this.args.quantity) {
            return null;
        }
        const held = least.reserved_for.map((hold) => `${this.f.num(hold.quantity)} ${hold.name}`).join(', ');
        return [this.intl.t('pallet.ui.kits.name-limits-this-to-count-kits', { name: least.name, count: buildable }), held && this.intl.t('pallet.ui.kits.reserved-held', { held })]
            .filter(Boolean)
            .join(' ');
    }
}
