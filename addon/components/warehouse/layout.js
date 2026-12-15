import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/** Bins drawn for one zone at most; a zone holding more says so rather than drawing thousands of tiles. */
export const BIN_LIMIT = 500;

/** 0–100, or null when the record carries neither a percentage nor a capacity to work it out from. */
export function occupancy(record, usedKey) {
    const stated = Number(record?.utilization_percentage);
    if (record?.utilization_percentage != null && Number.isFinite(stated)) {
        return Math.max(0, Math.min(100, Math.round(stated)));
    }
    const capacity = Number(record?.capacity);
    const used = Number(record?.[usedKey]);
    if (capacity > 0 && Number.isFinite(used)) {
        return Math.max(0, Math.min(100, Math.round((used / capacity) * 100)));
    }
    return null;
}

/** Empty, low, filling, near-full, or unknown: the occupancy tone of a zone or bin. */
export function occupancyTone(percent) {
    if (percent === null) return 'unknown';
    if (percent === 0) return 'empty';
    if (percent < 60) return 'low';
    if (percent < 85) return 'mid';
    return 'high';
}

/**
 * `Warehouse::Layout` — a warehouse's floor (H5) from the layout data the API serves: its zones, each coloured
 * by how full it is or whether it is temperature-controlled, and, for the zone opened, its bins as tiles; a bin
 * picked shows its figures and opens its own record.
 *
 * Bins are fetched one zone at a time (never a warehouse's bins whole) and capped at BIN_LIMIT. Sections, aisles,
 * racks and docks have models but no API routes, so the plan is drawn from zones and bins only.
 */
export default class WarehouseLayoutComponent extends Component {
    @service store;
    @service hostRouter;

    @tracked colorBy = 'occupancy';
    @tracked zones = [];
    @tracked selectedZone = null;
    @tracked bins = [];
    @tracked selectedBin = null;

    get zoneTiles() {
        return this.zones.map((zone) => {
            const percent = occupancy(zone, 'current_utilization');
            return { zone, percent, range: this.temperatureRange(zone), tone: this.toneFor(zone, percent), selected: zone === this.selectedZone };
        });
    }

    get binTiles() {
        return this.bins.map((bin) => {
            const percent = occupancy(bin, 'current_volume');
            return { bin, percent, tone: this.colorBy === 'temperature' ? this.temperatureTone(this.selectedZone) : occupancyTone(percent), selected: bin === this.selectedBin };
        });
    }

    get binsCapped() {
        return this.bins.length >= BIN_LIMIT;
    }

    get selectedBinPercent() {
        return occupancy(this.selectedBin, 'current_volume');
    }

    get selectedBinTone() {
        return occupancyTone(this.selectedBinPercent);
    }

    toneFor(zone, percent) {
        return this.colorBy === 'temperature' ? this.temperatureTone(zone) : occupancyTone(percent);
    }

    temperatureTone(zone) {
        return zone?.temperature_controlled ? 'cold' : 'ambient';
    }

    /** "2–8 °C" from a `{ min, max }` range, else nothing. */
    temperatureRange(zone) {
        const range = zone?.temperature_range;
        if (!range || typeof range !== 'object') return null;
        const { min, max } = range;
        if (min == null && max == null) return null;
        return min != null && max != null ? `${min}–${max} °C` : `${min ?? max} °C`;
    }

    @task *loadZones() {
        const uuid = this.args.warehouse?.id ?? this.args.warehouse?.uuid;
        if (!uuid) return;
        const zones = yield this.store.query('warehouse-zone', { warehouse: uuid, limit: 200, sort: 'code' });
        this.zones = zones.toArray ? zones.toArray() : [...zones];
    }

    @task({ restartable: true }) *loadBins(zone) {
        this.bins = [];
        const bins = yield this.store.query('bin-location', { zone: zone.id ?? zone.uuid, limit: BIN_LIMIT, sort: 'bin_number' });
        this.bins = bins.toArray ? bins.toArray() : [...bins];
    }

    @action setColorBy(mode) {
        this.colorBy = mode;
    }

    @action openZone(zone) {
        if (this.selectedZone === zone) return;
        this.selectedZone = zone;
        this.selectedBin = null;
        this.loadBins.perform(zone);
    }

    @action closeZone() {
        this.selectedZone = null;
        this.selectedBin = null;
        this.bins = [];
        this.loadBins.cancelAll();
    }

    @action selectBin(bin) {
        this.selectedBin = this.selectedBin === bin ? null : bin;
    }

    @action openBin(bin) {
        this.hostRouter.transitionTo('console.pallet.facilities.locations.index.details', bin.public_id);
    }
}
