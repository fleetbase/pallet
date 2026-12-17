import PkComponent, { tracked } from '../../utils/pk-component';
import { codeOf, combinationsOf, keyOf, nameOf, patternOf, skuOf, strangersIn } from '../../utils/variant-names';

const MOST_OPTIONS = 3;
const MOST = 100;
let counter = 0;

const blank = () => ({ id: ++counter, name: '', display: 'select', values: [], text: '' });

/** Makes a product’s variants from its options: values, the combinations that exist, their SKUs, prices and barcodes, and where stock goes. */
export default class ProductGenerateComponent extends PkComponent {
    @tracked setup = null;
    @tracked variants = null;
    @tracked step = 0;
    @tracked options = [];
    /** The combinations that are not made, by key. */
    @tracked off = [];
    @tracked pattern = null;
    @tracked draft = { price: '', barcodes: 'ean', stock: 'unassigned', one: '', split: {} };
    @tracked codes = [];
    /** SKUs and barcodes typed over on the review, by `key:field`. */
    @tracked fixes = {};
    @tracked answer = null;
    dragged = null;
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.isTouched
                ? {
                      title: this.intl.t('pallet.ui.variants.leave-without-creating-the-variants'),
                      body: this.intl.t('pallet.ui.variants.the-options-and-values-you-entered'),
                      accept: this.intl.t('pallet.ui.variants.leave'),
                      danger: true,
                  }
                : null
        );
    }

    isTouched = false;
    scroller = null;

    keepScroller = (element) => {
        this.scroller = element;
    };

    get product() {
        return this.args.args.product;
    }

    get path() {
        return `products/${this.product.public_id}`;
    }

    async start() {
        const [setup] = await Promise.all([
            this.read('setup', () => this.api.get(`${this.path}/options`)),
            this.read('variants', async () => {
                const body = await this.api.get(`${this.path}/variants`);
                return Array.isArray(body) ? body : (body.data ?? Object.values(body).find((value) => Array.isArray(value)) ?? []);
            }),
        ]);
        if (setup && !this.isDestroying) {
            this.options = setup.options.length ? setup.options.map((option) => this.take(option)) : [blank()];
        }
    }

    take(option, isKnown = true) {
        return {
            ...blank(),
            name: option.name,
            display: option.display ?? 'select',
            was: isKnown ? option.name : null,
            values: option.values.map((row) => ({ ...row, code: row.code ?? codeOf(row.value), change: row.price_change ? this.f.toMajor(row.price_change) : '' })),
        };
    }

    get sku() {
        return this.setup?.sku ?? this.product.sku;
    }

    get steps() {
        return [
            this.intl.t('pallet.ui.variants.options'),
            this.intl.t('pallet.ui.variants.combinations'),
            this.intl.t('pallet.ui.variants.skus-and-prices'),
            this.intl.t('pallet.ui.variants.review'),
        ];
    }

    /* ── 1 · Options ────────────────────────────────────────────────────── */

    /** How a shop shows an option, when an extension that has one is there. */
    get displays() {
        return this.extensions.collect('product', 'optionDisplays', this.extensions.t)[0];
    }

    get lines() {
        const used = new Map();
        (this.variants ?? []).forEach((variant) =>
            Object.entries(variant.option_values ?? {}).forEach(([name, value]) => used.set(name, new Set([...(used.get(name) ?? []), String(value)])))
        );
        return this.options.map((option, index) => ({
            ...option,
            index,
            isUsed: Boolean(option.was && used.has(option.was)),
            chips: option.values.map((row) => ({ ...row, isUsed: Boolean(option.was && used.get(option.was)?.has(row.value)) })),
        }));
    }

    get others() {
        return this.variants?.length || this.options.some((option) => option.values.length)
            ? []
            : (this.setup?.others ?? []).slice(0, 3).map((other) => ({ ...other, names: other.options.map((option) => option.name).join(', ') }));
    }

    copyFrom = (other) => {
        this.isTouched = true;
        this.options = other.options.slice(0, MOST_OPTIONS).map((option) => this.take(option, false));
    };

    get left() {
        return MOST_OPTIONS - this.options.length;
    }

    get named() {
        return this.options.filter((option) => option.name.trim() && option.values.length).map((option) => ({ ...option, name: option.name.trim() }));
    }

    get sum() {
        const counts = this.named.map((option) => option.values.length);
        return { text: counts.join(' × '), count: counts.length ? counts.reduce((all, count) => all * count, 1) : 0, isLong: counts.length > 1 };
    }

    get optionProblem() {
        const names = this.options.map((option) => option.name.trim().toLowerCase()).filter(Boolean);
        if (new Set(names).size < names.length) {
            return this.intl.t('pallet.ui.variants.two-options-have-the-same-name');
        }
        const nameless = this.options.find((option) => !option.name.trim() && option.values.length);
        if (nameless) {
            return this.intl.t('pallet.ui.variants.name-the-option-that-has-value', { value: nameless.values[0].value });
        }
        return this.sum.count > MOST ? this.intl.t('pallet.ui.variants.count-variants-is-more-than-the', { count: this.sum.count, most: MOST }) : null;
    }

    change(id, changes) {
        this.isTouched = true;
        this.error = null;
        this.options = this.options.map((option) => (option.id === id ? { ...option, ...changes } : option));
    }

    setName = (line, event) => this.change(line.id, { name: event.target.value });
    setDisplay = (line, event) => this.change(line.id, { display: event.target.value });
    setText = (line, event) => this.change(line.id, { text: event.target.value });

    /** Enter or a comma adds what is typed; a pasted list adds every value in it. */
    onValueKey = (line, event) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            this.addValues(line);
        } else if (event.key === 'Backspace' && !line.text && line.chips.length && !line.chips.at(-1).isUsed) {
            this.removeValue(line, line.chips.at(-1).value);
        }
    };

    addValues = (line) => {
        const option = this.options.find((row) => row.id === line.id);
        const have = new Set(option.values.map((row) => row.value.toLowerCase()));
        const added = option.text
            .split(/[,\n\t]/)
            .map((value) => value.trim())
            .filter((value) => value && !have.has(value.toLowerCase()) && have.add(value.toLowerCase()));
        if (option.text) {
            this.change(line.id, { text: '', values: [...option.values, ...added.map((value) => ({ value, code: codeOf(value), change: '' }))] });
        }
    };

    removeValue = (line, value) => this.change(line.id, { values: this.options.find((row) => row.id === line.id).values.filter((row) => row.value !== value) });

    addOption = () => {
        this.isTouched = true;
        this.options = [...this.options, blank()];
    };

    removeOption = (line) => {
        this.isTouched = true;
        this.options = this.options.length > 1 ? this.options.filter((option) => option.id !== line.id) : [blank()];
    };

    place(from, to) {
        if (from !== to && to >= 0 && to < this.options.length) {
            const options = [...this.options];
            options.splice(to, 0, ...options.splice(from, 1));
            this.isTouched = true;
            this.options = options;
        }
    }

    grab = (line, event) => {
        this.dragged = line.index;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', line.name);
    };

    over = (event) => {
        if (this.dragged !== null) {
            event.preventDefault();
        }
    };

    drop = (line, event) => {
        if (this.dragged !== null) {
            event.preventDefault();
            this.place(this.dragged, line.index);
            this.dragged = null;
        }
    };

    nudge = (line, event) => {
        const by = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (by) {
            event.preventDefault();
            this.place(line.index, line.index + by);
        }
    };

    /* ── 2 · Combinations ───────────────────────────────────────────────── */

    /** The variants there are now; a new option gives them its first value, as the server does. */
    get there() {
        const firsts = Object.fromEntries(this.named.map((option) => [option.name, option.values[0].value]));
        return new Set((this.variants ?? []).map((variant) => keyOf({ ...firsts, ...(variant.option_values ?? {}) })));
    }

    get combinations() {
        const { named, there, off } = this;
        return named.length
            ? combinationsOf(named)
                  .map((values) => ({ values, key: keyOf(values), name: nameOf(named, values) }))
                  .map((row) => ({ ...row, isThere: there.has(row.key), isOn: !there.has(row.key) && !off.includes(row.key) }))
            : [];
    }

    /** The first option down, the second across, the third listed in each cell. */
    get grid() {
        const [down, across] = this.named;
        if (!down) {
            return null;
        }

        const state = (cells) => {
            const open = cells.filter((cell) => !cell.isThere);
            const on = open.filter((cell) => cell.isOn).length;
            return { keys: open.map((cell) => cell.key), isOn: open.length > 0 && on === open.length, isSome: on > 0 && on < open.length, isLocked: !open.length };
        };
        const { combinations } = this;
        const at = (option, value) => combinations.filter((row) => row.values[option.name] === value);
        return {
            corner: across ? `${down.name} \\ ${across.name}` : down.name,
            columns: across ? across.values.map(({ value }) => ({ value, ...state(at(across, value)) })) : [],
            rows: down.values.map(({ value }) => {
                const cells = at(down, value);
                return {
                    value,
                    ...state(cells),
                    cells: across
                        ? across.values.map((other) => ({ value: other.value, items: cells.filter((cell) => cell.values[across.name] === other.value) }))
                        : [{ value, items: cells }],
                };
            }),
        };
    }

    get picked() {
        return this.combinations.filter((row) => row.isOn);
    }

    get made() {
        return this.combinations.filter((row) => row.isThere).length;
    }

    get leftOut() {
        const names = this.combinations.filter((row) => !row.isOn && !row.isThere).map((row) => row.name);
        return names.length ? this.intl.t('pallet.ui.variants.count-not-made-names', { count: names.length, names: names.slice(0, 6).join(', ') + (names.length > 6 ? '…' : '') }) : '';
    }

    toggle = (keys, isOn) => {
        this.isTouched = true;
        this.off = isOn ? [...new Set([...this.off, ...keys])] : this.off.filter((key) => !keys.includes(key));
    };

    toggleOne = (item) => this.toggle([item.key], item.isOn);

    /* ── 3 · SKUs, prices, barcodes ─────────────────────────────────────── */

    get usual() {
        return patternOf(this.named);
    }

    get format() {
        return this.pattern ?? this.usual;
    }

    get strangers() {
        return strangersIn(this.format, this.named).join(', ');
    }

    setPattern = (event) => {
        this.pattern = event.target.value;
    };

    get hasPrice() {
        return Number(this.product.unit_price) > 0;
    }

    get base() {
        return this.f.toMinor(this.draft.price) ?? (this.hasPrice ? Number(this.product.unit_price) : null);
    }

    /** Whether the base price goes on the product itself: only when it has none. */
    get setsPrice() {
        return !this.hasPrice && this.f.toMinor(this.draft.price) > 0;
    }

    get priceNote() {
        if (!this.hasPrice) {
            return this.intl.t('pallet.ui.variants.the-product-has-none-sets-it');
        }
        return this.f.toMinor(this.draft.price) === null
            ? this.intl.t('pallet.ui.variants.empty-uses-the-products-price', { price: this.f.money(this.product.unit_price, this.product.currency) })
            : this.intl.t('pallet.ui.variants.for-these-variants-the-product-keeps', { price: this.f.money(this.product.unit_price, this.product.currency) });
    }

    get valueRows() {
        return this.options
            .filter((option) => option.name.trim())
            .flatMap((option) => option.values.map((row) => ({ ...row, option: option.name, id: option.id, key: `${option.id}:${row.value}` })));
    }

    setValue(row, changes) {
        const option = this.options.find((candidate) => candidate.id === row.id);
        this.change(row.id, { values: option.values.map((value) => (value.value === row.value ? { ...value, ...changes } : value)) });
    }

    setCode = (row, event) => this.setValue(row, { code: event.target.value.trim().toUpperCase() });
    setChange = (row, event) => this.setValue(row, { change: event.target.value });

    get rows() {
        const { named, base, picked } = this;
        const own = this.f.toMinor(this.draft.price);
        return picked.map((row, index) => {
            const change = named.reduce((sum, option) => sum + (this.f.toMinor(option.values.find((value) => value.value === row.values[option.name])?.change) ?? 0), 0);
            // A price the product has too is left empty, so the variant goes on following the product.
            const isOwn = change !== 0 || (this.hasPrice && own !== null && own !== Number(this.product.unit_price));
            return {
                index,
                key: row.key,
                name: row.name,
                values: row.values,
                sku: this.fixes[`${row.key}:sku`] ?? (skuOf(this.format, this.sku, named, row.values) || null),
                barcode: this.fixes[`${row.key}:barcode`] ?? (this.draft.barcodes === 'ean' ? (this.codes[index] ?? null) : null),
                price: base === null ? null : Math.max(0, base + change),
                isOwn,
            };
        });
    }

    async loadCodes() {
        const count = this.picked.length;
        // Read again each time: another product may have taken a number since.
        if (this.draft.barcodes === 'ean') {
            await this.read('codes', async () => (await this.api.get('products/next-codes', { count })).barcodes);
        }
    }

    setBarcodes = (event) => {
        this.put('draft', 'barcodes', event.target.value);
        this.loadCodes();
    };

    /* ── 4 · Review ─────────────────────────────────────────────────────── */

    get body() {
        return {
            options: this.named.map((option) => ({
                name: option.name,
                display: option.display,
                values: option.values.map((row) => ({ value: row.value, code: row.code, color: row.color, price_change: this.f.toMinor(row.change) || null })),
            })),
            rows: this.rows.map((row) => ({ name: row.name, sku: row.sku, barcode: row.barcode, unit_price: row.isOwn ? row.price : null, option_values: row.values })),
            unit_price: this.setsPrice ? this.base : null,
        };
    }

    check = () => this.read('answer', () => this.api.post(`${this.path}/variants/generate`, { ...this.body, dry_run: true }));

    get problems() {
        return (this.answer?.problems ?? []).map((problem) => {
            const row = this.rows[problem.index];
            return { ...problem, key: `${row?.key}:${problem.field}`, name: row?.name, value: row?.[problem.field], canFix: ['sku', 'barcode'].includes(problem.field) };
        });
    }

    get conflicts() {
        return this.problems.filter((problem) => problem.field === 'sku').length;
    }

    fix = (problem, event) => {
        const value = event?.target ? event.target.value.trim() : problem.suggestion;
        this.fixes = { ...this.fixes, [problem.key]: value || null };
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.check(), 300);
    };

    get units() {
        return this.setup?.unassigned ?? 0;
    }

    get free() {
        return Math.max(0, this.units - (this.setup?.held ?? 0));
    }

    get given() {
        return this.rows.reduce((sum, row) => sum + (this.draft.split[row.key] ?? 0), 0);
    }

    choose = (key, value) => this.put('draft', key, value);

    pickOne = (event) => {
        this.draft = { ...this.draft, stock: 'one', one: event.target.value };
    };

    setSplit = (row, event) => {
        const quantity = event.target.value === '' ? null : Math.max(0, parseInt(event.target.value, 10) || 0);
        this.put('draft', 'split', { ...this.draft.split, [row.key]: quantity });
    };

    get stock() {
        const { stock, one, split } = this.draft;
        if (stock === 'one') {
            return {
                mode: 'one',
                index: Math.max(
                    0,
                    this.rows.findIndex((row) => row.key === one)
                ),
            };
        }
        return stock === 'split' ? { mode: 'split', split: Object.fromEntries(this.rows.filter((row) => split[row.key]).map((row) => [row.index, split[row.key]])) } : { mode: 'unassigned' };
    }

    /* ── Between steps ──────────────────────────────────────────────────── */

    get canNext() {
        return [this.named.length > 0 && !this.optionProblem, this.picked.length > 0, !this.strangers, false][this.step];
    }

    get canCreate() {
        return Boolean(this.answer) && !this.problems.length && !(this.draft.stock === 'split' && this.given > this.free);
    }

    go = async (step) => {
        this.error = null;
        this.step = step;
        this.scroller?.scrollTo?.(0, 0);
        if (step >= 2) {
            await this.loadCodes();
        }
        if (step === 3) {
            this.answer = null;
            this.check();
        }
    };

    back = () => this.go(this.step - 1);

    next = (event) => {
        event?.preventDefault();
        if (this.step === 0) {
            // What is typed but not entered yet counts as a value.
            this.options.filter((option) => option.text.trim()).forEach((option) => this.addValues(option));
        }
        if (this.step === 3) {
            this.create();
        } else if (this.canNext) {
            this.go(this.step + 1);
        }
    };

    create = async () => {
        if (!this.canCreate) {
            return;
        }

        const { body, product, path, api, flow, setsPrice } = this;
        const result = await this.act('create', () => api.post(`${path}/variants/generate`, { ...body, stock: this.stock }));
        if (!result) {
            return;
        }
        if (result.problems.length) {
            this.answer = result;
            return;
        }

        const text = [
            this.intl.t('pallet.ui.variants.created-count-variants', { count: result.created.length }),
            setsPrice && this.intl.t('pallet.ui.variants.price-set-to-price', { price: this.f.money(this.base, product.currency) }),
            result.moved && this.intl.t('pallet.ui.variants.count-units-moved-to-them', { count: result.moved }),
        ]
            .filter(Boolean)
            .join(' · ');
        const undone = this.intl.t('pallet.ui.variants.the-new-variants-are-gone-again');
        const undo = async () => {
            try {
                const { kept } = await api.post(`${path}/variants/undo`, { ids: result.created });
                if (setsPrice) {
                    await api.put(`products/${product.uuid}`, { product: { unit_price: null } });
                }
                flow.toast(kept.length ? { text: `${kept[0].name}: ${kept[0].reason}`, tone: 'crit' } : undone);
            } catch (error) {
                flow.toast({ text: api.message(error), tone: 'crit' });
            }
            api.changed('products');
        };
        api.changed('products', 'stock');
        flow.toast({ text, action: result.moved ? null : { label: this.intl.t('pallet.ui.variants.undo'), fn: undo } });
        this.args.close(result);
    };
}
