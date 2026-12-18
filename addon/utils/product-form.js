import { cached } from '@glimmer/tracking';
import { registerDestructor } from '@ember/destroyable';
import { currencies } from '@fleetbase/ember-ui/utils/get-currency';
import PkComponent, { tracked } from './pk-component';
import { labelTemplates, checkDigit, symbology } from './product-labels';
import { customBlank, customMapOf, customRowsOf, customSame } from '../components/pk-custom-fields';

const IMAGE = /^image\//;
const LARGEST = 10 * 1024 * 1024;
const MOST_FILES = 25;
const MONEY = ['unit_price', 'sale_price', 'unit_cost', 'declared_value'];
const NUMBERS = ['weight', 'length', 'width', 'height', 'reorder_point', 'reorder_quantity', 'min_quantity', 'max_quantity', 'shelf_life_days'];
const FLAGS = ['is_lot_tracked', 'is_perishable', 'is_serialized', 'requires_quality_check'];
const TEXTS = ['name', 'description', 'sku', 'barcode', 'internal_id', 'uom', 'currency', 'status', 'label_template', 'weight_unit', 'dimensions_unit'];
/** Every field that can differ, in the order the sheet shows them. */
const KEYS = [
    'name',
    'category',
    'description',
    'files',
    'photo',
    'currency',
    ...MONEY,
    'sku',
    'barcode',
    'internal_id',
    'uom',
    ...FLAGS,
    'shelf_life_days',
    'weight',
    'weight_unit',
    'length',
    'width',
    'height',
    'dimensions_unit',
    'reorder_point',
    'reorder_quantity',
    'min_quantity',
    'max_quantity',
    'custom',
    'meta',
    'status',
    'supplier',
    'tags',
    'stocked_in',
    'label_template',
];
/** Pallet's own keys in a product's meta, which are no one's to edit by hand. */
const RESERVED = ['duplicated_from', 'options', 'kit_rules', 'archived_at', 'status_before_archive', 'setup', 'supplier_rules'];

let staged = 0;

/** A WEBP as a PNG: the company's storage does not take WEBP. */
async function storable(file) {
    if (file.type !== 'image/webp') {
        return file;
    }

    const bitmap = await createImageBitmap(file);
    const canvas = Object.assign(document.createElement('canvas'), { width: bitmap.width, height: bitmap.height });
    canvas.getContext('2d').drawImage(bitmap, 0, 0);
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
    return new File([blob], file.name.replace(/\.webp$/i, '.png'), { type: 'image/png' });
}

/**
 * What creating and editing a product share: the values being typed beside the saved ones, what differs, the live
 * checks of SKU and barcode, files that wait for the save, and the save itself.
 */
export default class ProductForm extends PkComponent {
    @tracked info = null;
    @tracked categories = [];
    @tracked draft = null;
    @tracked base = null;
    /** The organization's custom fields for products, as `<PkCustomFields>` reports them. */
    @tracked customFields = [];
    /** Counts the discards, so the custom field inputs are drawn from what is saved again. */
    @tracked customRound = 0;
    /** What the server said of the SKU and barcode typed last. */
    @tracked checks = {};
    @tracked tag = '';
    @tracked mediaError = null;
    @tracked isOver = false;
    #timer = null;
    #root = null;

    labels = labelTemplates.call(this);
    currencies = [...new Map(currencies.filter((currency) => !currency.hidden).map((currency) => [currency.code, currency])).values()]
        .sort((one, other) => one.code.localeCompare(other.code))
        .map(({ code, title }) => ({ id: code, name: code, title }));

