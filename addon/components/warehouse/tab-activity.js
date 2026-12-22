import PkComponent, { tracked } from '../../utils/pk-component';

const STEP = 50;

/** Everything that happened at a warehouse in one table: its ledger, its orders, its structure, its settings, its comments. */
export default class WarehouseTabActivityComponent extends PkComponent {
    @tracked log = null;
    @tracked kind = '';
    @tracked by = '';
    @tracked days = '';
    @tracked limit = STEP;
    @tracked comment = '';
    @tracked people = [];
    mentions = new Map();

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['stock', 'adjustments', 'transfers', 'counts', 'waves', 'picks', 'sales-orders', 'purchase-orders', 'locations', 'docks', 'warehouses'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    get path() {
        return `warehouses/${this.doc.id}/activity`;
    }

    get asked() {
        return { kind: this.kind, by: this.by, days: this.days };
    }

    load = () => this.read('log', () => this.api.get(this.path, { ...this.asked, limit: this.limit }));

    again() {
        this.limit = STEP;
        this.load();
    }

    get kinds() {
        const { counts } = this.log;
        return [
            { id: '', label: this.intl.t('pallet.ui.warehousedoc.all'), count: counts.all },
            { id: 'stock', label: this.intl.t('pallet.ui.warehousedoc.stock'), count: counts.stock },
            { id: 'orders', label: this.intl.t('pallet.ui.warehousedoc.orders'), count: counts.orders },
            { id: 'structure', label: this.intl.t('pallet.ui.warehousedoc.structure'), count: counts.structure },
            { id: 'settings', label: this.intl.t('pallet.ui.warehousedoc.settings'), count: counts.settings },
            { id: 'comments', label: this.intl.t('pallet.ui.warehousedoc.comments'), count: counts.comments },
        ];
    }

    setKind = (kind) => {
        this.kind = kind;
        this.again();
    };

    setBy = (event) => {
        this.by = event.target.value;
        this.again();
    };

    setDays = (event) => {
        this.days = event.target.value;
        this.again();
    };

    more = () => {
        this.limit += STEP;
        this.load();
    };

    get canMore() {
        return this.log.events.length < this.log.total && this.limit < 500;
    }

    export = async () => {
        if (!(await this.act('export', () => this.api.download(this.path, { ...this.asked, format: 'csv' }, { fileName: 'warehouse-activity.csv' })))) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /* ── One line per event ─────────────────────────────────────────────── */

    get names() {
        return {
            zone_created: this.intl.t('pallet.ui.warehousedoc.zone-created'),
            zone_removed: this.intl.t('pallet.ui.warehousedoc.zone-removed'),
            dock_created: this.intl.t('pallet.ui.warehousedoc.dock-added-2'),
            dock_removed: this.intl.t('pallet.ui.warehousedoc.dock-removed'),
            created: this.intl.t('pallet.ui.warehousedoc.warehouse-created'),
            edited: this.intl.t('pallet.ui.warehousedoc.warehouse-edited'),
            changed: this.intl.t('pallet.ui.warehousedoc.structure-edited'),
        };
    }

    title(event) {
        if (event.kind === 'stock') {
            return this.doc.movementName(event);
        }
        if (event.kind === 'comments') {
            return this.intl.t('pallet.ui.warehousedoc.comment');
        }
        if (event.event === 'locations_created') {
            return this.intl.t('pallet.ui.warehousedoc.count-locations-created', { count: event.count });
        }
        return event.action ? this.f.label(event.action.toLowerCase()) : (this.names[event.event] ?? this.f.label(event.event));
    }

    plain(value) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        return typeof value === 'boolean'
            ? value
                ? this.intl.t('pallet.ui.warehousedoc.yes')
                : this.intl.t('pallet.ui.warehousedoc.no')
            : typeof value === 'object'
              ? (value.name ?? this.intl.t('pallet.ui.warehousedoc.changed'))
              : String(value);
    }

    /** What the Change column says: what it was and became, or a few words. */
    change(event) {
        if (event.kind === 'stock') {
            const what = event.sku ?? event.product;
            return event.balance !== null && event.balance !== undefined
                ? {
                      from: this.f.num(event.balance - event.quantity),
                      to: this.f.num(event.balance),
                      text: [this.intl.t('pallet.ui.warehousedoc.on-hand-2'), what].filter(Boolean).join(' · '),
                  }
                : { text: [this.f.signed(event.quantity), what].filter(Boolean).join(' · ') };
        }
        if (event.content) {
            return { text: event.content };
        }
        const [first, ...rest] = event.changes ?? [];
        if (first) {
            return {
                lead: this.f.label(first.field),
                from: this.plain(first.from),
                to: this.plain(first.to),
                text: rest.length ? this.intl.t('pallet.ui.warehousedoc.and-count-more', { count: rest.length }) : '',
                tip: [first, ...rest].map((change) => `${this.f.label(change.field)}: ${this.plain(change.from)} → ${this.plain(change.to)}`).join('\n'),
            };
        }
        if (event.other) {
            return { text: event.is_out ? this.intl.t('pallet.ui.warehousedoc.to-name', { name: event.other }) : this.intl.t('pallet.ui.warehousedoc.from-name', { name: event.other }) };
        }
        return {
            text:
                [event.detail, event.capacity ? this.intl.t('pallet.ui.warehousedoc.capacity-units', { units: this.f.num(event.capacity) }) : null, event.reason]
                    .filter(Boolean)
                    .join(' · ') || '—',
        };
    }

    get rows() {
        return this.log.events.map((event) => ({
            id: event.id,
            at: event.at,
            by: event.by,
            reference: event.reference,
            link: this.doc.canFollow(event.link) ? event.link : null,
            title: this.title(event),
            change: this.change(event),
        }));
    }

    /* ── Comments ───────────────────────────────────────────────────────── */

    setField = (element) => {
        this.field = element;
    };

    write = (event) => {
        this.comment = event.target.value;
        this.error = null;
        const typed = /@([^@\s][^@]{0,30}|)$/.exec(this.comment.slice(0, event.target.selectionStart ?? this.comment.length));
        if (typed && ![...this.mentions.keys()].some((name) => typed[1].startsWith(name))) {
            this.at = typed.index;
            this.read('people', async () => (await this.api.get('warehouses/people', { query: typed[1] })).data.slice(0, 6));
        } else {
            this.people = [];
        }
    };

    mention = (person) => {
        this.mentions.set(person.name, person.uuid);
        this.comment = `${this.comment.slice(0, this.at)}@${person.name} `;
        this.people = [];
        this.field?.focus();
    };

    onKeydown = (event) => {
        if (this.people.length && ['Enter', 'Escape'].includes(event.key)) {
            event.preventDefault();
            event.stopPropagation();
            event.key === 'Enter' ? this.mention(this.people[0]) : (this.people = []);
        }
    };

    post = async (event) => {
        event.preventDefault();
        const content = this.comment.trim();
        const mentions = [...this.mentions].filter(([name]) => content.includes(`@${name}`)).map(([, uuid]) => uuid);
        const saved = content && (await this.act('comment', () => this.api.post(`warehouses/${this.doc.id}/comments`, { content, mentions })));
        if (saved) {
            this.comment = '';
            this.mentions.clear();
            this.api.changed('warehouses');
            if (saved.notified) {
                this.flow.toast(this.intl.t('pallet.ui.warehousedoc.comment-added-count-people-notified', { count: saved.notified }));
            }
        }
    };
}
