import PkComponent, { tracked } from '../../utils/pk-component';

/** The company's own product fields: what there are, one more, and taking one away with its values. */
export default class ProductCustomFieldsComponent extends PkComponent {
    @tracked fields = this.args.args.fields ?? [];
    @tracked draft = this.blank;

    get blank() {
        return { label: '', type: 'text', options: '', required: false };
    }

    get types() {
        return [
            { id: 'text', name: this.intl.t('pallet.ui.productedit.text') },
            { id: 'number', name: this.intl.t('pallet.ui.productedit.number') },
            { id: 'date', name: this.intl.t('pallet.ui.productedit.date') },
            { id: 'select', name: this.intl.t('pallet.ui.productedit.one-of-a-list') },
            { id: 'boolean', name: this.intl.t('pallet.ui.productedit.yes-or-no') },
        ];
    }

    typeName = (id) => this.types.find((type) => type.id === id)?.name ?? id;

    add = async () => {
        const { label, type, options, required } = this.draft;
        const done = await this.act('add', () => this.api.post('products/fields', { label, type, required, options: options.split(',') }));
        if (done) {
            this.fields = done.fields;
            this.draft = this.blank;
        }
    };

    remove = async (field) => {
        const agreed = await this.flow.confirm({
            title: this.intl.t('pallet.ui.productedit.delete-the-field-name', { name: field.label }),
            body: this.intl.t('pallet.ui.productedit.it-leaves-every-product-with-the'),
            accept: this.intl.t('pallet.ui.productedit.delete-field'),
            danger: true,
            icon: 'trash',
        });
        if (agreed) {
            const done = await this.act('remove', () => this.api.delete(`products/fields/${field.uuid}`));
            if (done) {
                this.fields = done.fields;
            }
        }
    };
}
