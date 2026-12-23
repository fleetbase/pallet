import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { getOwner } from '@ember/application';
import { registerDestructor } from '@ember/destroyable';
import { defaultTableViewsAdapter } from '@fleetbase/ember-ui/utils/table-views';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import PkComponent from './pk-component';

/** The controller of a list page: what the list shows is in the URL, so a link or the back button brings it back. */
export class PkListController extends Controller {
    queryParams = ['view', 'q', 'group', 'where', 'sort', 'page', 'limit'];
    @tracked view = 'all';
    @tracked q = '';
    @tracked group = '';
    @tracked where = '';
    @tracked sort = '';
    @tracked page = 1;
    @tracked limit = 50;
}

/**
 * A list page: view tabs, a rail, search, filters, columns, selection and paging over one endpoint. A page extends it
 * and says what its columns, tabs, fields and actions are; `<PkList @list={{this}}>` draws it.
 *
 * A column is `{ id, label, align, sort, hidden, cell(row) }`. `cell` gives what one line shows: `{ text, mono, strong,
 * muted, icon, photo, tone, dot }`, or a list of those. `help` names a component drawn after the label in the head.
 *
 * `hasOwnFilters` leaves out the filter button and its chips, for a page that draws them itself under `tools`;
 * `hasNoPicks` leaves out the checkboxes. The block `next` is a last column of buttons, one for each row.
 *
 * A filter field is `{ key, label, type: 'select' | 'number' | 'money' | 'text' | 'date' | 'pick', options, endpoint,
 * ops: [{ id, label, short }], params(op, value) }`.
 */
export default class PkListBase extends PkComponent {
    key = 'list';
    endpoint = '';
    topics = [];
    defaultSort = '-created_at';

    @tracked rows = null;
    @tracked meta = null;
    @tracked counts = {};
    @tracked isLoading = false;
    @tracked picked = {};
    @tracked pickedAll = false;
    @tracked savedViews = [];
    @tracked hiddenColumns = null;

    #searchTimer = null;

