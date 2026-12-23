import PkComponent, { tracked, service } from './pk-component';

const TYPES = ['pick', 'bulk', 'receiving', 'staging', 'dock', 'quarantine', 'returns', 'storage'];
const TYPE_TONES = { receiving: 'pk-ok', pick: 'pk-info', bulk: 'pk-vio', staging: 'pk-sky', dock: 'pk-neu', quarantine: 'pk-crit', returns: 'pk-warn', storage: 'pk-neu' };
const STATE_TONES = {
    active: 'pk-ok pk-dot',
    empty: 'pk-neu',
    over: 'pk-crit',
    blocked: 'pk-crit pk-dot',
    incomplete: 'pk-warn',
    retired: 'pk-neu',
    maintenance: 'pk-warn',
    inactive: 'pk-neu',
};

/** What a change to a location makes other screens read again. */
export const LOCATION_TOPICS = ['locations', 'warehouses', 'stock'];

/** The change sets undone on this screen: a banner about one of them goes, wherever Undo was pressed. */
class Undone {
    @tracked ids = [];
    has = (set) => Boolean(set) && this.ids.includes(set.id);
}

export const undone = new Undone();

/** How locations and zones are named, coloured and undone, for the window, its sheets and its flows. */
export const withLocations = (Base) =>
    class extends Base {
        types = TYPES;

        typeTone = (type) => TYPE_TONES[type] ?? 'pk-neu';
        stateTone = (state) => STATE_TONES[state] ?? 'pk-neu';

        stateName = (state) =>
            ({
                over: this.intl.t('pallet.ui.locations.over-capacity'),
                empty: this.intl.t('pallet.ui.locations.empty'),
                active: this.intl.t('pallet.ui.locations.active'),
                blocked: this.intl.t('pallet.ui.locations.blocked'),
                incomplete: this.intl.t('pallet.ui.locations.incomplete'),
                retired: this.intl.t('pallet.ui.locations.retired'),
                maintenance: this.intl.t('pallet.ui.locations.maintenance'),
            })[state] ?? this.f.label(state);

        /** What each of the three things a block can stop is called. */
        get stopNames() {
            return {
                putaway: this.intl.t('pallet.ui.locations.put-away-and-moves-in'),
                picking: this.intl.t('pallet.ui.locations.picking'),
                counting: this.intl.t('pallet.ui.locations.counting'),
            };
        }

        levelTone = (level) => (level > 100 ? 'pk-crit' : level > 90 ? 'pk-warn' : '');

        rackOf = (row) => [row.aisle, row.rack].filter(Boolean).join('-');

        zoneName = (zone) =>
            !zone ? this.intl.t('pallet.ui.locations.no-zone') : zone.code && zone.name && zone.code !== zone.name ? `${zone.code} · ${zone.name}` : zone.code || zone.name;
        zoneCode = (zone) => (zone ? zone.code || zone.name : this.intl.t('pallet.ui.locations.no-zone'));

        sizeOf = (size) => {
            const sides = [size?.length, size?.width, size?.height].filter(Boolean);
            return sides.length ? `${sides.map((side) => this.f.num(side)).join(' × ')} ${size.unit || 'mm'}` : null;
        };

        unitName = (unit) => (unit === 'units' || !unit ? this.intl.t('pallet.ui.locations.units') : unit);

        /** A location as the flows take it. */
        refOf = (row) => ({ uuid: row.uuid, public_id: row.public_id, name: row.name, bin_number: row.name });

        /** Says a change was made, with Undo while the server still can. */
        told(text, set) {
            this.api.changed(...LOCATION_TOPICS);
            this.flow.toast({ text, ...(set?.id ? { action: { label: this.intl.t('pallet.ui.locations.undo'), fn: () => this.undoSet(set) } } : {}) });
        }

        undoSet = async (set) => {
            const { api, flow } = this;
            const words = { done: this.intl.t('pallet.ui.locations.undone'), kept: (names) => this.intl.t('pallet.ui.locations.undone-except-names-changed-since', { names }) };
            try {
                const { kept = [] } = (await api.post(`change-sets/${set.id}/undo`)) ?? {};
                flow.toast({
                    text: kept.length
                        ? words.kept(
                              kept
                                  .map((row) => row.name ?? row.location)
                                  .filter(Boolean)
                                  .slice(0, 4)
                                  .join(', ')
                          )
                        : words.done,
                });
                undone.ids = [...undone.ids, set.id];
                api.changed(...LOCATION_TOPICS);
                return true;
            } catch (error) {
                flow.toast({ text: api.message(error), tone: 'crit' });
                return false;
            }
        };
    };

export default withLocations(PkComponent);
export { tracked, service };
