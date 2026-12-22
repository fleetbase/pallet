import PkComponent from '../../utils/pk-component';

/** The people at a supplier, and which of them purchase orders go to. */
export default class SupplierContactsComponent extends PkComponent {
    get record() {
        return this.args.doc.record;
    }

    get people() {
        return this.record.contacts;
    }

    save = async (contacts) => {
        if (await this.act('contacts', () => this.api.put(`suppliers/${this.record.uuid}/document`, { supplier: { contacts } }))) {
            this.api.changed('suppliers');
        }
    };

    add = () => this.flow.dialog('supplier/contact', { supplier: this.record }, { width: 520 });
    edit = (index) => this.flow.dialog('supplier/contact', { supplier: this.record, index }, { width: 520 });
    flip = (index) => this.save(this.people.map((person, at) => (at === index ? { ...person, gets_pos: !person.gets_pos } : person)));

    remove = async (index) => {
        const { name, email } = this.people[index];
        if (
            await this.flow.confirm({
                title: this.intl.t('pallet.ui.suppliers.remove-name', { name: name ?? email }),
                body: this.intl.t('pallet.ui.suppliers.pos-already-sent-to-them-stay'),
                accept: this.intl.t('pallet.ui.suppliers.remove'),
                danger: true,
            })
        ) {
            this.save(this.people.filter((person, at) => at !== index));
        }
    };
}
