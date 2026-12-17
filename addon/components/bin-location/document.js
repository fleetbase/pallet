import { next } from '@ember/runloop';
import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { withLocations } from '../../utils/pk-location';
import {
    blockLocation,
    canOpen,
    editCapacity,
    editLocation,
    mergeLocation,
    moveContents,
    openDocument,
    planCount,
    printLocationLabels,
    retireLocation,
    setLocationBarcode,
    unblockLocation,
} from '../../utils/pk-open';

/** One location: what it holds, where it stands, what fits in it, how it is picked, its label and what moved here. */
export default class BinLocationDocumentComponent extends withLocations(PkDocBase) {
    icon = 'grid';
    topic = 'locations';
    alsoOn = ['stock', 'counts', 'reservations', 'warehouses'];
    listRoute = 'facilities.locations.index';
    route = 'facilities.locations.index.details';

    @tracked body = null;
    @tracked ledger = null;

    /** The edit URL opens the sheet once the record is here; `next`, as a sheet cannot open while the page is being drawn. */
    editFirst() {
        if (this.args.edit && !this.hasEdited) {
            this.hasEdited = true;
            next(() => !this.isDestroying && this.edit());
        }
    }

    async load() {
        const body = await this.read('body', () => this.api.get(`bin-locations/${this.id}/insight`));
        if (body && !this.isDestroying) {
            this.record = { ...body.location, public_id: body.location.public_id };
            this.editFirst();
            if (this.ledger) {
                this.showAll();
            }
        }
    }

    get place() {
        return this.record.warehouse;
    }

    get ref() {
        return this.refOf(this.record);
    }

    get badges() {
        if (!this.record) {
            return [];
        }
        const { type, state } = this.record;
        return [
            { text: this.f.label(type), tone: this.typeTone(type) },
            { text: this.stateName(state), tone: this.stateTone(state).replace(' pk-dot', ''), dot: this.stateTone(state).includes('pk-dot') },
        ];
    }

    get facts() {
        if (!this.record) {
            return [];
        }
        const { warehouse, zone, aisle, rack, shelf } = this.record;
        return [
            { text: warehouse.name },
            { text: this.zoneCode(zone) },
            aisle && { text: this.intl.t('pallet.ui.locations.aisle-aisle', { aisle }) },
            rack && { text: this.intl.t('pallet.ui.locations.rack-rack', { rack }) },
            shelf && { text: this.intl.t('pallet.ui.locations.shelf-shelf', { shelf }) },
        ].filter(Boolean);
    }

    get actions() {
        if (!this.record) {
            return [];
        }
        if (this.record.retired_at) {
            return [{ label: this.intl.t('pallet.ui.locations.restore'), icon: 'undo', primary: true, run: this.restore }];
        }
        return [
            {
                label: this.intl.t('pallet.ui.locations.move-contents'),
                icon: 'move',
                primary: true,
                run: this.move,
                disabled: !this.record.on_hand,
                note: this.record.on_hand ? null : this.intl.t('pallet.ui.locations.it-is-empty'),
            },
            { label: this.intl.t('pallet.ui.locations.edit'), icon: 'pencil', run: this.edit },
        ];
    }

