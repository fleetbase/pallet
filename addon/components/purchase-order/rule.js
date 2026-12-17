import PkComponent, { tracked } from '../../utils/pk-component';
import { fromCents, toCents } from '../../utils/purchasing';

/** One approval rule: which orders it is about, and whether they have to be approved. `@args`: `rule` to edit, `body` of the settings. */
export default class PurchaseOrderRuleComponent extends PkComponent {
    @tracked draft = this.from(this.args.args.rule);

    from(rule) {
        return {
            kind: rule?.kind ?? 'total',
            approval: rule?.approval ?? true,
            from: rule?.from ? fromCents(rule.from) : '',
            to: rule?.to ? fromCents(rule.to) : '',
            warehouse_uuid: rule?.warehouse_uuid ?? '',
            supplier_uuid: rule?.supplier_uuid ?? '',
            category_uuid: rule?.category_uuid ?? '',
        };
    }

    get body() {
        return this.args.args.body;
    }

    get isEdit() {
        return Boolean(this.args.args.rule);
    }

    get isFirst() {
        return this.draft.kind === 'first';
    }

    get symbol() {
        return this.f.symbol();
    }

    setApproval = (approval) => this.put('draft', 'approval', approval);

    get problem() {
        const [from, to] = [toCents(this.draft.from), toCents(this.draft.to)];
        if (!this.isFirst && to !== null && to <= (from ?? 0)) {
            return this.intl.t('pallet.ui.purchasing.the-total-has-to-end-above');
        }
        return null;
    }

    save = (event) => {
        event.preventDefault();
        if (this.problem) {
            this.error = this.problem;
            return;
        }
        const { draft, isFirst } = this;
        this.args.close({
            id: this.args.args.rule?.id ?? `new-${Date.now()}`,
            kind: draft.kind,
            from: isFirst ? null : toCents(draft.from) || null,
            to: isFirst ? null : toCents(draft.to),
            ...Object.fromEntries(['warehouse_uuid', 'supplier_uuid', 'category_uuid'].filter((key) => draft[key]).map((key) => [key, draft[key]])),
            approval: isFirst || this.draft.approval,
        });
    };
}
