import PkListBase from '../../utils/pk-list';
import { tracked } from '@glimmer/tracking';
import { format } from 'date-fns';
import { canOpen, openDocument } from '../../utils/pk-open';

/** Events about stock, the ones the trail opens on. */
const STOCK = ['stock_adjustment', 'stock_transfer', 'cycle_count', 'po_received', 'so_fulfilled', 'stock_moved', 'reservation', 'kit_build', 'batch_expired'];
const ICONS = {
    stock_adjustment: 'sliders',
    stock_transfer: 'truck',
    cycle_count: 'clipboard',
    po_received: 'download',
    so_fulfilled: 'parcel',
    kit_build: 'kit',
    reservation: 'lock',
    stock_moved: 'move',
    lot: 'layers',
    wave_released: 'waves',
    batch_expired: 'clock',
};
const UUID = /^[0-9a-f]{8}-[0-9a-f-]{27}$/i;
const STAMP = /^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d/;
const LINKS = {
    StockAdjustment: 'adjustment',
    StockTransfer: 'transfer',
    CycleCount: 'count',
    PurchaseOrder: 'purchase-order',
    SalesOrder: 'sales-order',
    Product: 'product',
    Wave: 'wave',
    PickList: 'pick-list',
    KitBuild: 'kit-build',
};

/** The audit trail: who did what and when, newest first, each with the fields it changed. */
export default class AuditTrailComponent extends PkListBase {
    key = 'audits';
    endpoint = 'audits';
    hasNoColumns = true;
    topics = ['stock', 'adjustments', 'transfers', 'counts', 'products', 'kits', 'reservations'];

    /** The event opened out, with what the server knows about its record. */
    @tracked opened = null;

    start = () => {
        this.load();
        this.loadCounts();
        if (!this.isListening) {
            this.isListening = true;
            this.listen(this.topics, () => this.refresh());
        }
        if (this.state.open) {
            this.look({ public_id: this.state.open });
        }
    };

    async loadCounts() {
        const { from, to } = this.scope;
        this.read('counts', () => this.api.get('audits/counts', { from, to }));
    }

    get scope() {
        const scope = super.scope;
        return { ...scope, view: null, group: null, event_type: scope.view };
    }

    get params() {
        return { ...super.params, sort: null, order: 'desc' };
    }

    get kinds() {
        const { types = {} } = this.counts;
        return Object.keys(types).sort((one, other) => Number(STOCK.includes(other)) - Number(STOCK.includes(one)) || types[other] - types[one]);
    }

    get tabs() {
        return [
            { id: 'all', label: this.intl.t('pallet.ui.ledger.all-events'), count: this.counts.all },
            ...this.kinds.slice(0, 7).map((id) => ({ id, label: this.kindOf(id), count: this.counts.types[id] })),
        ];
    }

    get fields() {
        const is = [{ id: 'is', label: this.intl.t('pallet.ui.ledger.is') }];
        const one = (param) => (op, value) => ({ [param]: value });
        return [
            {
                key: 'person',
                label: this.intl.t('pallet.ui.ledger.person'),
                type: 'select',
                ops: is,
                params: one('performed_by'),
                options: (this.counts.people ?? [])
                    .map((person) => ({ value: person.uuid, label: person.name }))
                    .concat(this.counts.people ? [] : [{ value: '', label: this.intl.t('pallet.ui.ledger.anyone') }]),
            },
            {
                key: 'from',
                label: this.intl.t('pallet.ui.ledger.from'),
                type: 'date',
                ops: [{ id: 'from', label: this.intl.t('pallet.ui.ledger.on-or-after'), short: '≥' }],
                params: one('from'),
            },
            { key: 'to', label: this.intl.t('pallet.ui.ledger.to'), type: 'date', ops: [{ id: 'to', label: this.intl.t('pallet.ui.ledger.on-or-before'), short: '≤' }], params: one('to') },
        ];
    }

    get days() {
        const days = [];
        const rows = this.rows ?? [];
        const { opened } = this;
        // one opened by its own address may be older than this page
        const isAway = this.rows && opened?.created_at && opened.public_id === this.state.open && !rows.some((event) => event.public_id === opened.public_id);
        (isAway ? [opened, ...rows] : rows).forEach((event) => {
            const key = format(new Date(event.created_at), 'yyyy-MM-dd');
            if (days.at(-1)?.key !== key) {
                days.push({ key, label: this.f.fullDate(event.created_at), events: [] });
            }
            days.at(-1).events.push(this.lineOf(event));
        });
        return days;
    }

