import PkComponent, { tracked } from '../../utils/pk-component';

/** One approval rule: which orders it is about, and whether they have to be approved. `@args`: `rule` to edit, `body` of the settings. */
export default class PurchaseOrderRuleComponent extends PkComponent {
    @tracked draft = this.from(this.args.args.rule);

    from(rule) {
        return {
            kind: rule?.kind ?? 'total',
            approval: rule?.approval ?? true,
            // stored amounts in the organization's currency; null is no limit
            from: rule?.from || null,
            to: rule?.to || null,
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

    setApproval = (approval) => this.put('draft', 'approval', approval);

    get problem() {
        const [from, to] = [this.draft.from ?? null, this.draft.to ?? null];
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
            from: isFirst ? null : draft.from || null,
            to: isFirst ? null : (draft.to ?? null),
            ...Object.fromEntries(['warehouse_uuid', 'supplier_uuid', 'category_uuid'].filter((key) => draft[key]).map((key) => [key, draft[key]])),
            approval: isFirst || this.draft.approval,
        });
    };
}
