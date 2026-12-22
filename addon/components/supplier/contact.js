import PkComponent, { tracked } from '../../utils/pk-component';

/** One person at a supplier. `@args`: `supplier`, and `index` of the one to change. */
export default class SupplierContactComponent extends PkComponent {
    @tracked draft = { name: '', role: '', email: '', phone: '', gets_pos: !this.people.length, ...clean(this.people[this.args.args.index]) };

    get people() {
        return this.args.args.supplier.contacts;
    }

    get isNew() {
        return this.args.args.index === undefined;
    }

    get isReady() {
        const { name, email } = this.draft;
        return Boolean(name.trim() || email.trim()) && (!email.trim() || /^\S+@\S+\.\S+$/.test(email.trim()));
    }

    flip = () => this.put('draft', 'gets_pos', !this.draft.gets_pos);

    save = async (event) => {
        event.preventDefault();
        const { supplier, index } = this.args.args;
        const draft = { ...this.draft, gets_pos: this.draft.gets_pos && Boolean(this.draft.email.trim()) };
        const contacts = this.isNew ? [...this.people, draft] : this.people.map((person, at) => (at === index ? draft : person));
        if (await this.act('save', () => this.api.put(`suppliers/${supplier.uuid}/document`, { supplier: { contacts } }))) {
            this.api.changed('suppliers');
            this.args.close(true);
        }
    };
}

/** Without nulls, which a field shows as text. */
function clean(person) {
    return person ? Object.fromEntries(Object.entries(person).map(([key, value]) => [key, value ?? ''])) : {};
}
