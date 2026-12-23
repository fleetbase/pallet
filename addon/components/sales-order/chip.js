import PkComponent, { tracked } from '../../utils/pk-component';

const TODAY = () => new Date().toLocaleDateString('en-CA');

/**
 * One filter of a list as a chip that always shows: "Channel Any". A press opens what it can be. `@list` is the list,
 * `@field` the key of one of its `fields`; a `dates` field takes a day from and a day to.
 */
export default class SalesOrderChipComponent extends PkComponent {
    @tracked query = '';
    @tracked found = null;

    get list() {
        return this.args.list;
    }

    get field() {
        return this.list.fieldOf(this.args.field);
    }

    get filter() {
        return this.list.filters.find((filter) => filter.field === this.args.field) ?? null;
    }

    get isDates() {
        return this.field.type === 'dates';
    }

    get isPick() {
        return this.field.type === 'pick';
    }

    get options() {
        return this.isPick ? (this.found ?? []).map((row) => ({ value: row.uuid, label: row.name })) : this.field.options;
    }

    get days() {
        return this.filter?.value ?? {};
    }

    open = () => {
        if (this.isPick && !this.found) {
            this.load();
        }
    };

    load = () =>
        this.read('found', async () => {
            const body = await this.api.get(this.field.endpoint, { query: this.query.trim(), limit: 50 });
            return Array.isArray(body) ? body : (body.data ?? Object.values(body).find((value) => Array.isArray(value)) ?? []);
        });

    search = (event) => {
        this.query = event.target.value;
        this.load();
    };

    /** Puts this filter in the list's address in place of the one it had. */
    write(filter) {
        this.list.setFilters([...this.list.filters.filter((one) => one.field !== this.args.field), ...(filter ? [{ field: this.args.field, ...filter }] : [])]);
    }

    pick = (one) => this.write(one && { op: 'is', value: one.value, text: one.label });

    setDay = (key, event) => this.writeDays({ ...this.days, [key]: event.target.value || undefined });

    writeDays = (days) => this.write(days.from || days.to ? { op: 'is', value: days, text: this.wording(days) } : null);

    wording({ from, to }) {
        const { date } = this.f;
        return from && to
            ? from === to
                ? date(from)
                : `${date(from)} – ${date(to)}`
            : from
              ? this.intl.t('pallet.ui.selling.from-date', { date: date(from) })
              : this.intl.t('pallet.ui.selling.until-date', { date: date(to) });
    }

    today = (close) => {
        this.writeDays({ from: TODAY(), to: TODAY() });
        close();
    };

    clear = (close) => {
        this.write(null);
        close();
    };
}
