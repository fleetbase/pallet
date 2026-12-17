import PkComponent, { tracked } from '../../utils/pk-component';
import * as open from '../../utils/pk-open';
import { format, startOfDay, subDays } from 'date-fns';

const STEP = 100;
const PER_DAY = 7;
const GROUPS = ['receipts', 'fulfilment', 'transfers', 'adjustments', 'holds', 'orders', 'changes', 'comments'];
const ICONS = {
    receipts: ['inbox', 'pk-t-ok'],
    fulfilment: ['logout', 'pk-t-info'],
    transfers: ['swap'],
    adjustments: ['sliders'],
    holds: ['lock'],
    orders: ['file'],
    changes: ['pencil', 'pk-t-warn'],
    comments: ['message'],
};
const WITHOUT_ZONE = /^\d{4}-\d{2}-\d{2} /;

/** Everything that happened to a product in one timeline, with the filters, the comment box and the export. */
export default class ProductTabActivityComponent extends PkComponent {
    @tracked log = null;
    @tracked kind = '';
    @tracked person = '';
    @tracked days = '';
    @tracked query = '';
    /** Groups of events other extensions add: `{ id, label, icon }`. */
    added = this.extensions.collect('product', 'activity', this.extensions.t);
    all = [...GROUPS.slice(0, -1), ...this.added.map((group) => group.id), ...GROUPS.slice(-1)];
    @tracked groups = this.all;
    @tracked limit = STEP;
    @tracked openDays = [];
    @tracked comment = '';
    @tracked people = [];
    mentions = new Map();
    #timer = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['products', 'stock', 'adjustments', 'transfers', 'counts', 'sales-orders', 'purchase-orders'], () => this.load());
    }

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    get asked() {
        return {
            kind: this.kind,
            person: this.person,
            query: this.query.trim(),
            from: this.days ? startOfDay(subDays(new Date(), Number(this.days))).toISOString() : '',
            groups: this.groups.length < this.all.length ? this.groups : '',
        };
    }

    load() {
        return this.read('log', () => this.api.get(`products/${this.doc.id}/activity`, { ...this.asked, limit: this.limit }));
    }

    /* ── Filters ────────────────────────────────────────────────────────── */

    get kinds() {
        const { counts = {}, all = 0 } = this.log ?? {};
        return [
            { id: '', label: this.intl.t('pallet.ui.producttabs.all'), count: all },
            { id: 'stock', label: this.intl.t('pallet.ui.producttabs.stock'), count: counts.stock ?? 0 },
            { id: 'change', label: this.intl.t('pallet.ui.producttabs.changes'), count: counts.change ?? 0 },
            { id: 'order', label: this.intl.t('pallet.ui.producttabs.orders'), count: counts.order ?? 0 },
            { id: 'comment', label: this.intl.t('pallet.ui.producttabs.comments'), count: counts.comment ?? 0 },
        ];
    }

    get choices() {
        const names = {
            receipts: this.intl.t('pallet.ui.producttabs.receipts'),
            fulfilment: this.intl.t('pallet.ui.producttabs.fulfilment'),
            transfers: this.intl.t('pallet.ui.producttabs.transfers'),
            adjustments: this.intl.t('pallet.ui.producttabs.adjustments-and-counts'),
            holds: this.intl.t('pallet.ui.producttabs.holds'),
            orders: this.intl.t('pallet.ui.producttabs.orders'),
            changes: this.intl.t('pallet.ui.producttabs.field-changes'),
            comments: this.intl.t('pallet.ui.producttabs.comments'),
        };
        return this.all.map((id) => ({ id, label: names[id] ?? this.added.find((group) => group.id === id).label, count: this.log?.groups?.[id] ?? 0, isOn: this.groups.includes(id) }));
    }

    get isFiltered() {
        return Boolean(this.kind || this.person || this.days || this.query.trim() || this.groups.length < this.all.length);
    }

    again() {
        this.limit = STEP;
        this.openDays = [];
        this.load();
    }

    showKind = (kind) => {
        this.kind = kind;
        this.again();
    };

    showPerson = (event) => {
        this.person = event.target.value;
        this.again();
    };

    showDays = (event) => {
        this.days = event.target.value;
        this.again();
    };

    find = (event) => {
        this.query = event.target.value;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.again(), 250);
    };

    toggleGroup = (id) => {
        this.groups = this.groups.includes(id) ? this.groups.filter((group) => group !== id) : this.all.filter((group) => group === id || this.groups.includes(group));
        this.again();
    };

    clear = () => {
        this.kind = '';
        this.person = '';
        this.days = '';
        this.query = '';
        this.groups = this.all;
        this.again();
    };

    more = () => {
        this.limit = Math.min(500, this.limit + STEP);
        this.load();
    };

    get canMore() {
        return this.log && this.log.events.length < this.log.total && this.limit < 500;
    }

    /* ── The timeline ───────────────────────────────────────────────────── */

    /** The two halves of a transfer are one thing that happened. */
    get events() {
        const events = this.groups.length ? (this.log?.events ?? []) : [];
        const taken = new Set();
        return events.flatMap((event) => {
            if (taken.has(event)) {
                return [];
            }
            if (event.group === 'transfers' && event.quantity) {
                const other = events.find(
                    (candidate) =>
                        candidate !== event &&
                        !taken.has(candidate) &&
                        candidate.group === 'transfers' &&
                        candidate.quantity === -event.quantity &&
                        (event.reference ? candidate.reference === event.reference : !candidate.reference && candidate.at === event.at)
                );
                if (other) {
                    taken.add(other);
                    const [from, to] = event.quantity < 0 ? [event, other] : [other, event];
                    return [{ ...event, pair: { from: from.warehouse, to: to.warehouse, quantity: to.quantity } }];
                }
            }
            return [event];
        });
    }

    get timeline() {
        const days = new Map();
        this.events.forEach((event) => {
            const key = format(new Date(event.at), 'yyyy-MM-dd');
            days.set(key, [...(days.get(key) ?? []), event]);
        });
        const today = format(new Date(), 'yyyy-MM-dd');
        return [...days].map(([key, events]) => {
            const shown = this.openDays.includes(key) || events.length <= PER_DAY + 1 ? events : events.slice(0, PER_DAY);
            return {
                key,
                label: key === today ? this.intl.t('pallet.ui.producttabs.today') : this.f.fullDate(key),
                short: this.f.date(key),
                events: shown.map((event) => this.describe(event)),
                rest: events.length - shown.length,
            };
        });
    }

    showDay = (key) => {
        this.openDays = [...this.openDays, key];
    };

    describe(event) {
        const { f } = this;
        const who = event.by ?? this.intl.t('pallet.ui.producttabs.the-system');
        const [icon, tone] =
            event.kind === 'change' && event.event === 'created'
                ? ['plus']
                : event.sub === 'count'
                  ? ['clipboard']
                  : (ICONS[event.group] ?? [this.added.find((group) => group.id === event.group)?.icon ?? 'history']);
        const line = {
            id: `${event.kind}-${event.id}`,
            icon,
            tone,
            at: f.time(event.at),
            by: event.by,
            link: event.link,
            reference: event.link ? event.reference : null,
            notes: [],
            chips: [],
            body: null,
            title: '',
        };

        if (event.kind === 'comment') {
            return { ...line, title: this.intl.t('pallet.ui.producttabs.who-commented', { who }), by: null, body: event.content };
        }

        if (event.kind === 'order') {
            const count = f.num(event.quantity);
            return {
                ...line,
                title:
                    event.order_type === 'sales'
                        ? this.intl.t('pallet.ui.producttabs.ordered-count-on-order', { count, order: event.reference })
                        : this.intl.t('pallet.ui.producttabs.count-on-purchase-order-order', { count, order: event.reference }),
                chips: [{ text: f.label(event.status) }],
            };
        }

        if (this.added.some((group) => group.id === event.group)) {
            return { ...line, title: event.message ?? f.label(event.event) };
        }

        if (event.kind === 'change' || event.kind === 'record') {
            const changes = event.changes ?? [];
            const fields = [...new Set(changes.map((change) => f.label(change.field)))];
            const title =
                event.event === 'created'
                    ? this.intl.t('pallet.ui.producttabs.who-created-the-product', { who })
                    : event.kind === 'record'
                      ? f.label(event.action)
                      : fields.length > 3
                        ? this.intl.t('pallet.ui.producttabs.who-changed-count-fields', { who, count: fields.length })
                        : this.intl.t('pallet.ui.producttabs.who-changed-fields', { who, fields: fields.join(', ') });
            return {
                ...line,
                title,
                by: event.kind === 'record' ? event.by : null,
                notes: [event.reason].filter(Boolean),
                chips: changes.slice(0, 6).map((change) => ({
                    lead: [change.variant, f.label(change.field)].filter(Boolean).join(' · '),
                    from: this.valueOf(change.field, change.from),
                    to: this.valueOf(change.field, change.to),
                })),
                rest: Math.max(0, changes.length - 6),
            };
        }

        return { ...line, ...this.movement(event) };
    }

    movement(event) {
        const { f } = this;
        const count = f.num(Math.abs(event.quantity));
        const at = event.warehouse;
        const order = event.reference;
        if (event.pair) {
            return {
                title: this.intl.t('pallet.ui.producttabs.transferred-count-from-to', { count: f.num(event.pair.quantity), from: event.pair.from ?? '—', to: event.pair.to ?? '—' }),
                notes: [order].filter((note) => note && !event.link),
            };
        }

        const notes = [event.link ? null : order, event.reason && f.label(event.reason)].filter(Boolean);
        const where = [at, event.location].filter(Boolean).join(' · ');
        const chips = [];
        if (event.group === 'holds') {
            chips.push({
                text: this.intl.t('pallet.ui.producttabs.change-reserved', { change: f.signed(event.type === 'released' ? -Math.abs(event.quantity) : Math.abs(event.quantity)) }),
            });
        } else if (event.balance !== null) {
            chips.push({ from: f.num(event.balance - event.quantity), to: this.intl.t('pallet.ui.producttabs.count-on-hand-where', { count: f.num(event.balance), where: where || '—' }) });
        } else {
            chips.push({ text: this.intl.t('pallet.ui.producttabs.change-on-hand-where', { change: f.signed(event.quantity), where: where || '—' }) });
        }
        if (event.lot) {
            chips.push({ text: this.intl.t('pallet.ui.producttabs.lot-lot', { lot: event.lot }) });
        }
        if (event.variant) {
            chips.push({ text: event.variant });
        }

        const titles = {
            receipts: () => this.intl.t('pallet.ui.producttabs.received-count-into-where', { count, where: at ?? '—' }),
            fulfilment: () => (order ? this.intl.t('pallet.ui.producttabs.fulfilled-count-on-order', { count, order }) : this.intl.t('pallet.ui.producttabs.fulfilled-count', { count })),
            transfers: () =>
                event.quantity < 0
                    ? this.intl.t('pallet.ui.producttabs.transferred-count-out-of-where', { count, where: at ?? '—' })
                    : this.intl.t('pallet.ui.producttabs.transferred-count-into-where', { count, where: at ?? '—' }),
            holds: () =>
                event.type === 'released'
                    ? this.intl.t('pallet.ui.producttabs.released-a-hold-of-count', { count })
                    : order
                      ? this.intl.t('pallet.ui.producttabs.reserved-count-for-order', { count, order })
                      : this.intl.t('pallet.ui.producttabs.reserved-count', { count }),
            adjustments: () =>
                event.sub === 'count'
                    ? this.intl.t('pallet.ui.producttabs.cycle-count-correction-change', { change: f.signed(event.quantity) })
                    : event.type === 'adjusted'
                      ? this.intl.t('pallet.ui.producttabs.adjusted-change', { change: f.signed(event.quantity) })
                      : `${f.label(event.type)} ${f.signed(event.quantity)}`,
        };
        return { title: titles[event.group](), notes, chips };
    }

    /** A value as the field it belongs to is written: money as money, a flag as on or off. */
    valueOf(field, value) {
        if (value === null || value === undefined || value === '') {
            return this.intl.t('pallet.ui.producttabs.empty');
        }
        if (/(price|cost)$/.test(field)) {
            return this.f.money(value, this.product.currency);
        }
        if (/^(is_|has_)/.test(field)) {
            return Number(value) ? this.intl.t('pallet.ui.producttabs.on') : this.intl.t('pallet.ui.producttabs.off');
        }
        if (/_at$/.test(field) || WITHOUT_ZONE.test(value)) {
            return this.f.when(value);
        }
        const text = typeof value === 'object' ? JSON.stringify(value) : String(value);
        return text.length > 60 ? `${text.slice(0, 57)}…` : text;
    }

    openLink = (line) => open.openDocument(this, line.link);

    /* ── Comments ───────────────────────────────────────────────────────── */

    get initial() {
        return (this.currentUser.user?.name ?? '?').trim().charAt(0).toUpperCase();
    }

    write = (event) => {
        this.comment = event.target.value;
        this.error = null;
        const typed = /@([^@\s][^@]{0,30}|)$/.exec(this.comment.slice(0, event.target.selectionStart ?? this.comment.length));
        if (typed && ![...this.mentions.keys()].some((name) => typed[1].startsWith(name))) {
            this.at = typed.index;
            this.read('people', async () => (await this.api.get(`products/${this.doc.id}/people`, { query: typed[1] })).people.slice(0, 6));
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

    setField = (element) => {
        this.field = element;
    };

    onKeydown = (event) => {
        if (event.key === 'Escape' && this.people.length) {
            event.preventDefault();
            event.stopPropagation();
            this.people = [];
        } else if (event.key === 'Enter' && this.people.length) {
            event.preventDefault();
            this.mention(this.people[0]);
        }
    };

    post = async (event) => {
        event.preventDefault();
        const content = this.comment.trim();
        if (!content) {
            return;
        }

        const mentions = [...this.mentions].filter(([name]) => content.includes(`@${name}`)).map(([, uuid]) => uuid);
        const saved = await this.act('comment', () => this.api.post(`products/${this.doc.id}/comments`, { content, mentions }));
        if (saved) {
            this.comment = '';
            this.mentions.clear();
            this.api.changed('products');
            if (saved.notified) {
                this.flow.toast(this.intl.t('pallet.ui.producttabs.comment-added-count-people-notified', { count: saved.notified }));
            }
        }
    };

    /* ── Out of the screen ──────────────────────────────────────────────── */

    exportCsv = async () => {
        const isDone = await this.act('export', () =>
            this.api.download(`products/${this.doc.id}/activity`, { ...this.asked, format: 'csv' }, { fileName: `${this.product.sku || this.product.public_id}-activity.csv` })
        );
        if (!isDone) {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };

    /** Prints what the filters show, as a page of its own: the console around it is not part of the record. */
    print = () => {
        const frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
        document.body.append(frame);

        const page = frame.contentDocument;
        const add = (parent, tag, content, style) => {
            const element = page.createElement(tag);
            if (content) {
                element.textContent = content;
            }
            if (style) {
                element.style.cssText = style;
            }
            parent.append(element);
            return element;
        };

        page.title = this.intl.t('pallet.ui.producttabs.name-activity', { name: this.product.name });
        page.body.style.cssText = 'font:12px/1.5 system-ui,sans-serif;color:#0f172a;margin:24px';
        add(page.body, 'h1', this.product.name, 'font-size:18px;margin:0');
        add(
            page.body,
            'p',
            [this.product.sku, this.intl.t('pallet.ui.producttabs.activity-printed-at', { at: this.f.fullDate(new Date()) })].filter(Boolean).join(' · '),
            'margin:0 0 12px;color:#526077'
        );
        this.openDays = this.timeline.map((day) => day.key);
        this.timeline.forEach((day) => {
            add(page.body, 'h2', day.label, 'font-size:12px;margin:14px 0 4px;border-bottom:1px solid #cbd5e1;break-after:avoid');
            day.events.forEach((line) => {
                const row = add(page.body, 'div', null, 'padding:5px 0;break-inside:avoid');
                add(row, 'b', line.title);
                add(row, 'div', [line.at, line.by, line.reference, ...line.notes].filter(Boolean).join(' · '), 'color:#526077');
                const detail = [line.body, ...line.chips.map((chip) => chip.text ?? [chip.lead, chip.from, '→', chip.to].filter(Boolean).join(' '))].filter(Boolean).join('; ');
                detail && add(row, 'div', detail);
            });
        });

        frame.contentWindow.addEventListener('afterprint', () => frame.remove());
        frame.contentWindow.focus();
        frame.contentWindow.print();
    };
}
