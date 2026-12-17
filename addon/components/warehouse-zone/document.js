import { next } from '@ember/runloop';
import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { withLocations } from '../../utils/pk-location';
import { editZone, generateLocations, planCount, printLocationLabels } from '../../utils/pk-open';

/** One zone: how full it is, what rules apply in it, and its racks. */
export default class WarehouseZoneDocumentComponent extends withLocations(PkDocBase) {
    icon = 'layers';
    topic = 'zones';
    alsoOn = ['locations', 'stock', 'warehouses', 'counts'];
    listRoute = 'facilities.locations.index';
    route = 'facilities.locations.index.zone';

    @tracked body = null;

    /** The edit URL opens the sheet once the record is here; `next`, as a sheet cannot open while the page is being drawn. */
    editFirst() {
        if (this.args.edit && !this.hasEdited) {
            this.hasEdited = true;
            next(() => !this.isDestroying && this.edit());
        }
    }

    async load() {
        const body = await this.read('body', () => this.api.get(`warehouse-zones/${this.id}/insight`));
        if (body && !this.isDestroying) {
            this.record = body.zone;
            this.editFirst();
        }
    }

    get place() {
        return this.record.warehouse;
    }

    get badges() {
        if (!this.record) {
            return [];
        }
        const { status, type } = this.record;
        return [
            { text: this.f.label(status), tone: this.f.tone(status), dot: true },
            { text: this.f.label(type), tone: this.typeTone(type) },
        ];
    }

    get facts() {
        if (!this.record) {
            return [];
        }
        const { code, warehouse } = this.record;
        const { aisles } = this.body;
        return [
            code && { text: code, mono: true },
            { text: warehouse.name },
            aisles.length > 0 && { text: this.intl.t('pallet.ui.locations.count-aisles-names', { count: aisles.length, names: aisles.join(', ') }) },
        ].filter(Boolean);
    }

    get actions() {
        if (!this.record) {
            return [];
        }
        return [
            { label: this.intl.t('pallet.ui.locations.count-zone'), icon: 'clipboard', run: this.count, disabled: !this.body.locations },
            { label: this.intl.t('pallet.ui.locations.edit'), icon: 'pencil', run: this.edit },
        ];
    }

    get menu() {
        if (!this.record) {
            return [];
        }
        const { locations } = this.body;
        return [
            { label: this.intl.t('pallet.ui.locations.show-its-locations'), icon: 'list', run: this.show },
            { label: this.intl.t('pallet.ui.locations.bulk-create-locations'), icon: 'grid', run: this.generate },
            { label: this.intl.t('pallet.ui.locations.print-labels'), icon: 'printer', run: this.print, disabled: !locations },
            { rule: true },
            {
                label: this.intl.t('pallet.ui.locations.delete-zone'),
                icon: 'trash',
                danger: true,
                run: this.remove,
                disabled: locations > 0,
                note: locations ? this.intl.t('pallet.ui.locations.it-has-locations') : null,
            },
        ];
    }

    get troubles() {
        const sum = (key) => this.body.racks.reduce((total, rack) => total + rack[key].length, 0);
        const [blocked, over, incomplete] = [sum('blocked'), sum('over'), sum('incomplete')];
        return {
            count: blocked + over + incomplete,
            text:
                [
                    blocked && this.intl.t('pallet.ui.locations.count-blocked', { count: blocked }),
                    over && this.intl.t('pallet.ui.locations.count-over', { count: over }),
                    incomplete && this.intl.t('pallet.ui.locations.count-incomplete', { count: incomplete }),
                ]
                    .filter(Boolean)
                    .join(', ') || this.intl.t('pallet.ui.locations.none'),
        };
    }

    get figures() {
        const { locations, capacity, on_hand, skus, racks } = this.body;
        const named = racks.filter((rack) => rack.rack);
        const shelves = [...new Set(named.map((rack) => rack.shelves))];
        return [
            {
                label: this.intl.t('pallet.ui.locations.locations'),
                value: this.f.num(locations),
                note: !named.length
                    ? ''
                    : shelves.length === 1
                      ? this.intl.t('pallet.ui.locations.racks-racks-shelves-shelves', { racks: named.length, shelves: shelves[0] })
                      : this.intl.t('pallet.ui.locations.count-racks', { count: named.length }),
            },
            {
                label: this.intl.t('pallet.ui.locations.capacity'),
                value: capacity ? this.f.num(capacity) : '—',
                note: capacity ? this.unitName(this.body.unit) : this.intl.t('pallet.ui.locations.not-set'),
            },
            { label: this.intl.t('pallet.ui.locations.on-hand'), value: this.f.num(on_hand), note: this.intl.t('pallet.ui.locations.count-skus', { count: skus }) },
            { label: this.intl.t('pallet.ui.locations.utilisation'), value: capacity ? this.f.pct(Math.round((on_hand / capacity) * 100)) : '—' },
            { label: this.intl.t('pallet.ui.locations.problems'), value: this.troubles.count, note: this.troubles.text, tone: this.troubles.count ? 'pk-t-crit' : '' },
        ];
    }

