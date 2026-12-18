import { tracked } from '@glimmer/tracking';
import PkComponent from '../utils/pk-component';

/** The filter editor of a list: rows of field, operator and value, how many would match, Apply and Save as view. */
export default class PkFiltersComponent extends PkComponent {
    @tracked rows = this.initial();
    @tracked count = null;
    #next = 100;
    #timer = null;

    constructor() {
        super(...arguments);
        this.recount();
    }

    initial() {
        const { filters, fields } = this.args.list;
        return (filters.length ? filters : [this.blank(fields[0])]).map((filter, index) => ({ ...filter, id: index + 1 }));
    }

    get fields() {
        return this.args.list.fields;
    }

    get unused() {
        return this.fields.filter((field) => !this.rows.some((row) => row.field === field.key));
    }

    get ready() {
        return this.rows.filter((row) => row.value !== '' && row.value !== null && row.value !== undefined).map(({ field, op, value, text }) => ({ field, op, value, text }));
    }

    get editors() {
        return this.rows.map((row) => {
            const field = this.fields.find((candidate) => candidate.key === row.field);
            return { ...row, spec: field, ops: field.ops ?? [{ id: 'is', label: this.intl.t('pallet.ui.kit.is') }] };
        });
    }

    blank(field) {
        const op = field.ops?.[0]?.id ?? 'is';
        const first = field.type === 'select' ? field.options[0] : null;
        return { field: field.key, op, value: first?.value ?? '', text: first?.label };
    }

    add = (field) => {
        this.rows = [...this.rows, { id: ++this.#next, ...this.blank(field) }];
        this.recount();
    };

    addNext = () => this.unused.length && this.add(this.unused[0]);

    remove = (row) => {
        this.rows = this.rows.filter((candidate) => candidate.id !== row.id);
        this.recount();
    };

    patch(row, values) {
        this.rows = this.rows.map((candidate) => (candidate.id === row.id ? { ...candidate, ...values } : candidate));
        this.recount();
    }

    setField = (row, event) => this.patch(row, this.blank(this.fields.find((field) => field.key === event.target.value)));
    setOp = (row, event) => this.patch(row, { op: event.target.value });
    setValue = (row, event) => {
        const { value } = event.target;
        const option = row.spec.options?.find((candidate) => String(candidate.value) === value);
        this.patch(row, { value, text: option?.label ?? (row.spec.type === 'date' && value ? this.f.fullDate(value) : value) });
    };
    /** A money filter keeps its value as the amount in major units, as saved views already hold it; the field speaks stored amounts. */
    amountOf = (row) => this.f.toMinor(row.value);
    setMoney = (row, amount) => this.patch(row, amount === null ? { value: '', text: '' } : { value: this.f.toMajor(amount), text: this.f.money(amount) });
    setPick = (row, record) => this.patch(row, { value: record ? (record.uuid ?? record.id) : '', text: record?.name, record });

    clear = () => {
        this.rows = [];
        this.recount();
    };

    recount() {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => {
            if (!this.isDestroying) {
                this.read('count', () => this.args.list.countFor(this.ready));
                this.args.place?.();
            }
        }, 200);
    }

    apply = () => {
        this.args.list.setFilters(this.ready);
        this.args.close();
    };

    save = () => {
        this.args.close();
        this.args.list.saveView(this.ready);
    };
}
