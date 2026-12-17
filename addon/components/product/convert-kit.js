import PkComponent, { tracked } from '../../utils/pk-component';

const MOST = 25;

/** Makes a product a kit: what it is built from, what happens to the units it already has, and what that changes. */
export default class ProductConvertKitComponent extends PkComponent {
    @tracked step = 0;
    @tracked lines = [];
    @tracked stock = 'keep';
    @tracked rules = { pick_as_one: true, sell_beyond: true, partial_builds: false };
    @tracked kit = null;
    @tracked ending = null;

    most = MOST;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.lines.length && !this.isDone
                ? {
                      title: this.intl.t('pallet.ui.productflows.leave-without-converting'),
                      body: this.intl.t('pallet.ui.productflows.the-components-you-chose-are-not'),
                      accept: this.intl.t('pallet.ui.productflows.leave'),
                      cancel: this.intl.t('pallet.ui.productflows.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    get product() {
        return this.args.args.product;
    }

    async load() {
        await Promise.all([this.read('kit', () => this.api.get(`products/${this.product.uuid}/kit`)), this.read('ending', () => this.api.get(`products/${this.product.uuid}/ending`))]);
    }

    get steps() {
        return [this.intl.t('pallet.ui.productflows.components'), this.intl.t('pallet.ui.productflows.stock-and-rules'), this.intl.t('pallet.ui.productflows.confirm')];
    }

    /* ── Components ─────────────────────────────────────────────────────── */

    get parts() {
        return this.lines.map((line) => ({ ...line, builds: line.quantity > 0 ? Math.floor(Math.max(0, line.product.available_stock ?? 0) / line.quantity) : 0, isTwice: false }));
    }

    get buildable() {
        return this.parts.length ? Math.min(...this.parts.map((part) => part.builds)) : 0;
    }

    get limit() {
        return this.parts.find((part) => part.builds === this.buildable)?.product;
    }

    get params() {
        return { component_for: this.product.uuid };
    }

    metaOf = (product) => [product.sku, this.intl.t('pallet.ui.productflows.count-available', { count: this.f.num(product.available_stock) })].filter(Boolean).join(' · ');

    add = (product) => {
        if (product && this.lines.length < MOST && !this.lines.some((line) => line.product.uuid === product.uuid)) {
            this.lines = [...this.lines, { product, quantity: 1 }];
        }
        this.error = null;
    };

    setQuantity = (product, event) => {
        const quantity = Math.max(0, parseInt(event.target.value, 10) || 0);
        this.lines = this.lines.map((line) => (line.product.uuid === product.uuid ? { ...line, quantity } : line));
    };

    remove = (product) => {
        this.lines = this.lines.filter((line) => line.product.uuid !== product.uuid);
    };

    get isFull() {
        return this.lines.length >= MOST;
    }

    /* ── Stock and rules ────────────────────────────────────────────────── */

    get blockers() {
        return this.kit?.blockers ?? [];
    }

    get isHeld() {
        return this.blockers.some((blocker) => blocker.kind === 'reservations');
    }

    get otherBlockers() {
        return this.blockers.filter((blocker) => blocker.kind !== 'reservations');
    }

    get heldFor() {
        return [...new Set((this.ending?.active_holds ?? []).map((hold) => hold.order).filter(Boolean))].join(', ');
    }

    get isStale() {
        return this.ending && this.ending.stale_holds.length === this.ending.holds;
    }

    release = async () => {
        for (const hold of this.ending.active_holds) {
            if (!(await this.act('release', () => this.api.post(`inventory-reservations/${hold.id}/release`)))) {
                return;
            }
        }
        this.api.changed('reservations', 'stock');
        await this.load();
    };

    get ruleRows() {
        return [
            { id: 'pick_as_one', name: this.intl.t('pallet.ui.productflows.pick-as-one-line'), note: this.intl.t('pallet.ui.productflows.off-its-components-are-picked-one') },
            { id: 'sell_beyond', name: this.intl.t('pallet.ui.productflows.sell-beyond-pre-built'), note: this.intl.t('pallet.ui.productflows.count-buildable-kits-as-available') },
            { id: 'partial_builds', name: this.intl.t('pallet.ui.productflows.allow-partial-build'), note: this.intl.t('pallet.ui.productflows.build-what-the-components-allow-when') },
        ].map((rule) => ({ ...rule, isOn: this.rules[rule.id] }));
    }

    toggleRule = (rule) => {
        this.rules = { ...this.rules, [rule.id]: !rule.isOn };
    };

    /* ── Going on ───────────────────────────────────────────────────────── */

    get canGo() {
        return this.step === 0 ? this.lines.length > 0 && this.lines.every((line) => line.quantity > 0) : !this.blockers.length && Boolean(this.kit);
    }

    next = () => {
        this.step += 1;
    };

    back = () => {
        this.step -= 1;
        this.error = null;
    };

    go = (step) => {
        this.step = step;
    };

    get sub() {
        const { name } = this.product;
        return this.lines.length
            ? this.intl.t('pallet.ui.productflows.name-count-components', { name, count: this.lines.length })
            : this.kit?.on_hand
              ? this.intl.t('pallet.ui.productflows.name-count-on-hand', { name, count: this.f.num(this.kit.on_hand) })
              : name;
    }

    get isApart() {
        return this.kit.on_hand > 0 && this.stock === 'disassemble';
    }

    get prebuilt() {
        return this.isApart ? 0 : this.kit.on_hand;
    }

    /** Taking the units apart adds their components to what can be built. */
    get buildableAfter() {
        if (!this.isApart) {
            return this.buildable;
        }
        return Math.min(...this.parts.map((part) => Math.floor((Math.max(0, part.product.available_stock ?? 0) + this.kit.on_hand * part.quantity) / part.quantity)));
    }

    get gained() {
        return this.parts.map((part) => `+${this.f.num(this.kit.on_hand * part.quantity)} ${part.product.name}`).join(', ');
    }

    save = async () => {
        const body = { components: this.lines.map((line) => ({ component: line.product.uuid, quantity: line.quantity })), stock: this.stock, rules: this.rules };
        const done = await this.act('save', () => this.api.post(`products/${this.product.uuid}/kit`, body));
        if (done) {
            this.isDone = true;
            this.api.changed('products', 'stock');
            this.flow.toast({ text: this.intl.t('pallet.ui.productflows.name-is-a-kit-now-count', { name: this.product.name, count: this.f.num(done.buildable) }) });
            this.args.close(done);
        }
    };
}
