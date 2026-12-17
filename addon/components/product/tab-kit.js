import PkComponent, { tracked } from '../../utils/pk-component';

const MOST = 25;

/** What a kit is made of, how many can be built and from where, and the rules it is picked and sold by. */
export default class ProductTabKitComponent extends PkComponent {
    @tracked kit = null;
    @tracked isEditing = false;
    @tracked dragging = null;
    @tracked over = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['kits', 'stock', 'products'], this.load);
    }

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    most = MOST;
    skuOf = (row) => row.sku;

    load = () => this.read('kit', () => this.api.get(`products/${this.doc.id}/kit`));

    /* ── Components ─────────────────────────────────────────────────────── */

    get rows() {
        const { components = [], buildable = 0 } = this.kit ?? {};
        return components.map((row, index) => ({
            ...row,
            index,
            isLast: index === components.length - 1,
            isDragging: this.dragging === row.id,
            isOver: this.over === row.id && this.dragging !== row.id,
            state:
                row.available <= 0
                    ? { text: this.intl.t('pallet.ui.producttabs.out-of-stock'), tone: 'pk-crit' }
                    : components.length > 1 && row.builds === buildable
                      ? { text: this.intl.t('pallet.ui.producttabs.limits-builds'), tone: 'pk-warn' }
                      : { text: this.intl.t('pallet.ui.producttabs.in-stock'), tone: 'pk-ok' },
        }));
    }

    get canAdd() {
        return this.rows.length < MOST;
    }

    get limit() {
        const { buildable = 0, limited_by: name } = this.kit ?? {};
        const count = this.f.num(buildable);
        return name
            ? this.intl.t('pallet.ui.producttabs.buildable-the-fewest-kits-any-component', { count, name })
            : this.intl.t('pallet.ui.producttabs.buildable-the-fewest-kits-any-component-2', { count });
    }

    toggleEdit = () => {
        this.isEditing = !this.isEditing;
    };

    get path() {
        return `products/${this.doc.id}/components`;
    }

    changed() {
        this.api.changed('kits', 'products', 'stock');
    }

    setQuantity = async (row, event) => {
        const quantity = Math.max(1, parseInt(event.target.value, 10) || row.quantity);
        event.target.value = quantity;
        if (quantity !== row.quantity) {
            const isSaved = await this.act('quantity', () => this.api.put(`${this.path}/${row.id}`, { quantity }));
            if (isSaved) {
                this.changed();
            } else {
                event.target.value = row.quantity;
            }
        }
    };

    add = async (component) => {
        if (component && (await this.act('add', () => this.api.post(this.path, { component: component.uuid, quantity: 1 })))) {
            this.changed();
            this.flow.toast(this.intl.t('pallet.ui.producttabs.name-added-to-the-kit', { name: component.name }));
        }
    };

    remove = async (row) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.producttabs.take-name-out-of-the-kit', { name: row.name }),
            body: this.rows.length === 1 ? this.intl.t('pallet.ui.producttabs.it-is-the-last-component-a') : this.intl.t('pallet.ui.producttabs.kits-that-are-already-built-do'),
            accept: this.intl.t('pallet.ui.producttabs.remove'),
            danger: true,
        });
        if (isSure && (await this.act('remove', () => this.api.delete(`${this.path}/${row.id}`)))) {
            this.changed();
        }
    };

    openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id ?? row.id);

    /* The order is the order the packer sees. Drag the grip, or use the arrow keys on it. */

    grab = (row, event) => {
        this.dragging = row.id;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', row.id);
    };

    passOver = (row, event) => {
        if (this.dragging) {
            event.preventDefault();
            this.over = row.id;
        }
    };

    letGo = () => {
        this.dragging = null;
        this.over = null;
    };

    dropOn = (row, event) => {
        event.preventDefault();
        const from = this.rows.find((candidate) => candidate.id === this.dragging);
        this.letGo();
        if (from) {
            this.place(from.index, row.index);
        }
    };

    nudge = (row, event) => {
        const by = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (by) {
            event.preventDefault();
            this.place(row.index, row.index + by);
        }
    };

    place = async (from, to) => {
        const components = [...this.kit.components];
        if (from === to || to < 0 || to >= components.length) {
            return;
        }

        const before = this.kit;
        components.splice(to, 0, ...components.splice(from, 1));
        this.kit = { ...before, components };
        if (!(await this.act('order', () => this.api.put(this.path, { ids: components.map((row) => row.id) })))) {
            this.kit = before;
        }
    };

    /* ── Stock ──────────────────────────────────────────────────────────── */

    get strip() {
        const { prebuilt = 0, buildable = 0, warehouses = [], rules = {} } = this.kit ?? {};
        const places = warehouses.filter((place) => place.prebuilt > 0).map((place) => place.name);
        const hasVariants = Boolean(this.product.variant_count);
        return [
            {
                label: this.intl.t('pallet.ui.producttabs.pre-built-on-hand'),
                value: prebuilt,
                note: places.length
                    ? [
                          places.length > 1 ? this.intl.t('pallet.ui.producttabs.count-warehouses', { count: places.length }) : places[0],
                          hasVariants && this.intl.t('pallet.ui.producttabs.on-variants'),
                      ]
                          .filter(Boolean)
                          .join(' · ')
                    : this.intl.t('pallet.ui.producttabs.none-built'),
            },
            { label: this.intl.t('pallet.ui.producttabs.buildable-now'), value: buildable, note: this.intl.t('pallet.ui.producttabs.from-components') },
            {
                label: this.intl.t('pallet.ui.producttabs.can-sell'),
                value: rules.sell_beyond ? prebuilt + buildable : prebuilt,
                note: rules.sell_beyond ? this.intl.t('pallet.ui.producttabs.pre-built-buildable') : this.intl.t('pallet.ui.producttabs.pre-built-only'),
            },
        ];
    }

    get canBuild() {
        return !this.doc.isArchived && (this.kit?.warehouses ?? []).some((place) => place.buildable > 0);
    }

    get canTakeApart() {
        return (this.kit?.warehouses ?? []).some((place) => place.prebuilt > 0);
    }

    build = (mode) =>
        this.flow.dialog(
            'product/kit-build',
            { product: this.product, kit: this.kit, mode },
            { width: 640, label: mode === 'assemble' ? this.intl.t('pallet.ui.producttabs.assemble-kits') : this.intl.t('pallet.ui.producttabs.disassemble-kits') }
        );

    /* ── Rules ──────────────────────────────────────────────────────────── */

    get rules() {
        const rules = this.kit?.rules ?? {};
        return [
            { key: 'pick_as_one', label: this.intl.t('pallet.ui.producttabs.pick-as-one-line'), note: this.intl.t('pallet.ui.producttabs.components-listed-under-the-kit-on') },
            { key: 'partial_builds', label: this.intl.t('pallet.ui.producttabs.allow-partial-build'), note: this.intl.t('pallet.ui.producttabs.fulfil-what-is-buildable-backorder-the') },
            { key: 'sell_beyond', label: this.intl.t('pallet.ui.producttabs.sell-beyond-pre-built'), note: this.intl.t('pallet.ui.producttabs.count-buildable-kits-as-available') },
        ].map((row) => ({ ...row, isOn: Boolean(rules[row.key]) }));
    }

    toggleRule = async (row) => {
        const before = this.kit;
        const rules = { ...before.rules, [row.key]: !row.isOn };
        this.kit = { ...before, rules };
        if (await this.act('rules', () => this.api.put(`products/${this.doc.id}/kit-rules`, rules))) {
            this.api.changed('kits');
        } else {
            this.kit = before;
        }
    };

    /** What the parts would cost a customer one by one, when they are all priced in the kit’s currency. */
    get partsPrice() {
        const rows = this.kit?.components ?? [];
        const isPriced = rows.length && rows.every((row) => Number(row.unit_price) > 0 && (!row.currency || row.currency === this.product.currency));
        return isPriced ? rows.reduce((sum, row) => sum + Number(row.unit_price) * row.quantity, 0) : null;
    }

    get priceNote() {
        return this.intl.t('pallet.ui.producttabs.own-price-own-components-add-up', {
            own: this.f.money(this.product.unit_price || null, this.product.currency),
            parts: this.f.money(this.partsPrice, this.product.currency),
        });
    }
}