    get menu() {
        if (!this.record) {
            return [];
        }
        const { state, on_hand } = this.record;
        const undo = this.body.change ? [{ label: this.intl.t('pallet.ui.locations.undo-what', { what: this.body.change.label }), icon: 'undo', run: this.undoLast }] : [];
        if (this.record.retired_at) {
            return undo;
        }
        return [
            { label: this.intl.t('pallet.ui.locations.edit-capacity'), icon: 'sliders', run: this.capacity },
            state === 'blocked'
                ? { label: this.intl.t('pallet.ui.locations.unblock'), icon: 'check', run: this.unblock }
                : { label: this.intl.t('pallet.ui.locations.block'), icon: 'ban', run: this.block },
            {
                label: this.intl.t('pallet.ui.locations.merge-into-another'),
                icon: 'merge',
                run: this.merge,
                disabled: !on_hand,
                note: on_hand ? null : this.intl.t('pallet.ui.locations.empty-2'),
            },
            { label: this.intl.t('pallet.ui.locations.count-it'), icon: 'clipboard', run: this.count },
            { rule: true },
            { label: this.intl.t('pallet.ui.locations.print-label'), icon: 'printer', run: this.print },
            { label: this.intl.t('pallet.ui.locations.set-barcode'), icon: 'barcode', run: this.barcode },
            { label: this.intl.t('pallet.ui.locations.duplicate'), icon: 'copy', run: this.duplicate },
            ...undo,
            { rule: true },
            { label: this.intl.t('pallet.ui.locations.retire'), icon: 'archive', danger: true, run: this.retire },
        ];
    }

    /** Units over its capacity, and how far in percent. */
    get over() {
        const { capacity, on_hand } = this.record;
        return capacity > 0 && on_hand > capacity ? Math.ceil(on_hand - capacity) : 0;
    }

    get figures() {
        const { capacity, on_hand, reserved, skus, last_counted_at } = this.record;
        const unit = this.unitName(this.body.unit);
        const free = capacity > 0 ? capacity - on_hand : null;
        return [
            { label: this.intl.t('pallet.ui.locations.capacity'), value: capacity ? this.f.num(capacity) : '—', note: capacity ? unit : this.intl.t('pallet.ui.locations.not-set') },
            { label: this.intl.t('pallet.ui.locations.on-hand'), value: this.f.num(on_hand), note: this.intl.t('pallet.ui.locations.count-skus', { count: skus }) },
            {
                label: this.intl.t('pallet.ui.locations.free'),
                value: free === null ? '—' : free < 0 ? this.f.signed(free) : this.f.num(free),
                note:
                    free === null
                        ? ''
                        : free < 0
                          ? this.intl.t('pallet.ui.locations.over-by-share', { share: this.f.pct(Math.round((-free / capacity) * 100)) })
                          : this.intl.t('pallet.ui.locations.share-full', { share: this.f.pct(Math.round(this.record.level)) }),
                tone: free < 0 ? 'pk-t-crit' : '',
            },
            { label: this.intl.t('pallet.ui.locations.reserved'), value: this.f.num(reserved), note: this.intl.t('pallet.ui.locations.count-orders', { count: this.body.orders }) },
            {
                label: this.intl.t('pallet.ui.locations.last-counted'),
                value: this.f.date(last_counted_at),
                note: last_counted_at ? this.f.ago(last_counted_at) : this.intl.t('pallet.ui.locations.never-2'),
            },
        ];
    }

    get overText() {
        const rule = this.body.when_full;
        return rule === 'block'
            ? this.intl.t('pallet.ui.locations.put-away-skips-it-the-warehouse')
            : rule === 'allow'
              ? this.intl.t('pallet.ui.locations.the-warehouse-lets-locations-go-over')
              : this.intl.t('pallet.ui.locations.put-away-suggests-other-locations-and');
    }

