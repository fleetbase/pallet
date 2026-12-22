import { next } from '@ember/runloop';
import { inject as service } from '@ember/service';
import PkDocBase from '../../utils/pk-doc';
import Sourcing, { countryName } from '../../utils/supplier';
import SupplierForm from '../../utils/supplier-form';
import { tracked } from '@glimmer/tracking';

const TABS = ['overview', 'products', 'orders', 'performance', 'contacts', 'documents', 'activity'];

/** One supplier, whole: its terms, what it sells, what was ordered, how it delivers and who to call. */
export default class SupplierDocumentComponent extends PkDocBase {
    @service fetch;

    icon = 'users';
    topic = 'suppliers';
    alsoOn = ['purchase-orders', 'products'];
    listRoute = 'catalog.suppliers.index';
    route = 'catalog.suppliers.index.details';

    sourcing = new Sourcing(this);

    /** What is typed while it is edited; null the rest of the time. */
    @tracked form = null;

    constructor() {
        super(...arguments);
        if (this.args.edit) {
            next(() => !this.isDestroying && this.startEdit());
        }
    }

    async load() {
        this.loadError = null;
        await this.read('record', () => this.api.get(`suppliers/${this.id}/document`));
    }

    get tab() {
        const { tab } = this.args.controller ?? {};
        return TABS.includes(tab) ? tab : 'overview';
    }

    goTab = async (tab) => {
        if (await this.mayLeave()) {
            this.args.controller.tab = tab === 'overview' ? '' : tab;
        }
    };

    close = async () => {
        if (await this.mayLeave()) {
            this.openRoute(this.listRoute);
        }
    };

    /* ── Head ───────────────────────────────────────────────────────────── */