    constructor() {
        super(...arguments);
        this.args.guard?.(() => this.guard());
        this.listen('categories', () => this.loadCategories());
        this.hostRouter.on('routeWillChange', this.onRoute);
        window.addEventListener('beforeunload', this.onUnload);
        registerDestructor(this, () => {
            this.hostRouter.off('routeWillChange', this.onRoute);
            window.removeEventListener('beforeunload', this.onUnload);
            clearTimeout(this.#timer);
            this.draft?.files.forEach((file) => file.isNew && URL.revokeObjectURL(file.url));
        });
    }

    get isEditing() {
        return Boolean(this.info?.product);
    }

    async load(id) {
        this.loadCategories();
        const info = await this.read('info', () => this.api.get('products/editor', { id }));
        if (info && !this.isDestroying) {
            this.base = this.fieldsOf(info);
            this.draft = this.base;
        }
        return info;
    }

    loadCategories() {
        return this.read('categories', async () => {
            const { categories } = await this.api.get('product-categories');
            const byId = new Map(categories.map((category) => [category.uuid, category]));
            const path = (category) => (category ? [...path(byId.get(category.parent_uuid)), category.name] : []);
            return categories.map((category) => ({ ...category, path: path(category).join(' › ') }));
        });
    }

    /** The saved product as the fields hold it. */
    fieldsOf({ product, custom_field_values: values, settings }) {
        const saved = product ?? { status: settings.status ?? 'active', currency: settings.currency, files: [], meta: {} };
        const draft = {
            category: saved.category ?? null,
            supplier: saved.supplier ?? null,
            tags: saved.tags ?? [],
            stocked_in: saved.stocked_in ?? [],
            custom: customMapOf(values),
            photo: saved.photo_uuid ?? null,
        };
        TEXTS.forEach((key) => (draft[key] = saved[key] ?? ''));
        MONEY.forEach((key) => (draft[key] = Number(saved[key]) ? this.f.toMajor(saved[key], saved.currency || settings.currency) : ''));
        NUMBERS.forEach((key) => (draft[key] = saved[key] === null || saved[key] === undefined ? '' : String(Number(saved[key]))));
        FLAGS.forEach((key) => (draft[key] = Boolean(saved[key])));
        draft.is_kit = Boolean(saved.is_kit);
        draft.status = draft.status || 'active';
        draft.uom = draft.uom || 'each';
        draft.currency = draft.currency || settings.currency || this.f.homeCurrency();
        draft.weight_unit = draft.weight_unit || 'kg';
        draft.dimensions_unit = draft.dimensions_unit || 'mm';
        draft.label_template = draft.label_template || settings.label || '100x50';
        draft.meta = Object.entries(saved.meta ?? {})
            .filter(([key, value]) => !RESERVED.includes(key) && (value === null || typeof value !== 'object'))
            .map(([key, value]) => ({ key, value: String(value ?? '') }));
        draft.files = (saved.files ?? []).map((file) => ({
            id: file.uuid,
            url: file.url,
            name: file.original_filename,
            isImage: IMAGE.test(file.content_type ?? ''),
            kind: file.caption ?? '',
        }));
        return draft;
    }

    /* ── What changed ───────────────────────────────────────────────────── */

    get names() {
        return {
            name: this.intl.t('pallet.ui.productedit.name'),
            category: this.intl.t('pallet.ui.productedit.category'),
            description: this.intl.t('pallet.ui.productedit.description'),
            files: this.intl.t('pallet.ui.productedit.media'),
            photo: this.intl.t('pallet.ui.productedit.primary-image'),
            currency: this.intl.t('pallet.ui.productedit.currency'),
            unit_price: this.intl.t('pallet.ui.productedit.unit-price'),
            sale_price: this.intl.t('pallet.ui.productedit.sale-price'),
            unit_cost: this.intl.t('pallet.ui.productedit.unit-cost'),
            declared_value: this.intl.t('pallet.ui.productedit.declared-value'),
            sku: this.intl.t('pallet.ui.productedit.sku'),
            barcode: this.intl.t('pallet.ui.productedit.barcode'),
            internal_id: this.intl.t('pallet.ui.productedit.internal-id'),
            uom: this.intl.t('pallet.ui.productedit.unit-of-measure'),
            is_lot_tracked: this.intl.t('pallet.ui.productedit.lot-tracking'),
            is_perishable: this.intl.t('pallet.ui.productedit.perishable'),
            is_serialized: this.intl.t('pallet.ui.productedit.serial-numbers'),
            requires_quality_check: this.intl.t('pallet.ui.productedit.quality-check'),
            shelf_life_days: this.intl.t('pallet.ui.productedit.shelf-life'),
            weight: this.intl.t('pallet.ui.productedit.weight'),
            weight_unit: this.intl.t('pallet.ui.productedit.weight-unit'),
            length: this.intl.t('pallet.ui.productedit.length'),
            width: this.intl.t('pallet.ui.productedit.width'),
            height: this.intl.t('pallet.ui.productedit.height'),
            dimensions_unit: this.intl.t('pallet.ui.productedit.size-unit'),
            reorder_point: this.intl.t('pallet.ui.productedit.reorder-point'),
            reorder_quantity: this.intl.t('pallet.ui.productedit.reorder-quantity'),
            min_quantity: this.intl.t('pallet.ui.productedit.minimum'),
            max_quantity: this.intl.t('pallet.ui.productedit.maximum'),
            custom: this.intl.t('pallet.ui.productedit.custom-fields'),
            meta: this.intl.t('pallet.ui.productedit.metadata'),
            status: this.intl.t('pallet.ui.productedit.status'),
            supplier: this.intl.t('pallet.ui.productedit.preferred-supplier'),
            tags: this.intl.t('pallet.ui.productedit.tags'),
            stocked_in: this.intl.t('pallet.ui.productedit.stocked-in'),
            label_template: this.intl.t('pallet.ui.productedit.label-template'),
        };
    }

    same(key) {
        const plain = (value) => (value && typeof value === 'object' && !Array.isArray(value) && value.uuid ? value.uuid : value);
        const { [key]: one } = this.draft;
        const { [key]: other } = this.base;
        if (key === 'custom') {
            return customSame(one, other);
        }
        if (MONEY.includes(key) || NUMBERS.includes(key)) {
            return one === other || (one !== '' && other !== '' && Number(one) === Number(other));
        }
        return JSON.stringify(plain(one)) === JSON.stringify(plain(other));
    }

    @cached
    get dirty() {
        return this.draft && this.base ? KEYS.filter((key) => !this.same(key)) : [];
    }

    isDirty = (key) => this.dirty.includes(key);
    dirtyClass = (key) => (this.isEditing && this.isDirty(key) ? 'pk-dirty' : '');

    get dirtyNames() {
        return this.dirty.map((key) => this.names[key].toLowerCase().replace('sku', 'SKU').replace(' id', ' ID'));
    }

    /** A value as the leave dialog and "was …" write it. */
    say = (key, from) => {
        const { [key]: value } = from;
        const none = this.intl.t('pallet.ui.productedit.not-set');
        if (value === '' || value === null || value === undefined) {
            return none;
        }
        if (typeof value === 'boolean') {
            return value ? this.intl.t('pallet.ui.productedit.on') : this.intl.t('pallet.ui.productedit.off');
        }
        switch (key) {
            case 'category':
            case 'supplier':
                return value.name;
            case 'tags':
                return value.join(', ') || none;
            case 'stocked_in':
                return value.length ? this.warehouseNames(value) : this.intl.t('pallet.ui.productedit.all-warehouses');
            case 'files':
                return this.intl.t('pallet.ui.productedit.count-files', { count: value.length });
            case 'photo':
                return from.files.find((file) => file.id === value)?.name ?? this.draft.files.find((file) => file.id === value)?.name ?? none;
            case 'meta':
                return this.intl.t('pallet.ui.productedit.count-keys', { count: value.length });
            case 'custom':
                return (
                    this.customFields
                        .filter((field) => !customBlank(value, field.uuid))
                        .map((field) => (typeof value[field.uuid] === 'object' || String(value[field.uuid]).startsWith('file:') ? field.label : `${field.label}: ${value[field.uuid]}`))
                        .join(', ') || none
                );
            case 'label_template':
                return this.labels.find((label) => label.id === value)?.name ?? value;
            case 'status':
                return this.f.label(value);
            default:
                return String(value);
        }
    };

    was = (key) =>
        this.isEditing && this.isDirty(key)
            ? this.say(key, this.base) === this.intl.t('pallet.ui.productedit.not-set')
                ? this.intl.t('pallet.ui.productedit.was-not-set')
                : this.intl.t('pallet.ui.productedit.was-value', { value: this.say(key, this.base) })
            : null;

    get changes() {
        return this.dirty.map((key) => ({ key, label: this.names[key], before: this.say(key, this.base), after: this.say(key, this.draft) }));
    }

    discard = () => {
        this.draft.files.forEach((file) => file.isNew && URL.revokeObjectURL(file.url));
        this.draft = this.base;
        this.customRound += 1;
        this.checks = {};
        this.error = null;
        this.mediaError = null;
    };

    /** Asked before the sheet goes: nothing while nothing is unsaved, else the three ways on. */
    guard() {
        if (!this.dirty.length || !this.asksFirst) {
            return null;
        }
        return { ask: () => this.askLeave() };
    }

    asksFirst = true;

    askLeave(sub) {
        return new Promise((resolve) => {
            this.flow.dialog(
                'product/leave',
                { changes: this.changes, sub, isNew: !this.isEditing, canSave: !this.problems.length, save: () => this.store() },
                {
                    width: 520,
                    label: this.intl.t('pallet.ui.productedit.unsaved-changes'),
                    onClose: (answer) => {
                        this.asksFirst = this.asksFirst && answer !== true;
                        resolve(answer === true);
                    },
                }
            );
        });
    }

    /** Going to another page with edits asks first too, then goes on. */
    onRoute = (transition) => {
        if (transition.isAborted || !transition.to || !this.dirty.length || !this.asksFirst) {
            return;
        }

        transition.abort();
        this.askLeave(this.intl.t('pallet.ui.productedit.you-were-about-to-open-another')).then((agreed) => {
            if (agreed) {
                this.args.close(true);
                transition.retry();
            }
        });
    };

    onUnload = (event) => {
        if (this.dirty.length && this.asksFirst) {
            event.preventDefault();
        }
    };

    /* ── Problems and warnings ──────────────────────────────────────────── */

    didPut(field, key) {
        if (key === 'sku' || key === 'barcode') {
            this.checks = { ...this.checks, [key]: null };
            this.checkSoon();
        }
    }

    checkSoon() {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.check(), 300);
    }