    get details() {
        const { record, body } = this;
        const pair = (label, value, more = {}) => ({ label, value: value || '—', ...more });
        const size = record.dimensions;
        const litres = size?.length && size?.width && size?.height ? (size.length * size.width * size.height) / ({ cm: 1e6, m: 1, in: 61023.74 }[size.unit] ?? 1e9) : null;
        const rule = {
            block: this.intl.t('pallet.ui.locations.refuse-warehouse-rule'),
            warn: this.intl.t('pallet.ui.locations.warn-warehouse-rule'),
            allow: this.intl.t('pallet.ui.locations.allow-warehouse-rule'),
        }[body.when_full];
        return {
            placement: [
                pair(this.intl.t('pallet.ui.locations.warehouse'), record.warehouse.name),
                pair(this.intl.t('pallet.ui.locations.zone'), this.zoneName(record.zone), { zone: record.zone }),
                pair(this.intl.t('pallet.ui.locations.aisle'), record.aisle),
                pair(this.intl.t('pallet.ui.locations.rack'), record.rack),
                pair(this.intl.t('pallet.ui.locations.shelf'), record.shelf),
                pair(this.intl.t('pallet.ui.locations.bin'), body.bins ? this.intl.t('pallet.ui.locations.at-of-of', body.bins) : record.bin !== record.name ? record.bin : null),
                pair(this.intl.t('pallet.ui.locations.type'), this.f.label(record.type), { tone: this.typeTone(record.type) }),
                pair(this.intl.t('pallet.ui.locations.status'), this.stateName(record.state), { tone: this.stateTone(record.state) }),
            ],
            size: [
                pair(this.intl.t('pallet.ui.locations.capacity'), record.capacity ? `${this.f.num(record.capacity)} ${this.unitName(body.unit)}` : null),
                pair(this.intl.t('pallet.ui.locations.max-weight'), record.max_weight ? `${this.f.num(record.max_weight)} kg` : null),
                pair(this.intl.t('pallet.ui.locations.dimensions'), this.sizeOf(size)),
                pair(this.intl.t('pallet.ui.locations.volume'), litres ? `${Number(litres.toFixed(2))} m³` : null),
                pair(
                    this.intl.t('pallet.ui.locations.weight-now'),
                    record.on_hand ? (body.weight.now || !body.weight.unknown ? `${this.f.num(body.weight.now)} kg` : this.intl.t('pallet.ui.locations.not-known')) : '0 kg',
                    {
                        tip: body.weight.unknown ? this.intl.t('pallet.ui.locations.count-stock-rows-have-a-product', { count: body.weight.unknown }) : null,
                        isOver: record.max_weight && body.weight.now > record.max_weight,
                    }
                ),
                pair(this.intl.t('pallet.ui.locations.when-full'), rule),
            ],
        };
    }

    get switches() {
        const { record, body } = this;
        const mixes = record.allow_mixed ?? body.mixing !== 'refuse';
        return [
            { key: 'is_pickable', label: this.intl.t('pallet.ui.locations.pickable'), isOn: record.is_pickable },
            { key: 'is_replenishable', label: this.intl.t('pallet.ui.locations.replenish-from-bulk'), isOn: record.is_replenishable },
            {
                key: 'allow_mixed',
                label: this.intl.t('pallet.ui.locations.more-than-one-sku'),
                isOn: mixes,
                note: record.allow_mixed === null ? this.intl.t('pallet.ui.locations.by-the-warehouse-rule') : null,
            },
        ];
    }

    flip = async (row) => {
        const done = await this.act('flip', () => this.api.post('bin-locations/save', { id: this.record.uuid, [row.key]: !row.isOn }));
        if (done) {
            this.told(
                row.isOn ? this.intl.t('pallet.ui.locations.what-turned-off', { what: row.label }) : this.intl.t('pallet.ui.locations.what-turned-on', { what: row.label }),
                done.change_set
            );
        }
    };

    /** The label as it prints, at the size the window shows. */
    get label() {
        const { record } = this;
        return {
            top: this.zoneCode(record.zone),
            corner: record.shelf ? this.intl.t('pallet.ui.locations.shelf-shelf', { shelf: record.shelf }) : '',
            code: record.name,
            value: record.barcode || record.name,
        };
    }

    /* ── Movements ──────────────────────────────────────────────────────── */

    get movements() {
        return (this.ledger?.rows ?? this.body.movements).map((row) => ({
            ...row,
            canOpen: canOpen(row.link),
            name: row.variant && !row.product?.includes(row.variant) ? `${row.product} · ${row.variant}` : row.product,
        }));
    }