    get range() {
        const { temperature_controlled, temperature_range } = this.record;
        const { min, max } = temperature_range ?? {};
        return {
            name: temperature_controlled ? this.intl.t('pallet.ui.locations.controlled') : this.intl.t('pallet.ui.locations.ambient-not-controlled'),
            text: min !== undefined || max !== undefined ? this.intl.t('pallet.ui.locations.min-to-max-c', { min: min ?? '…', max: max ?? '…' }) : '—',
        };
    }

    get rules() {
        const { rotation, own, put_away, replenish_from, every_days } = this.body.rules;
        const names = {
            fefo: this.intl.t('pallet.ui.locations.first-to-expire-first-out'),
            fifo: this.intl.t('pallet.ui.locations.first-in-first-out'),
            lifo: this.intl.t('pallet.ui.locations.last-in-first-out'),
        };
        return [
            {
                label: this.intl.t('pallet.ui.locations.rotation'),
                value: `${names[rotation] ?? this.f.label(rotation)} · ${own ? this.intl.t('pallet.ui.locations.warehouse-2') : this.intl.t('pallet.ui.locations.the-usual')}`,
            },
            {
                label: this.intl.t('pallet.ui.locations.put-away'),
                value: put_away.length
                    ? this.intl.t('pallet.ui.locations.count-rules-numbers-sends-stock-here', { count: put_away.length, numbers: put_away.join(', ') })
                    : this.intl.t('pallet.ui.locations.no-rule-sends-stock-here'),
            },
            { label: this.intl.t('pallet.ui.locations.replenish-from'), value: replenish_from.join(', ') || '—' },
            { label: this.intl.t('pallet.ui.locations.counting'), value: this.intl.t('pallet.ui.locations.every-days-days', { days: every_days }) },
        ];
    }

    get racks() {
        return this.body.racks.map((rack) => {
            const { empty, blocked, over, incomplete } = rack;
            const level = rack.level;
            return {
                ...rack,
                id: rack.name ?? 'none',
                label: rack.rack ? rack.name : this.intl.t('pallet.ui.locations.no-rack'),
                text: this.f.pct(level === null ? null : Math.round(level)),
                tone: this.levelTone(level),
                badges: [
                    blocked.length && this.intl.t('pallet.ui.locations.count-blocked', { count: blocked.length }),
                    over.length && this.intl.t('pallet.ui.locations.count-over', { count: over.length }),
                ].filter(Boolean),
                note: incomplete.length
                    ? this.intl.t('pallet.ui.locations.count-have-no-capacity', { count: incomplete.length })
                    : empty.length && empty.length < rack.locations
                      ? empty.length > 3
                          ? this.intl.t('pallet.ui.locations.count-empty', { count: empty.length })
                          : this.intl.t('pallet.ui.locations.names-empty', { names: empty.join(', ') })
                      : empty.length
                        ? this.intl.t('pallet.ui.locations.all-empty')
                        : '',
            };
        });
    }

    go = (patch) =>
        this.hostRouter.transitionTo('console.pallet.facilities.locations.index', {
            queryParams: { warehouse: this.place.public_id, zone: this.record.public_id, aisle: '', rack: '', view: 'all', mode: '', page: 1, ...patch },
        });
    show = () => this.go({});
    openRack = (rack) => this.go({ aisle: rack.aisle ?? '', rack: rack.rack ?? '' });
    edit = () => editZone(this.flow, { warehouse: this.place, zone: this.record });
    generate = () => generateLocations(this.flow, { warehouse: this.place, zone: this.record });
    print = () => printLocationLabels(this.flow, { warehouse: this.place, locations: [], scope: { warehouse: this.place.public_id, zone: this.record.public_id } });
    count = () => planCount(this.flow, { warehouse: this.place, zone: this.record });
    openRules = () => this.openRoute('facilities.warehouses.index.details', this.place.public_id, { queryParams: { tab: 'rules' } });

    remove = async () => {
        const { name } = this.record;
        if (
            await this.flow.confirm({
                title: this.intl.t('pallet.ui.locations.delete-name', { name }),
                body: this.intl.t('pallet.ui.locations.the-zone-has-no-locations-put'),
                accept: this.intl.t('pallet.ui.locations.delete-zone'),
                danger: true,
                icon: 'trash',
            })
        ) {
            if (await this.act('remove', () => this.api.post(`warehouse-zones/${this.id}/remove`))) {
                this.close();
                this.told(this.intl.t('pallet.ui.locations.name-deleted', { name }));
            }
        }
    };
}