    check() {
        const { sku, barcode } = this.draft;
        const ask = {
            sku: sku.trim() && (!this.isEditing || this.isDirty('sku')) ? sku.trim() : null,
            barcode: barcode.trim() && (!this.isEditing || this.isDirty('barcode')) ? barcode.trim() : null,
        };
        if (ask.sku || ask.barcode) {
            return this.read('checks', () => this.api.get('products/check', { ...ask, except: this.info.product?.uuid }));
        }
        return null;
    }

    /** The answer, only while it is about what the field holds now. */
    checkOf(key) {
        const { [key]: answer } = this.checks;
        return answer && answer.value === this.draft[key].trim() ? answer : null;
    }

    get skuCheck() {
        return this.checkOf('sku');
    }

    get skuTaken() {
        return this.skuCheck && !this.skuCheck.available ? this.skuCheck : null;
    }

    get barcodeCheck() {
        return this.checkOf('barcode');
    }

    get barcodeTaken() {
        return this.barcodeCheck && !this.barcodeCheck.available ? this.barcodeCheck : null;
    }

    /** A retail barcode whose last digit is not the one its other digits make. */
    get wrongDigit() {
        const code = this.draft.barcode.trim();
        const digit = this.isDirty('barcode') ? checkDigit(code) : null;
        return digit !== null && digit !== code.slice(-1) ? { digit, code: `${code.slice(0, -1)}${digit}` } : null;
    }