    typeOf = (row) =>
        row.type === 'moved' || row.type === 'relocated'
            ? row.quantity > 0
                ? this.intl.t('pallet.ui.locations.move-in')
                : this.intl.t('pallet.ui.locations.move-out')
            : row.type === 'transferred'
              ? row.quantity > 0
                  ? this.intl.t('pallet.ui.locations.transfer-in')
                  : this.intl.t('pallet.ui.locations.transfer-out')
              : this.f.label(row.type);

    showAll = async () => {
        const body = await this.act('ledger', () => this.api.get(`bin-locations/${this.id}/movements`, { page: 1 }));
        if (body) {
            this.ledger = { rows: body.movements, total: body.total, page: 1 };
        }
    };

    showMore = async () => {
        const page = this.ledger.page + 1;
        const body = await this.act('ledger', () => this.api.get(`bin-locations/${this.id}/movements`, { page }));
        if (body) {
            this.ledger = { rows: [...this.ledger.rows, ...body.movements], total: body.total, page };
        }
    };

    openMovement = (row) => openDocument(this, row.link);

    /** What people did to the location, in words. */
    get activity() {
        return this.body.activity.map((row) => {
            const changed = Object.keys(row.after ?? {}).filter((key) => key in (row.before ?? {}));
            const names = {
                capacity: this.intl.t('pallet.ui.locations.capacity-2'),
                max_weight: this.intl.t('pallet.ui.locations.max-weight-2'),
                zone_uuid: this.intl.t('pallet.ui.locations.zone-2'),
                type: this.intl.t('pallet.ui.locations.type-2'),
                priority: this.intl.t('pallet.ui.locations.priority'),
                barcode: this.intl.t('pallet.ui.locations.barcode-2'),
                bin_number: this.intl.t('pallet.ui.locations.code'),
            };
            const plain = (value) => (value === null || value === undefined || value === '' ? '—' : typeof value === 'object' ? '…' : String(value));
            const what = changed
                .slice(0, 2)
                .map((key) =>
                    key === 'zone_uuid' || typeof row.after[key] === 'boolean'
                        ? (names[key] ?? this.f.label(key).toLowerCase())
                        : `${names[key] ?? this.f.label(key).toLowerCase()} ${plain(row.before[key])} → ${plain(row.after[key])}`
                );
            return { ...row, text: [row.action, row.reason, ...what].filter(Boolean).join(' · ') };
        });
    }

    /* ── What can be done ───────────────────────────────────────────────── */

    get about() {
        return { location: this.ref, locations: [this.ref], warehouse: this.place };
    }

    edit = (focus) => editLocation(this.flow, { location: this.ref, warehouse: this.place, focus: typeof focus === 'string' ? focus : null });
    duplicate = () => editLocation(this.flow, { copy: this.ref, warehouse: this.place });
    capacity = () => editCapacity(this.flow, this.about);
    block = () => blockLocation(this.flow, this.about);
    unblock = () => unblockLocation(this.flow, this.about);
    retire = () => retireLocation(this.flow, this.about);
    move = () => moveContents(this.flow, this.about);
    spill = () => moveContents(this.flow, { ...this.about, to: this.body.near[0], quantity: this.over });
    merge = () => mergeLocation(this.flow, this.about);
    print = () => printLocationLabels(this.flow, this.about);
    barcode = () => setLocationBarcode(this.flow, { location: { ...this.ref, barcode: this.record.barcode } });
    count = () => planCount(this.flow, { warehouse: this.place, location: this.ref, locations: [this.ref] });
    openZone = () => this.openRoute('facilities.locations.index.zone', this.record.zone.public_id);
    openProduct = (row) => this.openRoute('catalog.products.index.details', row.product_id);
    undoLast = () => this.undoSet(this.body.change);

    restore = async () => {
        const done = await this.act('restore', () => this.api.post('bin-locations/restore', { ids: [this.record.uuid] }));
        if (done) {
            this.told(this.intl.t('pallet.ui.locations.restored-it-stays-blocked-until-someone'), done.change_set);
        }
    };
}
