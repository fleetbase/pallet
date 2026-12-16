import ProductFormComponent from './form';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/** Sections that attach to a saved record (stock rows, variants, the Storefront link, files). */
const NEEDS_SAVED_RECORD = ['warehouses', 'variants', 'storefront', 'media'];

const SECTIONS = [
    { id: 'overview', label: 'product.sheet.sections.overview' },
    { id: 'warehouses', group: 'product.sheet.groups.stock', label: 'product.sheet.sections.by-warehouse' },
    { id: 'variants', group: 'product.sheet.groups.stock', label: 'product.sections.variants' },
    { id: 'pricing', group: 'product.sheet.groups.sales', label: 'product.sections.pricing' },
    { id: 'storefront', group: 'product.sheet.groups.sales', label: 'product.sections.storefront' },
    { id: 'measurements', group: 'product.sheet.groups.records', label: 'product.sheet.sections.measurements' },
    { id: 'media', group: 'product.sheet.groups.records', label: 'product.sections.media' },
    { id: 'custom-fields', group: 'product.sheet.groups.records', label: 'product.sheet.sections.custom-fields' },
    { id: 'metadata', group: 'product.sheet.groups.records', label: 'common.metadata' },
];

/**
 * `Product::Sheet` — the product record in one 880px sheet (P1, like the Fleet-Ops
 * vehicle sheet): a grouped section rail beside the section, and in `edit` / `new`
 * the same sections as fields over a save bar. A new product locks the sections
 * that attach to a saved record.
 *
 * It extends the product form so variant, media, category and unit handling stay
 * in one place.
 *
 * - `@resource` the product
 * - `@mode` `view` | `edit` | `new`
 * - `@onSave`, `@onCancel` (the save bar), `@isSaving`
 */
export default class ProductSheetComponent extends ProductFormComponent {
    @service intl;

    #tabs = null;
    #tabsKey = null;
    #categoriesRequested = false;

    /**
     * The form loads the category list as it is built. A product that is only being
     * read never needs it, so the sheet asks for it when the category field renders.
     */
    loadProductCategories() {}

    @action ensureProductCategories() {
        if (this.#categoriesRequested) {
            return;
        }

        this.#categoriesRequested = true;
        return super.loadProductCategories();
    }

    get mode() {
        return this.args.mode ?? 'view';
    }

    get isNew() {
        return this.mode === 'new';
    }

    get isEditing() {
        return this.mode !== 'view';
    }

    get product() {
        return this.args.resource;
    }

    /**
     * The rail. Rebuilt only when the mode or a count changes, so the navigation
     * keeps one array (and the section it has open) across renders.
     */
    get tabs() {
        const variantCount = this.variantCount;
        const mediaCount = this.mediaCount;
        const linked = this.isStorefrontLinked;
        const key = `${this.mode}:${variantCount}:${mediaCount}:${linked}`;

        if (this.#tabs && this.#tabsKey === key) {
            return this.#tabs;
        }

        const intl = this.intl;
        this.#tabsKey = key;
        this.#tabs = SECTIONS.map((section) => {
            const locked = this.isNew && NEEDS_SAVED_RECORD.includes(section.id);
            const classes = [];
            let badge = null;

            if (locked) {
                classes.push('pallet-product-tab-locked');
            } else if (section.id === 'variants') {
                badge = variantCount;
            } else if (section.id === 'media') {
                badge = mediaCount;
            } else if (section.id === 'storefront' && linked) {
                classes.push('pallet-product-tab-linked');
            }

            return {
                id: section.id,
                label: intl.t(section.label),
                group: section.group ? intl.t(section.group) : undefined,
                badge,
                disabled: locked,
                class: classes.join(' '),
            };
        });

        return this.#tabs;
    }

    get variantCount() {
        return Number(this.product?.variants?.length ?? this.product?.variant_count ?? 0);
    }

    get mediaCount() {
        return Number(this.product?.files?.length ?? 0);
    }

    get isStorefrontLinked() {
        return Boolean(this.product?.storefront_product_uuid);
    }

    get hasVariants() {
        return this.variantCount > 0;
    }

    /* ── Stock meter ─────────────────────────────────────────────────────── */

    get availableStock() {
        return Number(this.product?.available_stock ?? 0);
    }

    get reservedStock() {
        return Number(this.product?.reserved_stock ?? 0);
    }

    get totalStock() {
        return Number(this.product?.total_stock ?? 0);
    }

    get reorderPoint() {
        return Number(this.product?.reorder_point ?? 0);
    }

    get reorderQuantity() {
        return Number(this.product?.reorder_quantity ?? 0);
    }

    get isLowStock() {
        return this.reorderPoint > 0 && this.availableStock <= this.reorderPoint;
    }

    /** The bar spans what is on hand, or the reorder point when that is higher, so the mark always sits on it. */
    get meterScale() {
        return Math.max(this.totalStock, this.availableStock + this.reservedStock, this.reorderPoint, 1);
    }

    percentOf(value) {
        return `${Math.min(100, Math.max(0, (value / this.meterScale) * 100)).toFixed(2)}%`;
    }

    get availableWidth() {
        return this.percentOf(this.availableStock);
    }

    get reservedWidth() {
        return this.percentOf(this.reservedStock);
    }

    get reorderOffset() {
        return this.reorderPoint > 0 ? this.percentOf(this.reorderPoint) : null;
    }

    get meterTone() {
        if (this.availableStock <= 0) {
            return 'is-critical';
        }

        return this.isLowStock ? 'is-warn' : 'is-ok';
    }

    /* ── Pricing ─────────────────────────────────────────────────────────── */

    get isOnSale() {
        const sale = Number(this.product?.sale_price ?? 0);
        return sale > 0 && sale !== Number(this.product?.unit_price ?? 0);
    }

    /** Unit price less unit cost, and that as a share of the price; null without both. */
    get margin() {
        const price = Number(this.product?.unit_price ?? 0);
        const cost = Number(this.product?.unit_cost ?? 0);

        if (!price || !cost) {
            return null;
        }

        return { amount: price - cost, percent: Math.round(((price - cost) / price) * 100) };
    }

    get trackingFlags() {
        const product = this.product;

        return [
            product?.is_lot_tracked && 'product.fields.is-lot-tracked',
            product?.is_serialized && 'product.fields.is-serialized',
            product?.is_perishable && 'product.fields.is-perishable',
            product?.requires_quality_check && 'product.fields.requires-qc',
        ].filter(Boolean);
    }

    /* ── Save bar ────────────────────────────────────────────────────────── */

    get isDirty() {
        return Boolean(this.product?.hasDirtyAttributes);
    }

    @action save() {
        return this.args.onSave?.(this.product);
    }

    @action cancel() {
        return this.args.onCancel?.(this.product);
    }
}
