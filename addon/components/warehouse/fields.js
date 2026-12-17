import PkComponent, { tracked } from '../../utils/pk-component';

const BLANK = { label: '', type: 'text', options: '', required: false };

/** The company’s own fields on warehouses: one more, or one gone with its values. `{ fields, onChange }` */
export default class WarehouseFieldsComponent extends PkComponent {
    @tracked fields = this.args.args.fields ?? [];
    @tracked draft = BLANK;

    get types() {
        return [
            { id: 'text', name: this.intl.t('pallet.ui.warehouseform.text') },
            { id: 'number', name: this.intl.t('pallet.ui.warehouseform.number') },
            { id: 'date', name: this.intl.t('pallet.ui.warehouseform.date') },
            { id: 'select', name: this.intl.t('pallet.ui.warehouseform.one-of-a-list') },
            { id: 'boolean', name: this.intl.t('pallet.ui.warehouseform.yes-or-no') },
        ];
    }

    typeName = (id) => this.types.find((type) => type.id === id)?.name ?? id;

    take(body) {
        if (body) {
            this.fields = body.fields;
            this.args.args.onChange?.(body.fields);
        }
        return Boolean(body);
    }

    add = async () => {
        const { options, ...draft } = this.draft;
        if (this.take(await this.act('add', () => this.api.post('warehouses/fields', { ...draft, options: options.split(',') })))) {
            this.draft = BLANK;
        }
    };

    remove = async (field) => {
        if (
            await this.flow.confirm({
                title: this.intl.t('pallet.ui.warehouseform.delete-the-field-name', { name: field.label }),
                body: this.intl.t('pallet.ui.warehouseform.it-leaves-every-warehouse-with-the'),
                accept: this.intl.t('pallet.ui.warehouseform.delete-field'),
                danger: true,
                icon: 'trash',
            })
        ) {
            this.take(await this.act('remove', () => this.api.delete(`warehouses/fields/${field.uuid}`)));
        }
    };
}