    get symbology() {
        return symbology(this.draft.barcode);
    }

    get isBarcodeGood() {
        return Boolean(this.isDirty('barcode') && this.barcodeCheck?.available && !this.wrongDigit);
    }

    get isSkuGood() {
        return Boolean(this.isDirty('sku') && this.skuCheck?.available);
    }

    @cached
    get problems() {
        const { draft } = this;
        if (!draft) {
            return [];
        }

        const below = draft.min_quantity !== '' && draft.max_quantity !== '' && Number(draft.max_quantity) < Number(draft.min_quantity);
        const missing = this.customFields.filter((field) => field.required && customBlank(draft.custom, field.uuid) && (this.isDirty('custom') || !this.isEditing));
        return [
            !draft.name.trim() && { key: 'name', text: this.intl.t('pallet.ui.productedit.name-is-empty') },
            !draft.sku.trim() && { key: 'sku', text: this.intl.t('pallet.ui.productedit.sku-is-empty') },
            this.skuTaken && { key: 'sku', text: this.intl.t('pallet.ui.productedit.sku-is-taken') },
            this.barcodeTaken && { key: 'barcode', text: this.intl.t('pallet.ui.productedit.barcode-is-taken') },
            this.wrongDigit && { key: 'barcode', text: this.intl.t('pallet.ui.productedit.barcode-check-digit') },
            below && { key: 'max_quantity', text: this.intl.t('pallet.ui.productedit.maximum-is-below-minimum') },
            ...missing.map((field) => ({ key: `custom-${field.uuid}`, text: this.intl.t('pallet.ui.productedit.name-is-needed', { name: field.label }) })),
            ...draft.meta
                .filter((row, index) => row.key.trim() && (RESERVED.includes(row.key.trim()) || draft.meta.findIndex((other) => other.key.trim() === row.key.trim()) !== index))
                .map((row) => ({ key: 'meta', text: this.intl.t('pallet.ui.productedit.metadata-key-name-is-used-twice', { name: row.key }) })),
        ].filter(Boolean);
    }

