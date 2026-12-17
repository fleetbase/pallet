import PkComponent, { tracked } from '../../utils/pk-component';
import { currencies } from '@fleetbase/ember-ui/utils/get-currency';
import { taskbarState } from '@fleetbase/ember-ui/utils/taskbar';

const PAGE = 100;
/** How long a finished import stays in the taskbar. */
const KEEP_JOB = 300000;
/** Columns that say where or how much stock there is: an import never takes those. */
const STOCK = /\b(bin|location|shelf|qty|quantity|stock|on hand|available)\b/i;
const NOTES = /note|remark|comment|detail/i;

/** Brings products in from a file: read it, say what each column is, look at every row, then import what is sound. */
export default class ProductImportComponent extends PkComponent {
    @tracked step = 0;
    @tracked session = null;
    @tracked options = null;
    @tracked mapping = [];
    /** Columns chosen here rather than matched, by index. */
    @tracked chosen = [];
    @tracked isOver = false;
    @tracked saveName = '';
    @tracked review = null;
    @tracked filter = 'all';
    @tracked shown = PAGE;
    @tracked previewed = null;
    @tracked skipErrors = true;
    @tracked result = null;
    @tracked undone = null;
    /** The latest import, while it can still be undone. */
    @tracked last = null;

    accepts = '.csv,.txt,.xlsx,.xls';
    currencies = [
        ...new Map(currencies.filter((currency) => !currency.hidden).map((currency) => [currency.code, { id: currency.code, name: currency.code, title: currency.title }])).values(),
    ].sort((one, other) => one.name.localeCompare(other.name));

    constructor() {
        super(...arguments);
        this.read('last', async () => (await this.api.get('products/import/last')).import);
        this.args.guard?.(() =>
            this.session && !this.result && this.busy !== 'import'
                ? {
                      title: this.intl.t('pallet.ui.productimport.stop-this-import'),
                      body: this.intl.t('pallet.ui.productimport.nothing-has-been-imported-yet'),
                      accept: this.intl.t('pallet.ui.productimport.stop'),
                      cancel: this.intl.t('pallet.ui.productimport.keep-going'),
                      icon: 'warning',
                  }
                : null
        );
    }

    get steps() {
        return [
            this.intl.t('pallet.ui.productimport.upload'),
            this.intl.t('pallet.ui.productimport.map-columns'),
            this.intl.t('pallet.ui.productimport.review'),
            this.intl.t('pallet.ui.productimport.import'),
        ];
    }

    go = (step) => {
        if (!this.result && !this.busy) {
            this.step = step;
            this.error = null;
        }
    };

    /* ── The file ───────────────────────────────────────────────────────── */

