import PkComponent, { tracked } from '../../utils/pk-component';

/** A change to several locations at once: their capacity, a block lifted, retiring them, or taking them back. */
export default class WarehousePlacesComponent extends PkComponent {
    @tracked draft = { capacity: null, count: true, reason: '', keep: true };
    @tracked dry = null;

    constructor() {
        super(...arguments);
        if (['unblock', 'retire'].includes(this.change)) {
            this.read('dry', () => this.send({ dry_run: true }));
        }
    }

    get change() {
        return this.args.args.change;
    }

    get places() {
        return this.args.args.places;
    }

    get title() {
        const count = this.places.length;
        return {
            capacity: this.intl.t('pallet.ui.warehousedoc.capacity-of-count-locations', { count }),
            unblock: this.intl.t('pallet.ui.warehousedoc.unblock-count-locations', { count }),
            retire: this.intl.t('pallet.ui.warehousedoc.retire-count-locations', { count }),
            restore: this.intl.t('pallet.ui.warehousedoc.restore-count-locations', { count }),
        }[this.change];
    }

    get icon() {
        return { capacity: 'scale', unblock: 'check', retire: 'archive', restore: 'undo' }[this.change];
    }

    get names() {
        const names = this.places.map((place) => place.name);
        return names.length > 6 ? this.intl.t('pallet.ui.warehousedoc.names-and-count-more', { names: names.slice(0, 6).join(', '), count: names.length - 6 }) : names.join(', ');
    }

    /** Locations that already hold more than the capacity typed in. */
    get over() {
        const { capacity } = this.draft;
        return capacity > 0 ? this.places.filter((place) => place.on_hand > capacity) : [];
    }

    blocker = (entry) =>
        ({
            stock: () => this.intl.t('pallet.ui.warehousedoc.units-units', { units: this.f.num(entry.units) }),
            reservations: () => this.intl.t('pallet.ui.warehousedoc.units-reserved', { units: this.f.num(entry.units) }),
            picks: () => this.intl.t('pallet.ui.warehousedoc.count-pick-lines', { count: entry.lines }),
            rule: () => this.intl.t('pallet.ui.warehousedoc.a-put-away-rule'),
            default: () => this.intl.t('pallet.ui.warehousedoc.a-default-location'),
            count: () => this.intl.t('pallet.ui.warehousedoc.count-number', { number: entry.number }),
        })[entry.kind]?.() ?? this.f.label(entry.kind);

    get held() {
        return (this.dry?.locations ?? []).filter((row) => row.blockers.length).map((row) => ({ ...row, why: row.blockers.map(this.blocker).join(', ') }));
    }

    get isStopped() {
        return (this.change === 'retire' && (!this.dry || this.held.length > 0)) || (this.change === 'capacity' && this.draft.capacity === null);
    }

    send(more) {
        const { capacity, count, reason, keep } = this.draft;
        return this.api.post(`warehouses/${this.args.args.warehouse.uuid}/locations/${this.change}`, {
            ids: this.places.map((place) => place.uuid),
            ...(this.change === 'capacity' ? { capacity } : {}),
            ...(this.change === 'unblock' ? { count_first: count } : {}),
            ...(this.change === 'retire' ? { reason, keep_code: keep } : {}),
            ...more,
        });
    }

    save = async () => {
        const body = await this.act('save', () => this.send({}));
        if (!body) {
            return;
        }
        const changed = () => this.api.changed('locations', 'warehouses');
        const set = body.change_set?.id ?? body.change_set?.uuid;
        const { api } = this;
        this.args.close(true);
        changed();
        this.flow.toast({
            text: body.change_set?.label ?? this.intl.t('pallet.ui.warehousedoc.saved'),
            ...(set
                ? { action: { label: this.intl.t('pallet.ui.warehousedoc.undo'), fn: () => api.post(`change-sets/${set}/undo`).then(() => api.changed('locations', 'warehouses')) } }
                : {}),
        });
    };
}