    hasProblem = (key) => this.problems.some((problem) => problem.key === key);

    get saleIsAbove() {
        const { sale_price: sale, unit_price: price } = this.draft;
        return Number(sale) > 0 && Number(price) > 0 && Number(sale) >= Number(price);
    }

    get costIsAbove() {
        const { unit_cost: cost, unit_price: price } = this.draft;
        return Number(cost) > 0 && Number(price) > 0 && Number(cost) > Number(price);
    }

    get warnings() {
        return this.draft
            ? [
                  this.saleIsAbove && this.intl.t('pallet.ui.productedit.sale-price-is-above-the-unit'),
                  this.costIsAbove && this.intl.t('pallet.ui.productedit.it-costs-more-than-it-sells'),
              ].filter(Boolean)
            : [];
    }

    setRoot = (element) => {
        this.#root = element;
        const onKey = (event) => {
            if (!(event.metaKey || event.ctrlKey) || !element.closest('[data-top="true"]')) {
                return;
            }
            if (event.key.toLowerCase() === 's' || event.key === 'Enter') {
                event.preventDefault();
                this.save();
            }
        };
        window.addEventListener('keydown', onKey);
        registerDestructor(this, () => window.removeEventListener('keydown', onKey));
    };

    goTo = (key) => {
        const place = this.#root?.querySelector(`[data-field="${key}"]`) ?? this.#root?.querySelector(`[data-section="${key}"]`);
        place?.scrollIntoView({ block: 'center' });
        place?.querySelector('input,select,textarea,button')?.focus({ preventScroll: true });
    };

    useSku = () => this.put('draft', 'sku', this.skuTaken.suggestion);
    useDigit = () => this.put('draft', 'barcode', this.wrongDigit.code);

    generate = async (key) => {
        const codes = await this.act('codes', () => this.api.get('products/next-codes', { count: 1, category: this.draft.category?.uuid }));
        if (codes) {
            this.put('draft', key, key === 'sku' ? codes.sku : codes.barcodes[0]);
        }
    };

    /* ── Fields that are not plain text ─────────────────────────────────── */

    symbolNow = () => this.f.symbol(this.draft.currency);