    choose = (event) => {
        const [file] = event.target.files;
        event.target.value = '';
        this.readFile(file);
    };

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    out = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.readFile(event.dataTransfer.files[0]);
    };

    async readFile(file) {
        if (!file) {
            return;
        }
        const session = await this.act('upload', () => this.api.upload('products/import', file));
        if (session) {
            this.options = this.options ?? { ...session.options };
            this.take(session);
            this.review = null;
            this.step = 0;
        }
    }

    take(session) {
        this.session = session;
        this.mapping = session.columns.map((column) => column.field ?? null);
        this.chosen = [];
    }

    forget = () => {
        this.session = null;
        this.review = null;
        this.error = null;
    };

    get fileNote() {
        const { rows, columns, size } = this.session;
        return [
            this.intl.t('pallet.ui.productimport.count-rows', { count: rows }),
            this.intl.t('pallet.ui.productimport.count-columns', { count: columns.length }),
            size && (size >= 1048576 ? `${this.f.num(Math.round(size / 104857.6) / 10)} MB` : `${this.f.num(Math.max(1, Math.round(size / 1024)))} KB`),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    template = () => this.act('template', () => this.api.download('products/import/template', {}, { fileName: 'products-template.csv' }));

    /* ── Options ────────────────────────────────────────────────────────── */

    get modes() {
        return [
            { id: 'update', name: this.intl.t('pallet.ui.productimport.update-existing-products-when-the-sku') },
            { id: 'create', name: this.intl.t('pallet.ui.productimport.only-create-new-products') },
            { id: 'update_only', name: this.intl.t('pallet.ui.productimport.only-update-existing-products') },
        ];
    }

    get unknowns() {
        return [
            { id: 'create', name: this.intl.t('pallet.ui.productimport.create-them') },
            { id: 'leave', name: this.intl.t('pallet.ui.productimport.leave-the-product-uncategorised') },
            { id: 'error', name: this.intl.t('pallet.ui.productimport.stop-the-row-with-an-error') },
        ];
    }

    get currencyPick() {
        return this.options.currency ? { id: this.options.currency, name: this.options.currency } : null;
    }

    titleOf = (currency) => currency.title;
    setCurrency = (currency) => this.put('options', 'currency', currency.id);

    get savedNote() {
        const saved = this.session.mappings.find((mapping) => mapping.name === this.session.saved);
        return saved
            ? this.intl.t('pallet.ui.productimport.used-last-on-date-applies-by', { date: this.f.date(saved.used_at) })
            : this.session.mappings.length
              ? this.intl.t('pallet.ui.productimport.or-choose-one-saved-from-an')
              : this.intl.t('pallet.ui.productimport.save-one-in-the-next-step');
    }

    useSaved = async (event) => {
        const name = event.target.value || null;
        const session = await this.act('mapping', () => this.api.put(`products/import/${this.session.id}/mapping`, { name }));
        if (session) {
            this.take(session);
        }
    };

    /* ── Columns ────────────────────────────────────────────────────────── */

    get columns() {
        return this.session.columns.map((column, index) => {
            const field = this.mapping[index];
            const isIgnored = field === 'ignore';
            const isOwn = this.chosen.includes(index);
            let source = { text: this.intl.t('pallet.ui.productimport.choose-or-ignore'), tone: 'pk-warn' };
            if (isIgnored) {
                source = { note: STOCK.test(column.header) ? this.intl.t('pallet.ui.productimport.ignored-stock-comes-from-receive') : this.intl.t('pallet.ui.productimport.ignored') };
            } else if (field === 'dimensions') {
                source = { text: this.intl.t('pallet.ui.productimport.split-into-3-fields'), tone: 'pk-info' };
            } else if (field) {
                source = {
                    text: isOwn
                        ? this.intl.t('pallet.ui.productimport.chosen-here')
                        : column.source === 'saved'
                          ? this.intl.t('pallet.ui.productimport.from-saved-mapping')
                          : this.intl.t('pallet.ui.productimport.matched-by-name'),
                    tone: 'pk-neu',
                };
            }
            return { ...column, index, field, isIgnored, source, choices: this.session.fields.map((one) => ({ ...one, isUsed: one.key !== field && this.mapping.includes(one.key) })) };
        });
    }

    get mapped() {
        return this.mapping.filter((field) => field && field !== 'ignore').length;
    }

    get unmapped() {
        return this.mapping.filter((field) => !field).length;
    }

    get ignored() {
        return this.mapping.filter((field) => field === 'ignore').length;
    }

    setField = (index, event) => {
        this.mapping = this.mapping.map((field, at) => (at === index ? event.target.value || null : field));
        this.chosen = [...new Set([...this.chosen, index])];
        this.error = null;
    };

    ignoreRest = () => {
        this.mapping = this.mapping.map((field) => field ?? 'ignore');
    };

    get suggestion() {
        const column = this.mapping.includes('description') ? null : this.columns.find((one) => !one.field && NOTES.test(one.header));
        return column ? this.intl.t('pallet.ui.productimport.name-could-map-to-description', { name: column.header }) : null;
    }

    get hasKey() {
        return this.options.mode === 'update_only'
            ? this.mapping.includes('sku')
            : this.options.mode === 'create'
              ? this.mapping.includes('name')
              : this.mapping.includes('name') || this.mapping.includes('sku');
    }

    get canReview() {
        return !this.unmapped && this.hasKey;
    }

    saveMapping = async (close) => {
        const name = this.saveName.trim();
        const done = await this.act('saveMapping', () => this.api.post(`products/import/${this.session.id}/mapping`, { name, mapping: this.mapping }));
        if (done) {
            this.session = { ...this.session, mappings: done.mappings, saved: done.saved };
            this.flow.toast({ text: this.intl.t('pallet.ui.productimport.saved-the-mapping-name', { name }) });
            this.saveName = '';
            close();
        }
    };

    toMap = () => {
        this.error = null;
        this.step = 1;
    };

    /* ── Review ─────────────────────────────────────────────────────────── */

    toReview = async () => {
        const review = await this.act('review', () => this.api.put(`products/import/${this.session.id}`, { mapping: this.mapping, options: this.options }));
        if (review) {
            this.review = review;
            this.filter = review.counts.error ? 'error' : 'all';
            this.shown = PAGE;
            this.previewed = null;
            this.step = 2;
        }
    };

    isWarned = (row) => row.action !== 'error' && row.warnings.some((warning) => !(warning.field === 'category' && row.values.new_category));

    get filters() {
        const { rows, counts } = this.review;
        return [
            { id: 'all', name: this.intl.t('pallet.ui.productimport.all'), count: rows.length },
            { id: 'new', name: this.intl.t('pallet.ui.productimport.new'), count: counts.new },
            { id: 'update', name: this.intl.t('pallet.ui.productimport.updates'), count: counts.update },
            { id: 'error', name: this.intl.t('pallet.ui.productimport.errors'), count: counts.error },
            { id: 'warning', name: this.intl.t('pallet.ui.productimport.warnings'), count: rows.filter(this.isWarned).length },
        ];
    }

    setFilter = (id) => {
        this.filter = id;
        this.shown = PAGE;
    };

    get matching() {
        const { filter } = this;
        return this.review.rows.filter((row) => filter === 'all' || (filter === 'warning' ? this.isWarned(row) : row.action === filter));
    }

    get rows() {
        const { f } = this;
        const actions = {
            new: [this.intl.t('pallet.ui.productimport.new'), 'pk-ok'],
            update: [this.intl.t('pallet.ui.productimport.update'), 'pk-info'],
            error: [this.intl.t('pallet.ui.productimport.error'), 'pk-crit'],
            skip: [this.intl.t('pallet.ui.productimport.skipped'), 'pk-neu'],
            same: [this.intl.t('pallet.ui.productimport.no-change'), 'pk-neu'],
        };
        return this.matching.slice(0, this.shown).map((row) => {
            const isError = row.action === 'error';
            const isWarned = this.isWarned(row);
            const [action, tone] = isWarned && ['new', 'update'].includes(row.action) ? [this.intl.t('pallet.ui.productimport.warning'), 'pk-warn'] : actions[row.action];
            return {
                ...row,
                isError,
                isWarned,
                action,
                tone,
                kind: row.action,
                priceText: Number(row.price) > 0 ? f.money(row.price, row.currency) : '—',
                problem: this.problemOf(row),
                isPreviewed: this.preview?.line === row.line,
            };
        });
    }

    problemOf(row) {
        if (row.action === 'error') {
            return row.errors.map((error) => [error.message, error.fix].filter(Boolean).join(' ')).join(' ');
        }
        const parts = row.warnings.map((warning) => warning.message);
        if (row.action === 'update' && row.changes.length) {
            parts.unshift(
                this.intl.t('pallet.ui.productimport.count-fields-change-fields', { count: row.changes.length, fields: row.changes.map((change) => this.fieldName(change.field)).join(', ') })
            );
        }
        if (row.action === 'skip') {
            parts.unshift(row.uuid ? this.intl.t('pallet.ui.productimport.the-sku-already-exists') : this.intl.t('pallet.ui.productimport.no-product-has-this-sku'));
        }
        return parts.join(' · ') || '—';
    }

    get moreCount() {
        return Math.max(0, this.matching.length - this.shown);
    }

    more = () => {
        this.shown += PAGE * 5;
    };

    get newCategories() {
        return this.review.categories ?? [];
    }

    get newCategoryNote() {
        const names = this.newCategories;
        return names.length > 2 ? `${names.slice(0, 2).join(', ')}…` : names.join(', ') || this.intl.t('pallet.ui.productimport.none');
    }

    fieldName = (key) =>
        this.session.fields.find((field) => field.key === key || `${field.key}_uuid` === key)?.label ??
        (key === 'length' || key === 'width' || key === 'height' ? this.intl.t('pallet.ui.productimport.size') : this.f.label(key));

    pickRow = (row) => {
        this.previewed = row.line;
    };

    get preview() {
        const { rows } = this.review;
        return rows.find((row) => row.line === this.previewed && row.changes.length) ?? rows.find((row) => row.action === 'update' && row.changes.length);
    }

    get previewChanges() {
        const { preview, f } = this;
        const write = (value, field) => {
            if (value === null || value === undefined || value === '') {
                return null;
            }
            const type = this.session.fields.find((one) => one.key === field)?.type;
            return type === 'money'
                ? f.money(value, preview.currency)
                : typeof value === 'boolean' || type === 'boolean'
                  ? value && value !== '0'
                      ? this.intl.t('pallet.ui.productimport.yes')
                      : this.intl.t('pallet.ui.productimport.no')
                  : Array.isArray(value)
                    ? value.join(', ')
                    : String(value);
        };
        return preview.changes.map((change) => ({
            key: change.field,
            name: this.fieldName(change.field),
            from: write(change.from, change.field),
            to: write(change.to, change.field) ?? '—',
        }));
    }

    downloadErrors = () => this.act('download', () => this.api.download(`products/import/${this.session.id}/problems`, {}, { fileName: 'rows-to-fix.csv' }));

    get ready() {
        return this.review.counts.new + this.review.counts.update;
    }

    get canImport() {
        return this.ready > 0 && (this.skipErrors || !this.review.counts.error);
    }

    /* ── Import ─────────────────────────────────────────────────────────── */

    /** Goes on when the sheet is closed: the job in the taskbar says how it ended. */
    import = async () => {
        const { api, flow, session, ready } = this;
        const total = session.rows;
        const job = taskbarState.startJob(`pallet-import-${session.id}`, {
            label: this.intl.t('pallet.ui.productimport.importing'),
            title: this.intl.t('pallet.ui.productimport.import-products'),
            detail: session.file,
            status: 'running',
            group: this.intl.t('pallet.ui.productimport.jobs'),
            icon: { letter: 'P', color: 'var(--fb-mod-pallet)' },
        });
        const started = Date.now();
        const text = {
            done: (count, skipped) => this.intl.t('pallet.ui.productimport.count-of-total-rows-skipped-skipped', { count, total, skipped }),
            title: this.intl.t('pallet.ui.productimport.import-products'),
        };
        this.step = 3;
        const result = await this.act('import', async () => {
            try {
                return await api.post(`products/import/${session.id}/commit`);
            } catch (error) {
                job.update({ status: 'failed', detail: api.message(error) });
                setTimeout(() => job.finish(), KEEP_JOB);
                if (this.isDestroying) {
                    flow.toast({ text: api.message(error), tone: 'crit' });
                }
                throw error;
            }
        });
        if (!result) {
            if (!this.isDestroying) {
                this.step = 2;
            }
            return;
        }
        const { created, changed, skipped, failed } = result.summary;
        job.update({ status: 'done', progress: 100, label: text.title, detail: text.done(created + changed, skipped + failed) });
        setTimeout(() => job.finish(), KEEP_JOB);
        api.changed('products', 'categories');
        if (!this.isDestroying) {
            this.result = { ...result, seconds: Math.max(1, Math.round((Date.now() - started) / 1000)), ready };
        }
    };

    get counts() {
        return this.result.summary;
    }

    get brought() {
        return this.counts.created + this.counts.changed;
    }

    get left() {
        return this.counts.skipped + this.counts.failed;
    }

    get resultNote() {
        const { created, changed, categories } = this.counts;
        return [
            this.intl.t('pallet.ui.productimport.count-products-created', { count: created }),
            this.intl.t('pallet.ui.productimport.count-updated', { count: changed }),
            this.intl.t('pallet.ui.productimport.count-categories-created', { count: categories }),
            this.intl.t('pallet.ui.productimport.count-rows-skipped', { count: this.left }),
        ].join(', ');
    }

    get undoNote() {
        return this.intl.t('pallet.ui.productimport.until-time-only-rows-nobody-has', { time: this.f.when(this.result.undo_until) });
    }

    undo = async () => {
        const undone = await this.act('undo', () => this.api.post(`change-sets/${this.result.id}/undo`));
        if (undone) {
            this.undone = undone;
            this.api.changed('products', 'categories');
        }
    };

    get lastNote() {
        const { created, changed } = this.last.summary;
        return this.intl.t('pallet.ui.productimport.when-created-created-changed-updated', { when: this.f.when(this.last.at), created, changed });
    }

    undoLast = async () => {
        const undone = await this.act('undo', () => this.api.post(`change-sets/${this.last.id}/undo`));
        if (undone) {
            this.last = null;
            this.api.changed('products', 'categories');
            const kept = undone.kept.length;
            this.flow.toast({
                text: kept ? this.intl.t('pallet.ui.productimport.import-undone-except-count-products-changed', { count: kept }) : this.intl.t('pallet.ui.productimport.import-undone'),
            });
        }
    };

    get keptNote() {
        return this.undone.kept.map((row) => `${row.name} (${row.reason})`).join(', ');
    }

    openCreated = () => {
        const today = new Date();
        const day = [today.getFullYear(), String(today.getMonth() + 1).padStart(2, '0'), String(today.getDate()).padStart(2, '0')].join('-');
        this.args.close(true);
        this.openRoute('catalog.products.index', {
            queryParams: { view: 'all', q: '', group: '', sort: '-created_at', page: 1, where: JSON.stringify([{ field: 'created', op: 'from', value: day }]) },
        });
    };

    receive = () => {
        this.args.close(true);
        this.openRoute('orders.purchase-orders.index');
    };
}
