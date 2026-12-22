import PkComponent, { tracked } from '../../utils/pk-component';

/** The one question a change to many products needs: which tags, supplier, reorder point or tracking. */
export default class ProductBulkAskComponent extends PkComponent {
    @tracked draft = { add: '', remove: [], supplier: null, point: '', quantity: '', flag: 'is_lot_tracked', value: 'on' };

    get kind() {
        return this.args.args.kind;
    }

    get title() {
        return {
            tags: this.intl.t('pallet.ui.products.add-or-remove-tags'),
            supplier: this.intl.t('pallet.ui.products.set-supplier'),
            reorder: this.intl.t('pallet.ui.products.set-reorder-point'),
            tracking: this.intl.t('pallet.ui.products.set-tracking'),
        }[this.kind];
    }

    get flags() {
        return [
            { id: 'is_lot_tracked', label: this.intl.t('pallet.ui.products.lots') },
            { id: 'is_serialized', label: this.intl.t('pallet.ui.products.serial-numbers') },
            { id: 'is_perishable', label: this.intl.t('pallet.ui.products.perishable') },
            { id: 'requires_quality_check', label: this.intl.t('pallet.ui.products.quality-check-on-receipt') },
        ];
    }

    toggleTag = (tag) => {
        const { remove } = this.draft;
        this.put('draft', 'remove', remove.includes(tag) ? remove.filter((other) => other !== tag) : [...remove, tag]);
    };

    get answer() {
        const { draft } = this;
        switch (this.kind) {
            case 'tags': {
                const add = draft.add
                    .split(',')
                    .map((tag) => tag.trim())
                    .filter(Boolean);
                return add.length || draft.remove.length ? { changes: { tags: { add, remove: draft.remove } }, label: this.intl.t('pallet.ui.products.tags-changed') } : null;
            }
            case 'supplier':
                return draft.supplier
                    ? { changes: { supplier_uuid: draft.supplier.uuid }, label: this.intl.t('pallet.ui.products.supplier-set-to-name', { name: draft.supplier.name }) }
                    : null;
            case 'reorder':
                return draft.point === ''
                    ? null
                    : {
                          changes: { reorder_point: Number(draft.point), ...(draft.quantity === '' ? {} : { reorder_quantity: Number(draft.quantity) }) },
                          label: this.intl.t('pallet.ui.products.reorder-point-set-to-point', { point: draft.point }),
                      };
            default:
                return {
                    changes: { tracking: { [draft.flag]: draft.value === 'on' } },
                    label: this.intl.t('pallet.ui.products.flag-turned-state', {
                        flag: this.flags.find((flag) => flag.id === draft.flag).label,
                        state: draft.value === 'on' ? this.intl.t('pallet.ui.products.on') : this.intl.t('pallet.ui.products.off'),
                    }),
                };
        }
    }

    save = (event) => {
        event.preventDefault();
        if (this.answer) {
            this.args.close(this.answer);
        }
    };
}
