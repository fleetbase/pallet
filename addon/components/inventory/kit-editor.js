import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * Plans how many kits to build, from what and where they go; or which to break and where the components go.
 * `@args`: `{ kind: 'build' | 'break', kit, warehouse, build }`, `build` being a draft to change.
 */
export default class InventoryKitEditorComponent extends PkComponent {
    @tracked kit = null;
    @tracked warehouse = null;
    @tracked place = null;
    @tracked plan = null;
    @tracked row = null;
    @tracked draft = { quantity: '1', labour: '', note: '', reason: '' };
    @tracked parts = {};

    constructor() {
        super(...arguments);
        const { build, kit, warehouse } = this.args.args;
        if (build) {
            this.kit = build.kit_row;
            this.warehouse = build.site;
            this.place = build.place;
            this.row = build.row;
            this.draft = { quantity: String(build.quantity), labour: this.f.toMajor(build.labour_cost), note: build.note ?? '', reason: build.reason ?? '' };
            this.parts = Object.fromEntries((build.lines ?? []).map((line) => [line.product_uuid, { damaged: line.damaged ?? 0, place: null, put_to: line.put_to ?? null }]));
        } else {
            this.kit = kit ?? null;
            this.warehouse = warehouse ?? null;
        }
        this.loadPlan();
        if (!this.warehouse) {
            this.api.get('warehouses', { limit: 100 }).then(({ warehouses }) => {
                if (!this.isDestroying && !this.warehouse) {
                    this.pickHouse(warehouses.find((one) => one.is_default) ?? warehouses[0]);
                }
            });
        }
        this.args.guard?.(() =>
            this.isDirty
                ? {
                      title: this.intl.t('pallet.ui.kits.leave-without-saving'),
                      body: this.intl.t('pallet.ui.kits.what-you-entered-is-not-kept'),
                      accept: this.intl.t('pallet.ui.kits.leave'),
                      cancel: this.intl.t('pallet.ui.kits.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    @tracked isDirty = false;

    didPut() {
        this.isDirty = true;
    }

    get isBreak() {
        return this.args.args.kind === 'break';
    }

    get title() {
        const { build } = this.args.args;
        return build ? build.number : this.isBreak ? this.intl.t('pallet.ui.kits.break-kits') : this.intl.t('pallet.ui.kits.build-kits');
    }

    get quantity() {
        return Math.max(0, parseInt(this.draft.quantity, 10) || 0);
    }

    loadPlan() {
        if (this.kit && this.warehouse) {
            this.read('plan', async () => {
                const plan = await this.api.get('kit-builds/plan', { kit: this.kit.uuid, warehouse: this.warehouse.uuid, quantity: 1 });
                if (this.isBreak && !plan.locations.some((one) => one.row === this.row)) {
                    this.row = plan.locations[0]?.row ?? null;
                }
                return plan;
            });
        }
    }

    pickKit = (kit) => {
        this.kit = kit;
        this.row = null;
        this.parts = {};
        this.plan = null;
        this.isDirty = true;
        this.error = null;
        this.loadPlan();
    };

    pickHouse = (warehouse) => {
        this.warehouse = warehouse;
        this.place = null;
        this.row = null;
        this.plan = null;
        this.error = null;
        this.loadPlan();
    };

    pickPlace = (place) => {
        this.place = place;
        this.isDirty = true;
    };

    pickRow = (event) => {
        this.row = event.target.value;
    };

    binName = (bin) => bin.bin_number ?? bin.name ?? bin.public_id;

    get from() {
        return (this.plan?.locations ?? []).find((one) => one.row === this.row) ?? null;
    }

    get lastPlace() {
        return this.isBreak || this.place ? null : ((this.plan?.locations ?? []).find((one) => one.uuid) ?? null);
    }

    useLast = () => this.pickPlace({ uuid: this.lastPlace.uuid, bin_number: this.lastPlace.name });

    get most() {
        return this.isBreak ? (this.from?.available ?? 0) : (this.plan?.buildable ?? 0);
    }

    useMost = () => this.put('draft', 'quantity', String(this.most));

    get labour() {
        return this.f.toMinor(this.draft.labour) ?? 0;
    }

    get cost() {
        return this.plan?.parts_cost === null || !this.plan ? null : this.plan.parts_cost + this.labour;
    }

    get symbol() {
        return this.f.symbol(this.kit?.currency);
    }

    /** What building leaves: the kit first, then each component. */
    get result() {
        const { plan, quantity } = this;
        const held = plan.locations.reduce((sum, one) => sum + one.on_hand, 0);
        return [
            { name: this.kit.name, before: held, after: held + quantity, isKit: true },
            ...plan.lines.map((line) => ({ name: line.name, before: line.on_hand, after: line.on_hand - line.per_kit * quantity })),
        ];
    }

    get returns() {
        return (this.plan?.lines ?? []).map((line) => {
            const part = this.parts[line.product_uuid] ?? { damaged: 0, place: null };
            const units = line.per_kit * this.quantity;
            return {
                ...line,
                units,
                damaged: Math.min(part.damaged, units),
                good: units - Math.min(part.damaged, units),
                place: part.place ?? (part.put_to ? { uuid: part.put_to, bin_number: this.intl.t('pallet.ui.kits.chosen-earlier') } : null),
            };
        });
    }

    setPart = (line, key, value) => {
        const next = key === 'damaged' ? Math.min(line.units, Math.max(0, parseInt(value.target.value, 10) || 0)) : value;
        this.parts = { ...this.parts, [line.product_uuid]: { damaged: 0, ...this.parts[line.product_uuid], [key]: next, ...(key === 'place' ? { put_to: null } : {}) } };
        this.isDirty = true;
    };

    get reasons() {
        return [
            this.intl.t('pallet.ui.kits.customer-cancelled'),
            this.intl.t('pallet.ui.kits.components-needed'),
            this.intl.t('pallet.ui.kits.kit-changed'),
            this.intl.t('pallet.ui.kits.damaged'),
        ];
    }

    get payload() {
        return {
            kind: this.isBreak ? 'break' : 'build',
            kit: this.kit?.uuid,
            warehouse: this.warehouse?.uuid,
            quantity: this.quantity,
            location: this.isBreak ? null : (this.place?.uuid ?? null),
            row: this.isBreak ? this.row : null,
            labour_cost: this.isBreak || !this.draft.labour ? null : this.labour,
            note: this.draft.note || null,
            reason: this.isBreak ? this.draft.reason || null : null,
            lines: this.isBreak ? this.returns.map((line) => ({ product_uuid: line.product_uuid, damaged: line.damaged, put_to: line.place?.uuid ?? null })) : [],
        };
    }

    get isReady() {
        return Boolean(this.kit && this.warehouse && this.plan?.lines.length && this.quantity > 0 && (!this.isBreak || this.row));
    }

    get canPost() {
        return this.isReady && this.quantity <= this.most;
    }

    save = async () => {
        const { build } = this.args.args;
        const answer = await this.act('save', () => (build ? this.api.put(`kit-builds/${build.uuid}`, this.payload) : this.api.post('kit-builds', this.payload)));
        if (answer) {
            this.api.changed('kits');
            this.flow.toast({ text: this.intl.t('pallet.ui.kits.number-saved-as-a-draft', { number: answer.build.number }) });
            this.args.close(answer.build);
        }
    };

    post = async () => {
        const { build } = this.args.args;
        const answer = await this.act('post', async () => {
            if (!build) {
                return this.api.post('kit-builds', { ...this.payload, post: true });
            }
            await this.api.put(`kit-builds/${build.uuid}`, this.payload);
            return this.api.post(`kit-builds/${build.uuid}/build`);
        });
        if (answer) {
            this.api.changed('kits', 'stock', 'products');
            this.flow.toast({
                text: this.isBreak
                    ? this.intl.t('pallet.ui.kits.count-kits-of-name-broken', { count: this.quantity, name: this.kit.name })
                    : this.intl.t('pallet.ui.kits.count-kits-of-name-built', { count: this.quantity, name: this.kit.name }),
            });
            this.args.close(answer.build);
        }
    };
}