    /** A price as `<PkMoney>` takes it (the stored amount) and gives it back; the draft keeps it as text. */
    amountOf = (key) => this.f.toMinor(this.draft[key], this.draft.currency);
    setAmount = (key) => (amount) => this.put('draft', key, amount === null ? '' : this.f.toMajor(amount, this.draft.currency));

    get currencyPick() {
        return { id: this.draft.currency, name: this.draft.currency };
    }

    get uomPick() {
        return { id: this.draft.uom, name: this.draft.uom };
    }

    get uoms() {
        return [...new Set([this.draft.uom, 'each', 'box', 'case', 'pack', 'pair', 'pallet', 'roll', 'kg', 'm', 'litre', ...(this.info.units ?? [])])]
            .filter(Boolean)
            .map((name) => ({ id: name, name }));
    }

    get category() {
        const { category } = this.draft;
        return category ? (this.categories.find((row) => row.uuid === category.uuid) ?? category) : null;
    }

    pickCurrency = (currency) => this.put('draft', 'currency', currency.id);
    pickUom = (unit) => this.put('draft', 'uom', unit?.name ?? unit);
    pickSupplier = (supplier) => this.put('draft', 'supplier', supplier);
    pathOf = (category) => category?.path ?? category?.name;
    titleOf = (currency) => currency.title;
    countOf = (category) => this.f.num(category.products_total ?? 0);

    /** A new product takes what its category sets for new products. */
    pickCategory = (category) => {
        const defaults = this.isEditing ? null : category?.defaults;
        this.draft = { ...this.draft, category };
        if (defaults) {
            const more = {};
            FLAGS.forEach((flag) => defaults[flag] && (more[flag] = true));
            if (defaults.reorder_point && this.draft.reorder_point === '') {
                more.reorder_point = String(defaults.reorder_point);
            }
            if (category.label_template) {
                more.label_template = category.label_template;
            }
            this.draft = { ...this.draft, ...more };
        }
        this.error = null;
    };

    newCategory = () =>
        this.flow.sheet(
            'product/categories',
            { create: true, onCreated: (category) => !this.isDestroying && this.pickCategory(category) },
            { width: 1000, label: this.intl.t('pallet.ui.productedit.product-categories') }
        );

    warehouseNames(uuids) {
        return this.info.warehouses
            .filter((warehouse) => uuids.includes(warehouse.uuid))
            .map((warehouse) => warehouse.name)
            .join(', ');
    }

    get stockedIn() {
        return this.draft.stocked_in.length ? this.warehouseNames(this.draft.stocked_in) : this.intl.t('pallet.ui.productedit.all-warehouses');
    }

    toggleWarehouse = (uuid) => {
        const { stocked_in: now } = this.draft;
        this.put('draft', 'stocked_in', now.includes(uuid) ? now.filter((one) => one !== uuid) : [...now, uuid]);
    };

    everyWarehouse = () => this.put('draft', 'stocked_in', []);

