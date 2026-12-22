import LocationComponent, { tracked } from '../../utils/pk-location';
import { next } from '@ember/runloop';
import { printPages } from '../../utils/pk-print';

const MONTH = 30 * 86400000;
const MOST = 500;
const inOrder = (one, other) => String(one ?? '').localeCompare(String(other ?? ''), 'en', { numeric: true });

/**
 * Prints location labels: `{ warehouse, locations }`, every location of the warehouse when none is named, or what a
 * list shows with `scope`. They are drawn here and printed by the browser, so this asks whether they came out.
 */
export default class BinLocationLabelsComponent extends LocationComponent {
    @tracked rows = null;
    @tracked total = 0;
    @tracked settings = null;
    @tracked code = '';
    @tracked draft = { template: '100x50', order: 'walk', skips: true, ends: false, copies: 1 };
    /** choose → ask → done, or failed. */
    @tracked stage = 'choose';
    @tracked sheet = null;
    @tracked printedAt = null;
    @tracked codesSaved = 0;
    /** The warehouse the labels are for, whose own default printer is preselected. */
    @tracked houseUuid = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    async load() {
        const { locations = [], scope, warehouse } = this.args.args;
        const rows = await this.read('rows', async () => {
            if (locations?.length) {
                const ids = locations.slice(0, MOST).map((row) => row.uuid ?? row.public_id);
                const parts = await Promise.all(
                    Array.from({ length: Math.ceil(ids.length / 100) }, (_, at) => this.api.get('bin-locations/choose', { ids: ids.slice(at * 100, at * 100 + 100) }))
                );
                this.total = locations.length;
                return parts.flatMap((part) => part.locations);
            }
            const body = await this.api.get('bin-locations/table', { warehouse: warehouse?.uuid, ...scope, limit: MOST, sort: 'place' });
            this.total = body.meta.total;
            return body.data;
        });
        this.place = warehouse ?? rows?.[0]?.warehouse;
        if (!this.place || this.isDestroying) {
            return;
        }
        this.houseUuid = this.place.uuid ?? null;
        const body = await this.read('labels', () => this.api.get(`warehouses/${this.place.uuid ?? this.place.public_id}/labels`));
        if (body && !this.isDestroying) {
            this.settings = body.settings;
            this.draft = { ...this.draft, template: this.templates.some((one) => one.id === body.settings.template) ? body.settings.template : this.draft.template };
        }
    }

    get templates() {
        const name = (width, height) => this.intl.t('pallet.ui.locationflows.location-width-height-mm', { width, height });
        return [
            [100, 50],
            [70, 40],
            [150, 100],
            [50, 25],
        ].map(([width, height]) => ({ id: `${width}x${height}`, width, height, name: name(width, height) }));
    }

    get template() {
        return this.templates.find((one) => one.id === this.draft.template);
    }

    get orders() {
        return [
            { id: 'walk', label: this.intl.t('pallet.ui.locationflows.walk-order') },
            { id: 'shelf', label: this.intl.t('pallet.ui.locationflows.shelf-by-shelf') },
            { id: 'code', label: this.intl.t('pallet.ui.locationflows.by-code') },
        ];
    }

    isRecent = (row) => Boolean(row.last_printed_at) && Date.now() - new Date(row.last_printed_at) < MONTH;

    get recent() {
        return (this.rows ?? []).filter(this.isRecent).length;
    }

    get bare() {
        return (this.rows ?? []).filter((row) => !row.barcode);
    }

    get batch() {
        const by = { walk: ['aisle', 'rack', 'shelf', 'name'], shelf: ['aisle', 'shelf', 'rack', 'name'], code: ['name'] }[this.draft.order];
        return (this.rows ?? [])
            .filter((row) => !this.draft.skips || !this.isRecent(row))
            .sort(
                (one, other) =>
                    inOrder(this.zoneCode(one.zone), this.zoneCode(other.zone)) * (this.draft.order === 'code' ? 0 : 1) ||
                    by.reduce((result, key) => result || inOrder(one[key], other[key]), 0)
            );
    }

    get copies() {
        return Math.min(20, Math.max(1, Number(this.draft.copies) || 1));
    }

    draw = (row) => {
        const { show = ['zone', 'shelf'], arrow_up_to: upTo = 0, barcode } = this.settings ?? {};
        const shelf = Number.parseInt(row.shelf, 10);
        const arrow = upTo && shelf ? (shelf <= upTo ? ' ↑' : ' ↓') : '';
        return {
            id: row.uuid,
            code: row.name,
            top: [show.includes('zone') && row.zone && this.zoneCode(row.zone), show.includes('type') && this.f.label(row.type)].filter(Boolean).join(' · '),
            corner: show.includes('shelf') && row.shelf ? this.intl.t('pallet.ui.locationflows.shelf-shelf-2', { shelf: row.shelf }) + arrow : arrow.trim(),
            value: barcode === 'none' ? null : row.barcode || row.name,
        };
    };