    lineOf(event) {
        const kind =
            LINKS[
                String(event.auditable_type ?? '')
                    .split('\\')
                    .pop()
            ];
        const name = event.subject_reference ?? event.subject_label;
        // some events only know their record by its id, which tells nobody anything
        const subject = UUID.test(name) ? null : name;
        return {
            ...event,
            what: this.kindOf(event.event_type),
            icon: ICONS[event.event_type] ?? 'history',
            subject,
            kind,
            chips: this.chipsOf(event).slice(0, 4),
            isOpen: this.opened?.public_id === event.public_id,
        };
    }

    chipsOf(event) {
        const [old, now] = [event.old_values ?? {}, event.new_values ?? {}];
        return [...new Set([...Object.keys(old), ...Object.keys(now)])]
            .filter((key) => JSON.stringify(old[key]) !== JSON.stringify(now[key]) && !/uuid$/.test(key))
            .map((key) => ({ lead: this.f.label(key), from: this.plain(old[key]), to: this.plain(now[key]) }));
    }

    /** The purchase and sales order events are named in full; the rest read well as they are. */
    kindOf(type) {
        return { po_received: this.intl.t('pallet.ui.ledger.goods-received'), so_fulfilled: this.intl.t('pallet.ui.ledger.order-fulfilled') }[type] ?? this.f.label(type);
    }

    plain(value) {
        if (typeof value === 'string' && STAMP.test(value)) {
            return this.f.when(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
        }
        if (typeof value === 'string' && /^[a-z]+(_[a-z]+)+$/.test(value)) {
            return this.f.label(value);
        }
        return value === null || value === undefined || value === '' ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);
    }

    toggle = (event) => {
        if (this.opened?.public_id === event.public_id) {
            this.opened = null;
            this.state.open = '';
        } else {
            this.look(event);
        }
    };

    look = (event) => {
        this.opened = event;
        this.read('opened', async () => {
            const { audit } = await this.api.get(`audits/${event.public_id}`);
            return this.opened?.public_id === event.public_id ? audit : this.opened;
        });
    };

    get facts() {
        const { opened } = this;
        const context = Object.entries(opened.meta ?? {}).filter(([key, value]) => !/uuid$/.test(key) && value !== null && value !== '' && typeof value !== 'object');
        return [
            opened.reason && { label: this.intl.t('pallet.ui.ledger.reason'), text: opened.reason },
            opened.comments && { label: this.intl.t('pallet.ui.ledger.comment'), text: opened.comments },
            ...context.map(([key, value]) => ({ label: this.f.label(key), text: String(value) })),
            { label: this.intl.t('pallet.ui.ledger.event'), text: opened.public_id },
        ].filter(Boolean);
    }

    /** Older events kept no before and after; the record they are about may still say. */
    get changes() {
        const own = this.chipsOf(this.opened);
        return own.length ? own : (this.opened.related?.changes ?? []).map((change) => ({ lead: change.field, from: this.plain(change.before), to: this.plain(change.after) }));
    }

    get link() {
        const { opened } = this;
        const { kind } = this.lineOf(opened);
        const link = { kind, id: opened.related?.public_id };
        return link.id && opened.related?.exists && canOpen(link) ? link : null;
    }

    follow = (link) => openDocument(this, link);

    /** Opens what an event is about, when it is still there to open. */
    openRecord = async (event) => {
        let found = null;
        await this.act('open', async () => {
            const { audit } = await this.api.get(`audits/${event.public_id}`);
            const link = { kind: event.kind, id: audit.related?.public_id };
            found = link.id && audit.related?.exists && canOpen(link) ? link : null;
            return true;
        });
        if (found) {
            this.follow(found);
        } else {
            this.flow.toast({ text: this.intl.t('pallet.ui.ledger.that-record-is-gone-or-has') });
        }
    };

    onlySubject = (event) => {
        this.go({ q: event.subject, page: 1 });
    };
}
