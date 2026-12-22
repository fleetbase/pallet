import PkListBase from '../../utils/pk-list';
import Sourcing, { TYPES, countryName } from '../../utils/supplier';

/** Who you buy from: their terms, how they deliver and what is open with them. */
export default class SupplierListComponent extends PkListBase {
    key = 'suppliers';
    endpoint = 'suppliers/table';
    topics = ['suppliers', 'purchase-orders'];
    defaultSort = 'name';

    sourcing = new Sourcing(this);

    async loadCounts() {
        this.read('counts', () => this.api.get('suppliers/table/counts', { ...this.scope, view: undefined }));
    }

    get isNarrowed() {
        return Boolean(this.state.q || this.filters.length || this.counts.all);
    }

    get tabs() {
        const tab = (id, label) => ({ id, label, count: this.counts[id] });
        return [
            tab('active', this.intl.t('pallet.ui.suppliers.active')),
            tab('preferred', this.intl.t('pallet.ui.suppliers.preferred')),
            tab('open_orders', this.intl.t('pallet.ui.suppliers.with-open-pos')),
            tab('late', this.intl.t('pallet.ui.suppliers.late-deliveries')),
            tab('on_hold', this.intl.t('pallet.ui.suppliers.on-hold')),
            tab('prospective', this.intl.t('pallet.ui.suppliers.prospective')),
            tab('archived', this.intl.t('pallet.ui.suppliers.archived')),
            tab('all', this.intl.t('pallet.ui.suppliers.all')),
        ];
    }

    get columns() {
        const { f, sourcing } = this;
        const plain = (text) => ({ text: text ?? '—', muted: !text });
        return [
            {
                id: 'name',
                label: this.intl.t('pallet.ui.suppliers.supplier'),
                sort: 'name',
                cell: (row) => [
                    { text: row.name ?? this.intl.t('pallet.ui.suppliers.no-name'), strong: true, class: 'pk-sup-name', title: row.name },
                    ...(row.preferred ? [{ text: '★', class: 'pk-sup-star', title: this.intl.t('pallet.ui.suppliers.preferred-for-count-products', { count: row.preferred }) }] : []),
                ],
            },
            { id: 'code', label: this.intl.t('pallet.ui.suppliers.code'), sort: 'code', cell: (row) => ({ ...plain(row.code), mono: Boolean(row.code) }) },
            { id: 'country', label: this.intl.t('pallet.ui.suppliers.country'), sort: 'country', cell: (row) => plain(countryName(row.country)) },
            { id: 'currency', label: this.intl.t('pallet.ui.suppliers.currency'), sort: 'currency', cell: (row) => plain(row.currency) },
            { id: 'terms', label: this.intl.t('pallet.ui.suppliers.terms'), sort: 'payment_terms', cell: (row) => plain(row.payment_terms) },
            {
                id: 'lead',
                label: this.intl.t('pallet.ui.suppliers.lead-time'),
                align: 'r',
                sort: 'lead_days',
                cell: (row) => plain(row.lead_days === null ? null : this.intl.t('pallet.ui.suppliers.days-d', { days: f.num(row.lead_days) })),
            },
            {
                id: 'on_time',
                label: this.intl.t('pallet.ui.suppliers.on-time'),
                align: 'r',
                sort: 'on_time',
                cell: (row) =>
                    row.on_time === null
                        ? plain(null)
                        : {
                              text: `${row.on_time}%`,
                              strong: true,
                              class: sourcing.onTimeTone(row.on_time),
                              title: this.intl.t('pallet.ui.suppliers.count-deliveries', { count: row.deliveries }),
                          },
            },
            { id: 'open', label: this.intl.t('pallet.ui.suppliers.open-pos'), align: 'r', sort: 'open_orders', cell: (row) => plain(row.open_orders ? f.num(row.open_orders) : null) },
            {
                id: 'value',
                label: this.intl.t('pallet.ui.suppliers.open-value'),
                align: 'r',
                sort: 'open_value',
                cell: (row) => plain(row.open_value.length ? sourcing.amounts(row.open_value) : null),
            },
            { id: 'last', label: this.intl.t('pallet.ui.suppliers.last-order'), sort: 'last_order', cell: (row) => plain(row.last_order && f.date(row.last_order)) },
            {
                id: 'status',
                label: this.intl.t('pallet.ui.suppliers.status'),
                sort: 'status',
                cell: (row) => ({ text: sourcing.statusName(row.status), tone: sourcing.statusTone(row.status), dot: true }),
            },
            { id: 'email', label: this.intl.t('pallet.ui.suppliers.email'), hidden: true, cell: (row) => plain(row.email) },
            { id: 'type', label: this.intl.t('pallet.ui.suppliers.type'), hidden: true, cell: (row) => plain(row.type && sourcing.typeName(row.type)) },
        ];
    }

    get fields() {
        const { countries = [], currencies = [], categories = [] } = this.counts.facets ?? {};
        const select = (key, label, options) => ({
            key,
            label,
            type: 'select',
            options,
            ops: [{ id: 'is', label: this.intl.t('pallet.ui.suppliers.is') }],
            params: (op, value) => ({ [key]: value }),
        });
        return [
            select(
                'country',
                this.intl.t('pallet.ui.suppliers.country'),
                countries.map((value) => ({ value, label: countryName(value) }))
            ),
            select(
                'currency',
                this.intl.t('pallet.ui.suppliers.currency'),
                currencies.map((value) => ({ value, label: value }))
            ),
            select(
                'category',
                this.intl.t('pallet.ui.suppliers.category'),
                categories.map((row) => ({ value: row.uuid, label: row.name }))
            ),
            select(
                'type',
                this.intl.t('pallet.ui.suppliers.type'),
                TYPES.map((value) => ({ value, label: this.sourcing.typeName(value) }))
            ),
        ];
    }

    get openValue() {
        return this.sourcing.amounts(this.meta?.values, null);
    }

    open = (row) => this.sourcing.open(row);
    create = () => this.openRoute('catalog.suppliers.index.new');
    edit = (row) => this.openRoute('catalog.suppliers.index.edit', row.public_id);
    import = () => this.flow.sheet('supplier/import', {}, { width: 900, label: this.intl.t('pallet.ui.suppliers.import-suppliers') });

    export = async () => {
        const { scope } = this;
        const ids = this.pickedAll ? null : this.pickedIds.join(',') || null;
        if (!(await this.act('export', () => this.api.download('suppliers/table/export', { ...scope, sort: this.sort, ids }, { fileName: 'suppliers.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
