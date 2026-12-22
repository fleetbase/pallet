import LocationComponent, { tracked } from '../../utils/pk-location';

/** Adds a zone, or edits one: `{ warehouse, zone }`. Closing after a save hands over the zone `{ uuid, public_id, name, code, type }`. */
export default class WarehouseZoneEditComponent extends LocationComponent {
    @tracked warehouses = null;
    @tracked warehouse = this.args.args.warehouse ?? null;
    @tracked found = null;
    @tracked draft = null;
    first = null;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.isChanged
                ? {
                      title: this.intl.t('pallet.ui.locationflows.leave-without-saving'),
                      body: this.intl.t('pallet.ui.locationflows.what-you-changed-in-the-zone'),
                      accept: this.intl.t('pallet.ui.locationflows.leave'),
                      cancel: this.intl.t('pallet.ui.locationflows.keep-editing'),
                      danger: true,
                      icon: 'warning',
                  }
                : null
        );
    }

    get isNew() {
        return !this.args.args.zone;
    }

    async load() {
        const { zone } = this.args.args;
        const [tree, body] = await Promise.all([
            this.read('warehouses', async () => (await this.api.get('bin-locations/tree')).warehouses),
            zone ? this.read('found', () => this.api.get(`warehouse-zones/${zone.public_id ?? zone.uuid}/insight`)) : null,
        ]);
        if (this.isDestroying || !tree || (zone && !body)) {
            return;
        }
        const row = body?.zone;
        const at = row?.warehouse ?? this.warehouse;
        this.warehouse = tree.find((one) => one.uuid === at?.uuid || one.public_id === at?.public_id) ?? tree.find((one) => one.is_default) ?? tree[0];
        const { min, max } = row?.temperature_range ?? {};
        this.draft = {
            name: row?.name ?? '',
            code: row?.code ?? '',
            type: row?.type ?? 'pick',
            status: row?.status ?? 'active',
            temperature_controlled: row?.temperature_controlled ?? false,
            min: min ?? null,
            max: max ?? null,
            capacity: row?.capacity || null,
        };
        this.first = this.draft;
    }

    get isChanged() {
        return Boolean(this.draft) && Object.keys(this.draft).some((key) => (this.draft[key] ?? '') !== (this.first[key] ?? ''));
    }

    get title() {
        return this.isNew
            ? this.intl.t('pallet.ui.locationflows.new-zone')
            : this.intl.t('pallet.ui.locationflows.edit-name', { name: this.args.args.zone.name ?? this.found?.zone.name ?? '' });
    }

    get statuses() {
        return ['active', 'maintenance', 'inactive'];
    }

    get kinds() {
        const texts = {
            pick: this.intl.t('pallet.ui.locationflows.shelves-people-pick-from'),
            bulk: this.intl.t('pallet.ui.locationflows.reserve-that-tops-up-the-pick'),
            receiving: this.intl.t('pallet.ui.locationflows.where-deliveries-are-put-down-first'),
            staging: this.intl.t('pallet.ui.locationflows.orders-waiting-to-leave'),
            dock: this.intl.t('pallet.ui.locationflows.doors-and-lanes-for-trucks'),
            quarantine: this.intl.t('pallet.ui.locationflows.stock-on-hold-not-for-picking'),
            returns: this.intl.t('pallet.ui.locationflows.returned-goods-to-check'),
            storage: this.intl.t('pallet.ui.locationflows.general-storage'),
        };
        return this.types.map((type) => ({ id: type, label: this.f.label(type), text: texts[type] }));
    }

    get about() {
        return this.kinds.find((kind) => kind.id === this.draft.type)?.text;
    }

    /** Locations whose own capacities add up to something else than what is typed. */
    get sum() {
        return this.found?.capacity ?? 0;
    }

    get problem() {
        const { name, temperature_controlled, min, max } = this.draft;
        if (!name.trim()) {
            return this.intl.t('pallet.ui.locationflows.give-the-zone-a-name');
        }
        return temperature_controlled && min !== null && max !== null && min >= max ? this.intl.t('pallet.ui.locationflows.the-lowest-temperature-has-to-be') : null;
    }

    save = async () => {
        const { min, max, ...values } = this.draft;
        const done = await this.act('save', () =>
            this.api.post('warehouse-zones/save', {
                ...(this.isNew ? { warehouse: this.warehouse.uuid ?? this.warehouse.public_id } : { id: this.args.args.zone.uuid ?? this.args.args.zone.public_id }),
                ...values,
                temperature_range: values.temperature_controlled ? { min, max } : null,
            })
        );
        if (done) {
            this.told(this.isNew ? this.intl.t('pallet.ui.locationflows.name-created', { name: done.name }) : this.intl.t('pallet.ui.locationflows.name-saved', { name: done.name }));
            this.api.changed('zones');
            this.args.close({ ...done, public_id: done.id, type: values.type });
        }
    };
}