    constructor() {
        super(...arguments);
        this.adapter = defaultTableViewsAdapter(getOwner(this));
        this.hiddenColumns = this.currentUser.getOption?.(`pallet-columns-${this.key}`, null) ?? null;
        this.loadViews();
        registerDestructor(this, () => clearTimeout(this.#searchTimer));
    }

    /* ── What the URL says ──────────────────────────────────────────────── */

    get state() {
        return this.args.controller;
    }

    get view() {
        return this.state.view || 'all';
    }

    get sort() {
        return this.state.sort || this.defaultSort;
    }

    get filters() {
        try {
            const list = JSON.parse(this.state.where || '[]');
            return Array.isArray(list) ? list.filter((filter) => this.fieldOf(filter.field)) : [];
        } catch {
            return [];
        }
    }

    fieldOf(key) {
        return this.fields.find((field) => field.key === key);
    }

    /** Sets part of the URL; anything but the page goes back to page 1 and drops the selection. */
    go = (patch) => {
        const next = 'page' in patch ? patch : { ...patch, page: 1 };
        Object.entries(next).forEach(([key, value]) => {
            if (this.state[key] !== value) {
                this.state[key] = value;
            }
        });
        this.clearPicked();
    };

    /* ── What a page overrides ──────────────────────────────────────────── */

    get columns() {
        return [];
    }

    get tabs() {
        return [];
    }

    get fields() {
        return [];
    }

    /** A class for a row, for one that needs attention. */
    rowClass = () => '';

    /** What every request for this list carries. */
    get baseParams() {
        return {};
    }

    open(/* row */) {}

    /** Reads the counts the tabs and the rail show. */
    async loadCounts() {}

    /* ── Rows ───────────────────────────────────────────────────────────── */

    /** The filters alone, as the server takes them: for the list, its counts, an export or a bulk change. */
    paramsFor(filters) {
        return filters.reduce((params, filter) => ({ ...params, ...this.fieldOf(filter.field).params(filter.op, filter.value) }), {});
    }

    get savedView() {
        return this.savedViews.find((view) => view.id === this.view) ?? null;
    }

    get scope() {
        return {
            ...this.baseParams,
            view: this.savedView || this.view === 'all' ? null : this.view,
            group: this.state.group || null,
            query: this.state.q || null,
            ...this.paramsFor(this.filters),
        };
    }

    get params() {
        return { ...this.scope, sort: this.sort, page: this.state.page || 1, limit: this.state.limit || 50 };
    }

    get signature() {
        return JSON.stringify(this.params);
    }

    load = async () => {
        this.isLoading = true;
        this.loadError = null;
        const body = await this.read('body', () => this.api.get(this.endpoint, this.params));
        if (this.isDestroying) {
            return;
        }

        this.isLoading = false;
        if (body) {
            this.rows = this.rowsOf(body);
            this.meta = body.meta ?? null;
            this.api.trail = { ...this.api.trail, [this.topics[0]]: this.rows.map((row) => row.public_id ?? row.id) };
        }
    };

    rowsOf(body) {
        return Array.isArray(body) ? body : (body.data ?? Object.values(body).find((value) => Array.isArray(value)) ?? []);
    }

    start = () => {
        this.load();
        this.loadCounts();
        this.listen(this.topics, () => this.refresh());
    };

    refresh = () => {
        this.load();
        this.loadCounts();
        this.countViews();
    };

    get total() {
        return this.meta?.total ?? this.rows?.length ?? 0;
    }

    get isFirstLoad() {
        return this.rows === null && !this.loadError;
    }

    get isNarrowed() {
        return Boolean(this.state.q || this.state.group || this.filters.length || this.view !== 'all');
    }

    get paginatesInTaskbar() {
        return shellState.isCanvas;
    }

    goPage = (page) => this.go({ page });

    get lastPage() {
        return this.meta?.last_page ?? 1;
    }

    get range() {
        const { from, to, total } = this.meta ?? {};
        return total ? `${from}–${to} of ${total}` : '';
    }

    step = (by) => this.go({ page: Math.min(this.lastPage, Math.max(1, Number(this.state.page || 1) + by)) });

    search = (event) => {
        const { value } = event.target;
        clearTimeout(this.#searchTimer);
        this.#searchTimer = setTimeout(() => this.go({ q: value.trim() }), 250);
    };

    sortBy = (column) => {
        if (column.sort) {
            this.go({ sort: this.sort === column.sort ? `-${column.sort}` : column.sort });
        }
    };

    sortOf = (column) => (!column.sort ? null : this.sort === column.sort ? 'ascending' : this.sort === `-${column.sort}` ? 'descending' : 'none');

    setLimit = (event) => this.go({ limit: Number(event.target.value) });

    clearAll = () => this.go({ q: '', group: '', where: '', view: 'all' });

    /* ── Columns ────────────────────────────────────────────────────────── */

    get allColumns() {
        const hidden = this.hiddenColumns;
        return this.columns.map((column) => ({ ...column, isHidden: hidden ? hidden.includes(column.id) : Boolean(column.hidden) }));
    }

    get shownColumns() {
        return this.allColumns.filter((column) => !column.isHidden);
    }

    get columnCount() {
        return this.shownColumns.length + 1;
    }

    toggleColumn = (column) => {
        const hidden = this.allColumns.filter((candidate) => (candidate.id === column.id ? !candidate.isHidden : candidate.isHidden)).map((candidate) => candidate.id);
        if (hidden.length < this.columns.length) {
            this.setHidden(hidden);
        }
    };

    setHidden = (hidden) => {
        this.hiddenColumns = hidden;
        this.currentUser.setOption?.(`pallet-columns-${this.key}`, hidden);
    };

    resetColumns = () => this.setHidden(null);

    /* ── Selection ──────────────────────────────────────────────────────── */

    idOf(row) {
        return row.uuid ?? row.id;
    }

    isPicked = (row) => Boolean(this.picked[this.idOf(row)]);

    get pickedRows() {
        return Object.values(this.picked);
    }

    get pickedIds() {
        return Object.keys(this.picked);
    }

    get pickedCount() {
        return this.pickedAll ? this.total : this.pickedIds.length;
    }

    get isPagePicked() {
        return Boolean(this.rows?.length) && this.rows.every((row) => this.isPicked(row));
    }

    get isPartPicked() {
        return this.pickedIds.length > 0 && !this.isPagePicked;
    }

    /** What a bulk request is about: the rows picked, or everything the list matches. */
    get target() {
        return this.pickedAll ? { all: true, ...this.api.clean(this.scope) } : { ids: this.pickedIds };
    }

    togglePick = (row) => {
        const id = this.idOf(row);
        const { [id]: was, ...rest } = this.picked;
        this.picked = was ? rest : { ...this.picked, [id]: row };
        this.pickedAll = false;
    };

    togglePage = () => {
        this.pickedAll = false;
        this.picked = this.isPagePicked || this.isPartPicked ? {} : Object.fromEntries(this.rows.map((row) => [this.idOf(row), row]));
    };

    pickAll = () => {
        this.picked = Object.fromEntries(this.rows.map((row) => [this.idOf(row), row]));
        this.pickedAll = true;
    };

    clearPicked = () => {
        if (this.pickedIds.length) {
            this.picked = {};
        }
        this.pickedAll = false;
    };

    /**
     * Tells the table's scroller whether columns are hidden to its left or right, so the pinned
     * first column and actions only draw their edge while something passes under them. Written
     * as data attributes: the element's class is the template's.
     */
    watchSides = (element) => {
        const update = () => {
            const { scrollLeft, clientWidth, scrollWidth } = element;
            element.toggleAttribute('data-pk-left', scrollLeft > 1);
            element.toggleAttribute('data-pk-right', scrollLeft + clientWidth < scrollWidth - 1);
        };
        const sizes = new ResizeObserver(update);
        const rows = new MutationObserver(update);
        sizes.observe(element);
        rows.observe(element, { childList: true, subtree: true });
        element.addEventListener('scroll', update, { passive: true });
        registerDestructor(this, () => {
            sizes.disconnect();
            rows.disconnect();
        });
        update();
    };

    /** Puts a number or reference on the clipboard and says so. */
    copyText = async (text) => {
        try {
            await navigator.clipboard.writeText(String(text));
            this.flow.toast({ text: this.intl.t('pallet.ui.kit.text-copied', { text }) });
        } catch {
            this.flow.toast({ text: this.intl.t('pallet.ui.kit.could-not-copy'), tone: 'crit' });
        }
    };

    openRow = (row, event) => {
        if (!event.target.closest('button,a,input,label')) {
            this.open(row);
        }
    };

    openKey = (row, event) => {
        if (event.key === 'Enter' && event.target === event.currentTarget) {
            this.open(row);
        }
    };

    /* ── Filters ────────────────────────────────────────────────────────── */

    setFilters = (filters) => this.go({ where: filters.length ? JSON.stringify(filters) : '', ...(this.savedView ? { view: 'all' } : {}) });

    dropFilter = (index) => this.setFilters(this.filters.filter((_, at) => at !== index));

    clearFilters = () => this.setFilters([]);

    get chips() {
        return this.filters.map((filter, index) => {
            const field = this.fieldOf(filter.field);
            const op = field.ops?.find((candidate) => candidate.id === filter.op);
            return { index, label: field.label, text: `${op?.short ? `${op.short} ` : ''}${filter.text ?? filter.value}` };
        });
    }

    countFor = async (filters) => {
        const body = await this.api.get(this.endpoint, {
            ...this.baseParams,
            view: this.savedView || this.view === 'all' ? null : this.view,
            query: this.state.q,
            ...this.paramsFor(filters),
            limit: 1,
        });
        return body.meta?.total ?? this.rowsOf(body).length;
    };

    /* ── Saved views ────────────────────────────────────────────────────── */

    async loadViews() {
        if (!this.adapter) {
            return;
        }

        const { views } = await this.adapter.loadViews(`pallet-${this.key}`);
        if (!this.isDestroying) {
            this.savedViews = views;
            this.countViews();
        }
    }

    async countViews() {
        const counted = await Promise.all(
            this.savedViews.map(async (view) => {
                if (view.filters.count === false) {
                    return view;
                }

                const body = await this.api
                    .get(this.endpoint, { ...this.baseParams, ...this.paramsFor(this.parse(view.filters.where)), query: view.filters.q, group: view.filters.group, limit: 1 })
                    .catch(() => null);
                return { ...view, count: body?.meta?.total ?? null };
            })
        );
        if (!this.isDestroying && counted.length) {
            this.savedViews = counted;
        }
    }

    parse(where) {
        try {
            return JSON.parse(where || '[]').filter((filter) => this.fieldOf(filter.field));
        } catch {
            return [];
        }
    }

    get allTabs() {
        return [...this.tabs, ...this.savedViews.map((view) => ({ id: view.id, label: view.name, count: view.filters.count === false ? null : view.count, view }))];
    }

    goTab = (tab) => {
        if (tab.view) {
            const { filters, sort, table } = tab.view;
            const hidden = Object.entries(table?.columns ?? {}).filter(([, column]) => column.hidden);
            this.hiddenColumns = hidden.length ? hidden.map(([id]) => id) : this.hiddenColumns;
            this.go({ view: tab.id, where: filters.where ?? '', q: filters.q ?? '', group: filters.group ?? '', sort: sort ?? '' });
            return;
        }

        this.go({ view: tab.id, ...(this.savedView ? { where: '', q: '', group: '', sort: '' } : {}) });
    };

    saveView = (filters = this.filters) =>
        this.flow.dialog(
            'pk-save-view',
            { list: this, filters },
            {
                width: 380,
                label: this.intl.t('pallet.ui.kit.save-view'),
                onClose: (view) => {
                    if (view) {
                        this.loadViews().then(() => this.goTab({ id: view.id, view }));
                    }
                },
            }
        );

    async writeView({ name, shared, count, filters }) {
        const columns = Object.fromEntries(this.allColumns.map((column) => [column.id, { hidden: column.isHidden }]));
        return this.adapter.saveView(`pallet-${this.key}`, {
            name,
            shared,
            filters: { where: filters.length ? JSON.stringify(filters) : '', q: this.state.q, group: this.state.group, count },
            table: { columns },
            sort: this.sort,
        });
    }

    deleteView = async (view) => {
        await this.adapter.deleteView(`pallet-${this.key}`, view.id);
        if (this.view === view.id) {
            this.go({ view: 'all', where: '' });
        }
        this.savedViews = this.savedViews.filter((candidate) => candidate.id !== view.id);
    };

    /* ── The card a row shows while the pointer rests on it ─────────────── */

    @tracked hovered = null;
    #hoverTimer = null;

    hover = (row, event) => {
        if (!this.hasHover) {
            return;
        }
        const anchor = event.currentTarget;
        const { clientX } = event;
        clearTimeout(this.#hoverTimer);
        this.#hoverTimer = setTimeout(() => {
            if (!this.isDestroying && anchor.isConnected) {
                const box = anchor.getBoundingClientRect();
                this.hovered = { row, box, x: clientX };
            }
        }, 450);
    };

    unhover = () => {
        clearTimeout(this.#hoverTimer);
        this.hovered = null;
    };

    placeHover = (element) => {
        element.showPopover?.();
        const { box, x } = this.hovered;
        const below = box.bottom + 4;
        const top = below + element.offsetHeight > window.innerHeight - 8 ? box.top - 4 - element.offsetHeight : below;
        element.style.left = `${Math.max(8, Math.min(x + 12, window.innerWidth - element.offsetWidth - 8))}px`;
        element.style.top = `${top}px`;
    };
}