    get badges() {
        const { record, sourcing } = this;
        return record
            ? [
                  { text: sourcing.statusName(record.status), tone: sourcing.statusTone(record.status), dot: true },
                  record.preferred > 0 && { text: this.intl.t('pallet.ui.suppliers.preferred'), tone: 'pk-info' },
                  record.type && { text: sourcing.typeName(record.type), tone: 'pk-neu' },
                  this.form && { text: this.intl.t('pallet.ui.suppliers.editing'), tone: 'pk-sky' },
              ].filter(Boolean)
            : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  record.code && { text: record.code, mono: true },
                  record.country && { text: countryName(record.country) },
                  { text: record.currency },
                  record.terms.payment_terms && { text: record.terms.payment_terms },
                  record.email && { text: record.email, copy: true },
              ].filter(Boolean)
            : [];
    }

    get actions() {
        const { record, sourcing } = this;
        if (!record || this.form) {
            return [];
        }
        const refusal = {
            on_hold: this.intl.t('pallet.ui.suppliers.on-hold-new-pos-are-blocked'),
            prospective: this.intl.t('pallet.ui.suppliers.prospective-suppliers-cannot-receive-pos-yet'),
            archived: this.intl.t('pallet.ui.suppliers.archived'),
        }[record.status];
        return [
            { label: this.intl.t('pallet.ui.suppliers.edit'), icon: 'pencil', run: this.startEdit },
            refusal && record.status !== 'archived'
                ? {
                      label: record.status === 'on_hold' ? this.intl.t('pallet.ui.suppliers.take-off-hold') : this.intl.t('pallet.ui.suppliers.make-active'),
                      icon: 'check',
                      primary: true,
                      note: refusal,
                      run: () => sourcing.activate(record),
                  }
                : { label: this.intl.t('pallet.ui.suppliers.new-po'), icon: 'plus', primary: true, disabled: Boolean(refusal), note: refusal, run: () => sourcing.newOrder(record) },
        ];
    }

    get menu() {
        const { record, sourcing } = this;
        if (!record || this.form) {
            return [];
        }
        return [
            { label: this.intl.t('pallet.ui.suppliers.import-price-list'), icon: 'arrow-up', run: () => sourcing.importPrices(record) },
            record.email && { label: this.intl.t('pallet.ui.suppliers.write-an-email'), icon: 'mail', run: () => window.open(`mailto:${record.email}`, '_self') },
            { rule: true },
            record.status === 'active' && { label: this.intl.t('pallet.ui.suppliers.put-on-hold'), icon: 'ban', run: () => sourcing.hold(record) },
            record.status === 'archived' && { label: this.intl.t('pallet.ui.suppliers.restore'), icon: 'undo', run: () => sourcing.activate(record) },
            record.status !== 'archived' && {
                label: this.intl.t('pallet.ui.suppliers.archive'),
                icon: 'archive',
                danger: true,
                disabled: Boolean(record.archive_refusal),
                note: record.archive_refusal ? this.intl.t('pallet.ui.suppliers.pos-are-open') : null,
                run: () => sourcing.archive(record),
            },
        ].filter(Boolean);
    }

    /* ── Figures ────────────────────────────────────────────────────────── */

    get figures() {
        const { record, f, sourcing } = this;
        if (!record) {
            return [];
        }
        const { figures } = record;
        return [
            {
                label: this.intl.t('pallet.ui.suppliers.open-pos'),
                value: f.num(figures.open_orders),
                note: sourcing.amounts(figures.open_value, this.intl.t('pallet.ui.suppliers.nothing-open')),
            },
            {
                label: this.intl.t('pallet.ui.suppliers.spend-12-mo'),
                value: figures.spend.length ? sourcing.amounts(figures.spend.slice(0, 1)) : '—',
                note:
                    figures.spend.length > 1
                        ? this.intl.t('pallet.ui.suppliers.and-rest', { rest: sourcing.amounts(figures.spend.slice(1)) })
                        : this.intl.t('pallet.ui.suppliers.received-goods'),
            },
            {
                label: this.intl.t('pallet.ui.suppliers.on-time'),
                value: figures.on_time === null ? '—' : `${figures.on_time}%`,
                tone: sourcing.onTimeTone(figures.on_time),
                note: figures.deliveries
                    ? this.intl.t('pallet.ui.suppliers.good-of-all-receipts', { good: figures.on_time_count, all: figures.deliveries })
                    : this.intl.t('pallet.ui.suppliers.no-receipts-yet'),
            },
            {
                label: this.intl.t('pallet.ui.suppliers.lead-time'),
                value: figures.lead ? this.intl.t('pallet.ui.suppliers.days-d', { days: f.num(figures.lead.average) }) : '—',
                note:
                    record.terms.lead_time_days === undefined
                        ? this.intl.t('pallet.ui.suppliers.none-quoted')
                        : this.intl.t('pallet.ui.suppliers.quoted-days-d', { days: f.num(record.terms.lead_time_days) }),
            },
            { label: this.intl.t('pallet.ui.suppliers.fill-rate'), value: figures.fill === null ? '—' : `${figures.fill}%`, note: this.intl.t('pallet.ui.suppliers.of-finished-orders') },
            {
                label: this.intl.t('pallet.ui.suppliers.quality'),
                value: f.num(figures.damaged),
                tone: figures.damaged ? 'pk-t-warn' : '',
                note: this.intl.t('pallet.ui.suppliers.damaged-deliveries'),
            },
        ];
    }

    get tabs() {
        const { record } = this;
        return record
            ? [
                  { id: 'overview', label: this.intl.t('pallet.ui.suppliers.overview') },
                  { id: 'products', label: this.intl.t('pallet.ui.suppliers.products-and-prices'), count: record.counts.products },
                  { id: 'orders', label: this.intl.t('pallet.ui.suppliers.purchase-orders'), count: record.counts.orders },
                  { id: 'performance', label: this.intl.t('pallet.ui.suppliers.performance') },
                  { id: 'contacts', label: this.intl.t('pallet.ui.suppliers.contacts'), count: record.contacts.length },
                  { id: 'documents', label: this.intl.t('pallet.ui.suppliers.documents'), count: record.counts.documents },
                  { id: 'activity', label: this.intl.t('pallet.ui.suppliers.activity'), count: record.counts.activity },
              ]
            : [];
    }

    /* ── Editing ────────────────────────────────────────────────────────── */

    startEdit = async () => {
        const record = this.record ?? (await this.read('record', () => this.api.get(`suppliers/${this.id}/document`)));
        if (!record || this.isDestroying) {
            return;
        }
        this.args.controller.tab = '';
        this.form = new SupplierForm(this, record);
    };

    async mayLeave() {
        if (!this.form) {
            return true;
        }
        const isSure =
            !this.form.count ||
            (await this.flow.confirm({
                title: this.intl.t('pallet.ui.suppliers.leave-without-saving'),
                body: this.intl.t('pallet.ui.suppliers.count-changes-are-not-saved', { count: this.form.count }),
                accept: this.intl.t('pallet.ui.suppliers.leave'),
                danger: true,
            }));
        if (isSure) {
            this.form = null;
        }
        return isSure;
    }

    stopEdit = () => {
        this.form = null;
        this.error = null;
    };

    saveEdit = async () => {
        if (this.form?.count && !this.busy && (await this.form.save())) {
            this.flow.toast(this.intl.t('pallet.ui.suppliers.name-saved', { name: this.form?.draft.name ?? this.title }));
            this.form = null;
            this.load();
        }
    };

    onEditKey = (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 's') {
            event.preventDefault();
            this.saveEdit();
        }
    };
}
