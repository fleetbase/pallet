import LocationComponent, { tracked } from '../../utils/pk-location';
import { editZone, moveContents } from '../../utils/pk-open';

const FIELDS = [
    'bin_number',
    'barcode',
    'zone_uuid',
    'aisle_code',
    'rack_code',
    'level_code',
    'bin_code',
    'type',
    'status',
    'capacity',
    'max_weight',
    'is_pickable',
    'is_replenishable',
    'allow_mixed',
    'priority',
    'topup_min',
    'topup_max',
];

/**
 * Adds a location, or edits one: `{ location, warehouse, zone, copy, focus }`. `copy` starts a new one from another,
 * `focus` is the part to start at (`place`, `size`, `pick`).
 */
export default class BinLocationEditComponent extends LocationComponent {
    @tracked warehouses = null;
    @tracked warehouse = this.args.args.warehouse ?? null;
    @tracked zone = null;
    @tracked draft = null;
    @tracked found = null;
    @tracked isCoded = false;
    first = null;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.changes.length
                ? {
                      title: this.intl.t('pallet.ui.locationflows.leave-without-saving'),
                      body: this.intl.t('pallet.ui.locationflows.count-changes-are-not-saved', { count: this.changes.length }),
                      accept: this.intl.t('pallet.ui.locationflows.leave'),
                      cancel: this.intl.t('pallet.ui.locationflows.keep-editing'),
                      danger: true,
                      icon: 'warning',
                  }
                : null
        );
    }

    get isNew() {
        return !this.args.args.location;
    }

    async load() {
        const { location, copy, zone } = this.args.args;
        const source = location ?? copy;
        const [tree, body] = await Promise.all([this.loadTree(), source ? this.read('found', () => this.api.get(`bin-locations/${source.uuid ?? source.public_id}/insight`)) : null]);
        if (this.isDestroying || !tree || (source && !body)) {
            return;
        }
        const row = body?.location;
        const at = row?.warehouse ?? this.warehouse;
        this.warehouse = tree.find((one) => one.uuid === at?.uuid || one.public_id === at?.public_id) ?? tree.find((one) => one.is_default) ?? tree[0];
        const inside = row ? row.zone : zone;
        this.zone = (inside && this.zones.find((one) => one.uuid === inside.uuid || one.public_id === inside.public_id)) ?? null;
        const size = row?.dimensions ?? {};
        this.draft = {
            bin_number: copy ? '' : (row?.name ?? ''),
            barcode: copy ? '' : (row?.barcode ?? ''),
            zone_uuid: this.zone?.uuid ?? null,
            aisle_code: row?.aisle ?? '',
            rack_code: row?.rack ?? '',
            level_code: copy ? '' : (row?.shelf ?? ''),
            bin_code: copy || row?.bin === row?.name ? '' : (row?.bin ?? ''),
            type: row?.type ?? (this.types.includes(this.zone?.type) ? this.zone.type : 'pick'),
            status: copy ? 'active' : (row?.status ?? 'active'),
            capacity: row?.capacity || null,
            max_weight: row?.max_weight ?? null,
            length: size.length ?? null,
            width: size.width ?? null,
            height: size.height ?? null,
            unit: size.unit ?? 'mm',
            is_pickable: row?.is_pickable ?? true,
            is_replenishable: row?.is_replenishable ?? false,
            allow_mixed: row?.allow_mixed ?? null,
            priority: row?.priority ?? 5,
            topup_min: row?.topup_min ?? null,
            topup_max: row?.topup_max ?? null,
        };
        this.first = this.draft;
        this.isCoded = !this.isNew;
        const { focus } = this.args.args;
        requestAnimationFrame(() => !this.isDestroying && focus && document.getElementById(`pk-loc-part-${focus}`)?.scrollIntoView({ block: 'start' }));
    }

    loadTree = () => this.read('warehouses', async () => (await this.api.get('bin-locations/tree')).warehouses);

    get title() {
        return this.isNew
            ? this.args.args.copy
                ? this.intl.t('pallet.ui.locationflows.duplicate-name', { name: this.args.args.copy.name })
                : this.intl.t('pallet.ui.locationflows.new-location')
            : this.intl.t('pallet.ui.locationflows.edit-name', { name: this.args.args.location.name });
    }

    get zones() {
        return this.warehouses?.find((one) => one.uuid === this.warehouse?.uuid)?.zones ?? [];
    }

    nameOfZone = (zone) => this.zoneName(zone);
    metaOfZone = (zone) => this.f.label(zone.type);

    pickWarehouse = (warehouse) => {
        this.warehouse = warehouse;
        this.pickZone(null);
    };

    pickZone = (zone) => {
        this.zone = zone;
        this.put('draft', 'zone_uuid', zone?.uuid ?? null);
    };

    newZone = () =>
        editZone(
            this.flow,
            { warehouse: this.warehouse },
            {
                onClose: async (made) => {
                    if (made?.uuid && !this.isDestroying) {
                        await this.loadTree();
                        this.pickZone(this.zones.find((one) => one.uuid === made.uuid) ?? made);
                    }
                },
            }
        );

    /** The code follows the position until somebody types one. */
    didPut(field, key) {
        if (key === 'bin_number') {
            this.isCoded = true;
        } else if (!this.isCoded && ['aisle_code', 'rack_code', 'level_code', 'bin_code'].includes(key)) {
            const { aisle_code, rack_code, level_code, bin_code } = this.draft;
            this.draft = { ...this.draft, bin_number: [aisle_code, rack_code, level_code, bin_code].filter(Boolean).join('-').toUpperCase() };
        }
    }

    get mixes() {
        return this.draft.allow_mixed === null ? '' : this.draft.allow_mixed ? 'yes' : 'no';
    }

    setMixed = (event) => this.put('draft', 'allow_mixed', { yes: true, no: false }[event.target.value] ?? null);

    get changes() {
        if (!this.draft || !this.first) {
            return [];
        }
        const blank = (value) => (value === '' || value === undefined ? null : value);
        return Object.keys(this.draft).filter((key) => blank(this.draft[key]) !== blank(this.first[key]));
    }

    get onHand() {
        return this.isNew ? 0 : (this.found?.location.on_hand ?? 0);
    }

    get isShort() {
        const { capacity } = this.draft;
        const was = this.first.capacity ?? 0;
        return !this.isNew && capacity > 0 && capacity < this.onHand && capacity < (was || Infinity);
    }

    /** What the zone changes for the stock in it. */
    get isLeaving() {
        return !this.isNew && this.onHand > 0 && this.changes.includes('zone_uuid');
    }

    get missing() {
        if (!this.draft.bin_number.trim()) {
            return this.intl.t('pallet.ui.locationflows.give-it-a-code');
        }
        return !this.zone
            ? this.intl.t('pallet.ui.locationflows.no-zone-yet-put-away-cannot')
            : !this.draft.capacity
              ? this.intl.t('pallet.ui.locationflows.no-capacity-it-counts-as-incomplete')
              : null;
    }

    moveOut = () =>
        moveContents(
            this.flow,
            { location: this.args.args.location, warehouse: this.warehouse, quantity: this.onHand - this.draft.capacity },
            { onClose: (done) => done && !this.isDestroying && this.read('found', () => this.api.get(`bin-locations/${this.args.args.location.uuid}/insight`)) }
        );

    save = async () => {
        const { draft, isNew } = this;
        const keys = isNew ? FIELDS : FIELDS.filter((key) => this.changes.includes(key));
        const values = Object.fromEntries(keys.map((key) => [key, draft[key]]));
        if (isNew && !values.barcode) {
            delete values.barcode;
        }
        if (['length', 'width', 'height'].some((key) => this.changes.includes(key)) || (isNew && draft.length)) {
            values.dimensions = { length: draft.length, width: draft.width, height: draft.height, unit: draft.unit };
        }
        const done = await this.act('save', () => this.api.post('bin-locations/save', { ...(isNew ? { warehouse: this.warehouse.uuid } : { id: this.args.args.location.uuid }), ...values }));
        if (done) {
            this.told(
                isNew ? this.intl.t('pallet.ui.locationflows.name-created', { name: done.name }) : this.intl.t('pallet.ui.locationflows.name-saved', { name: done.name }),
                done.change_set
            );
            this.args.close(done);
        }
    };
}