    tagKey = (event) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            this.addTag();
        } else if (event.key === 'Backspace' && !this.tag && this.draft.tags.length) {
            this.put('draft', 'tags', this.draft.tags.slice(0, -1));
        }
    };

    addTag = () => {
        const tag = this.tag.trim().replace(/,$/, '');
        if (tag && !this.draft.tags.includes(tag)) {
            this.put('draft', 'tags', [...this.draft.tags, tag]);
        }
        this.tag = '';
    };

    removeTag = (tag) =>
        this.put(
            'draft',
            'tags',
            this.draft.tags.filter((one) => one !== tag)
        );

    /* ── Tracking ───────────────────────────────────────────────────────── */

    get tracking() {
        const { draft } = this;
        return [
            {
                flag: 'is_lot_tracked',
                label: this.intl.t('pallet.ui.productedit.lot-tracked'),
                note: this.isEditing ? this.intl.t('pallet.ui.productedit.every-receipt-needs-a-lot-fefo') : this.intl.t('pallet.ui.productedit.lot-on-every-receipt'),
            },
            {
                flag: 'is_perishable',
                label: this.intl.t('pallet.ui.productedit.perishable'),
                note: this.isEditing ? this.intl.t('pallet.ui.productedit.expiry-required-on-receipt') : this.intl.t('pallet.ui.productedit.expiry-on-receipt'),
            },
            {
                flag: 'is_serialized',
                label: this.intl.t('pallet.ui.productedit.serialised'),
                note: this.isEditing ? this.intl.t('pallet.ui.productedit.one-serial-per-unit-scanned-on') : this.intl.t('pallet.ui.productedit.one-serial-per-unit'),
            },
            {
                flag: 'requires_quality_check',
                label: this.isEditing ? this.intl.t('pallet.ui.productedit.quality-check-on-receipt') : this.intl.t('pallet.ui.productedit.quality-check'),
                note: this.isEditing ? this.intl.t('pallet.ui.productedit.received-stock-waits-in-quarantine') : this.intl.t('pallet.ui.productedit.quarantine-on-receipt'),
            },
        ].map((row) => ({ ...row, isOn: draft[row.flag] }));
    }

    /** With stock the rows it touches are confirmed first, and that is saved at once; without, it is a field like any other. */
    toggle = ({ flag, label, isOn }) => {
        if (!this.info.stock.units || flag === 'requires_quality_check') {
            this.put('draft', flag, !isOn);
            return;
        }

        this.flow.dialog(
            'product/tracking',
            { product: this.info.product, flag, label, value: !isOn },
            {
                width: 740,
                label,
                onClose: (done) => {
                    if (done && !this.isDestroying) {
                        this.base = { ...this.base, [flag]: !isOn };
                        this.draft = { ...this.draft, [flag]: !isOn };
                    }
                },
            }
        );
    };

    /* ── Media ──────────────────────────────────────────────────────────── */

    most = MOST_FILES;

    get files() {
        const { files, photo } = this.draft;
        const primary = photo ?? files.find((file) => file.isImage)?.id;
        return files.map((file) => ({ ...file, isPrimary: file.id === primary })).sort((one, other) => Number(other.isPrimary) - Number(one.isPrimary));
    }

    get kinds() {
        return [
            { id: '', name: this.intl.t('pallet.ui.productedit.document') },
            { id: 'spec_sheet', name: this.intl.t('pallet.ui.productedit.spec-sheet') },
            { id: 'safety_data', name: this.intl.t('pallet.ui.productedit.safety-data') },
            { id: 'certificate', name: this.intl.t('pallet.ui.productedit.certificate') },
            { id: 'manual', name: this.intl.t('pallet.ui.productedit.manual') },
            { id: 'drawing', name: this.intl.t('pallet.ui.productedit.drawing') },
        ];
    }

    browse = (event) => {
        this.addFiles([...event.target.files]);
        event.target.value = '';
    };

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    leaveDrop = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.addFiles([...event.dataTransfer.files]);
    };

    addFiles(files) {
        const tooBig = files.find((file) => file.size > LARGEST);
        const wrong = files.find((file) => !/\.(jpe?g|png|webp|pdf|glb)$/i.test(file.name));
        if (tooBig || wrong || this.draft.files.length + files.length > MOST_FILES) {
            this.mediaError = tooBig
                ? this.intl.t('pallet.ui.productedit.name-is-over-10-mb', { name: tooBig.name })
                : wrong
                  ? this.intl.t('pallet.ui.productedit.name-is-not-a-jpg-png', { name: wrong.name })
                  : this.intl.t('pallet.ui.productedit.a-product-keeps-up-to-count', { count: MOST_FILES });
            return;
        }
        this.mediaError = null;
        this.put('draft', 'files', [
            ...this.draft.files,
            ...files.map((file) => ({ id: `new-${++staged}`, isNew: true, file, url: URL.createObjectURL(file), name: file.name, isImage: IMAGE.test(file.type), kind: '' })),
        ]);
    }

    removeFile = (file) => {
        if (file.isNew) {
            URL.revokeObjectURL(file.url);
        }
        this.draft = { ...this.draft, files: this.draft.files.filter((one) => one.id !== file.id), photo: this.draft.photo === file.id ? null : this.draft.photo };
    };

    makePrimary = (file) => this.put('draft', 'photo', file.id);

    setKind = (file, event) =>
        this.put(
            'draft',
            'files',
            this.draft.files.map((one) => (one.id === file.id ? { ...one, kind: event.target.value } : one))
        );

    /* ── Company fields and metadata ────────────────────────────────────── */

    customReady = (fields) => (this.customFields = fields);
    /** A custom field's value as `<CustomField::Input>` gives it; it is sent with the save. */
    setCustom = (value, field) => this.put('draft', 'custom', { ...this.draft.custom, [field.id]: value });
    isCustomBad = (uuid) => this.hasProblem(`custom-${uuid}`);

    addKey = () => this.put('draft', 'meta', [...this.draft.meta, { key: '', value: '' }]);
    setMeta = (index, part, event) =>
        this.put(
            'draft',
            'meta',
            this.draft.meta.map((row, at) => (at === index ? { ...row, [part]: event.target.value } : row))
        );
    removeMeta = (index) =>
        this.put(
            'draft',
            'meta',
            this.draft.meta.filter((row, at) => at !== index)
        );

    /* ── Saving ─────────────────────────────────────────────────────────── */

    /** What the server is sent: every field of a new product, only what changed of a saved one. */
    get payload() {
        const { draft } = this;
        const keys = this.isEditing ? this.dirty : KEYS;
        const data = {};
        const orNull = (value) => (value === '' ? null : value);
        keys.forEach((key) => {
            const { [key]: value } = draft;
            if (MONEY.includes(key)) {
                data[key] = this.f.toMinor(value, draft.currency);
            } else if (NUMBERS.includes(key)) {
                data[key] = value === '' ? null : Number(value);
            } else if (key === 'category' || key === 'supplier') {
                data[`${key}_uuid`] = value?.uuid ?? null;
            } else if (key === 'custom') {
                data.custom_field_values = customRowsOf(value, this.base.custom, this.customFields);
            } else if (key === 'meta') {
                const saved = this.info.product?.meta ?? {};
                const shown = this.base.meta.map((row) => row.key);
                const kept = Object.fromEntries(Object.entries(saved).filter(([name]) => !shown.includes(name)));
                data.meta = { ...kept, ...Object.fromEntries(value.filter((row) => row.key.trim()).map((row) => [row.key.trim(), row.value])) };
            } else if (key !== 'files' && key !== 'photo') {
                data[key] = typeof value === 'string' ? orNull(value.trim()) : value;
            }
        });
        if (!this.isEditing && !Object.keys(data.meta ?? {}).length) {
            delete data.meta;
        }
        return data;
    }

    /** Saves the files that were added, taken off or named, and which image is first. */
    async storeFiles(product) {
        const { draft, base } = this;
        const ids = new Map();
        for (const file of draft.files.filter((one) => one.isNew)) {
            const stored = await this.api.attach(await storable(file.file), {
                subject: { uuid: product.uuid, type: 'pallet:product' },
                type: 'pallet_product',
                path: `pallet-products/${product.public_id}`,
            });
            ids.set(file.id, stored.uuid);
        }
        const idOf = (file) => ids.get(file.id) ?? file.id;
        const kept = new Set(draft.files.map((file) => file.id));
        const remove = base.files.filter((file) => !kept.has(file.id)).map((file) => file.id);
        const kinds = Object.fromEntries(draft.files.filter((file) => file.kind !== (base.files.find((one) => one.id === file.id)?.kind ?? '')).map((file) => [idOf(file), file.kind]));
        if (remove.length || Object.keys(kinds).length) {
            await this.api.put(`products/${product.uuid}/files`, { remove, kinds });
        }
        const first = this.files.find((file) => file.isPrimary);
        const photo = first ? idOf(first) : null;
        if (photo !== (base.photo ?? null)) {
            await this.api.put(`products/${product.uuid}`, { product: { photo_uuid: photo } });
        }
    }

    get hasFileChanges() {
        return !this.same('files') || !this.same('photo');
    }
}
