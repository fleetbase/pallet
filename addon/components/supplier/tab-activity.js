import PkComponent, { tracked } from '../../utils/pk-component';

/** Everything that happened to a supplier and its orders, newest first. */
export default class SupplierTabActivityComponent extends PkComponent {
    @tracked body = null;
    @tracked kind = '';

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['suppliers', 'purchase-orders'], this.load);
    }

    load = () => this.read('body', () => this.api.get(`suppliers/${this.args.doc.record.uuid}/activity`));

    show = (kind) => {
        this.kind = kind;
    };

    get all() {
        return this.body?.events ?? [];
    }

    get kinds() {
        return [
            { id: '', label: this.intl.t('pallet.ui.suppliers.all'), count: this.all.length },
            { id: 'supplier', label: this.intl.t('pallet.ui.suppliers.supplier'), count: this.all.filter((event) => event.kind === 'supplier').length },
            { id: 'orders', label: this.intl.t('pallet.ui.suppliers.orders'), count: this.all.filter((event) => event.kind === 'orders').length },
        ];
    }

    get events() {
        return this.all
            .filter((event) => !this.kind || event.kind === this.kind)
            .map((event) => ({
                ...event,
                who: event.by ?? this.intl.t('pallet.ui.suppliers.system'),
                name: this.nameOf(event),
                tone: { Created: 'pk-ok', Status: 'pk-warn', 'Price list': 'pk-info', Cancelled: 'pk-crit', Received: 'pk-ok' }[event.action] ?? 'pk-neu',
                detail: this.detailOf(event) || '—',
            }));
    }

    nameOf({ action }) {
        return (
            {
                Created: this.intl.t('pallet.ui.suppliers.created'),
                Changed: this.intl.t('pallet.ui.suppliers.changed'),
                Status: this.intl.t('pallet.ui.suppliers.status'),
                'Price list': this.intl.t('pallet.ui.suppliers.price-list'),
                Received: this.intl.t('pallet.ui.suppliers.received'),
            }[action] ?? action
        );
    }

    detailOf({ action, before, after, reason, meta }) {
        const { sourcing } = this.args.doc;
        if (action === 'Status') {
            return [`${sourcing.statusName(before.status)} → ${sourcing.statusName(after.status)}`, reason].filter(Boolean).join(' · ');
        }
        if (action === 'Price list') {
            return this.intl.t('pallet.ui.suppliers.name-from-date-changed-changed-fresh', {
                name: after.price_list,
                date: this.f.date(after.valid_from),
                changed: meta?.changed ?? 0,
                fresh: meta?.new ?? 0,
            });
        }
        const text = (key, value) => {
            if (value === null || value === undefined || value === '') {
                return '—';
            }
            if (/min_order|free_freight/.test(key)) {
                return this.f.money(value, this.args.doc.record.currency);
            }
            return typeof value === 'boolean' ? (value ? this.intl.t('pallet.ui.suppliers.yes') : this.intl.t('pallet.ui.suppliers.no')) : typeof value === 'object' ? null : String(value);
        };
        const changes = Object.keys(after).map((key) => {
            const name = this.f.label(key.split('.').pop());
            const [was, is] = [text(key, before[key]), text(key, after[key])];
            return was === null || is === null ? name : `${name} ${was} → ${is}`;
        });
        return [changes.join(', '), reason].filter(Boolean).join(' · ');
    }

    openOrder = (event) => this.openRoute('orders.purchase-orders.details', event.order.id);
}