    /** The labels in the order they come out; with `ends`, a rack's own label before its first location. */
    get items() {
        const items = [];
        let last = null;
        this.batch.forEach((row) => {
            const rack = row.rack ? this.rackOf(row) : null;
            if (this.draft.ends && rack && rack !== last) {
                const shelves = [
                    ...new Set(
                        this.batch
                            .filter((one) => this.rackOf(one) === rack)
                            .map((one) => one.shelf)
                            .filter(Boolean)
                    ),
                ].sort(inOrder);
                items.push({
                    id: `rack-${rack}`,
                    code: rack,
                    top: this.zoneCode(row.zone),
                    corner: this.intl.t('pallet.ui.locationflows.rack-2'),
                    sub: shelves.length > 1 ? this.intl.t('pallet.ui.locationflows.shelves-first-to-last', { first: shelves[0], last: shelves[shelves.length - 1] }) : '',
                    value: null,
                });
            }
            last = rack;
            items.push(this.draw(row));
        });
        return items;
    }

    get first() {
        return this.items.slice(0, 6);
    }

    get count() {
        return this.items.length * this.copies;
    }

    get title() {
        return this.intl.t('pallet.ui.locationflows.print-count-labels', { count: this.count });
    }

    get sub() {
        const rows = this.rows ?? [];
        const racks = [...new Set(rows.filter((row) => row.rack).map(this.rackOf))];
        const where =
            racks.length === 1
                ? this.intl.t('pallet.ui.locationflows.rack-rack', { rack: racks[0] })
                : racks.length > 1 && racks.length < 5
                  ? this.intl.t('pallet.ui.locationflows.racks-racks', { racks: racks.join(', ') })
                  : this.place?.name;
        return [
            where,
            this.intl.t('pallet.ui.locationflows.count-locations', { count: rows.length }),
            this.total > rows.length && this.intl.t('pallet.ui.locationflows.the-first-count-of-total', { count: rows.length, total: this.total }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    saveCodes = async () => {
        const codes = Object.fromEntries(this.bare.map((row) => [row.uuid, row.name]));
        const done = await this.act('codes', () => this.api.post('bin-locations/barcodes', { codes }));
        if (done) {
            this.codesSaved = done.changed;
            this.rows = this.rows.map((row) => ({ ...row, barcode: row.barcode || row.name }));
            this.told(this.intl.t('pallet.ui.locationflows.barcodes-saved-on-count-locations', { count: done.changed }), done.change_set);
        }
    };

    setSheet = (element) => {
        this.element = element;
    };

    print = async () => {
        if (this.sheet || !this.items.length) {
            return;
        }
        const { width, height } = this.template;
        this.error = null;
        this.sent = this.batch;
        this.sheet = this.items.flatMap((item) => Array.from({ length: this.copies }, (_, copy) => ({ ...item, key: `${item.id}-${copy}` })));
        await new Promise((resolve) => next(resolve));
        await printPages([...this.element.querySelectorAll('svg')], { width, height, title: this.title });
        this.sheet = null;
        this.printedAt = new Date();
        this.stage = 'ask';
    };

    /** The labels as a label printer takes them, in the order they come out. */
    zpl = () => this.items.map(({ code, top, corner, sub, value }) => ({ code, top, corner, sub, value, copies: this.copies }));

    /** A network printer took the job. It does not say whether paper came out either, so this asks the same question. */
    sentTo = () => {
        this.error = null;
        this.sent = this.batch;
        this.printedAt = new Date();
        this.stage = 'ask';
    };

    /** Nobody but the person at the printer knows whether paper came out. */
    answer = async (isPrinted) => {
        const path = `warehouses/${this.place.uuid ?? this.place.public_id}/print-jobs`;
        const job = await this.act('job', async () => {
            const made = await this.api.post(path, {
                kind: 'locations',
                title: this.sub,
                labels: this.count,
                status: isPrinted ? 'printed' : 'cancelled',
                locations: isPrinted ? this.sent.map((row) => row.uuid) : [],
                request: { template: this.draft.template, copies: this.copies, locations: this.sent.map((row) => row.uuid) },
            });
            return isPrinted ? made : this.api.patch(`${path}/${made.uuid}`, { status: 'failed' });
        });
        if (job) {
            this.stage = isPrinted ? 'done' : 'failed';
            if (isPrinted) {
                this.api.changed('locations');
            }
        }
    };

    get printed() {
        return { shown: this.sent.slice(0, 8), left: Math.max(0, this.sent.length - 8) };
    }
}
