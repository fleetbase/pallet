import PkComponent, { tracked } from '../../utils/pk-component';

let lastKey = 0;
const box = (from = {}) => ({ name: '', length: null, width: null, height: null, weight: null, ...from, key: (lastKey += 1) });

/** How this organization packs and ships: stations, boxes, the weight check, when stock leaves, and returns. */
export default class PickListSettingsComponent extends PkComponent {
    @tracked body = null;
    @tracked draft = null;
    @tracked stations = [];
    @tracked boxes = [];

    constructor() {
        super(...arguments);
        this.load();
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get('settings'));
        const now = body?.settings?.fulfilment;
        if (now && !this.isDestroying) {
            this.draft = { ...now, slip_note: now.slip_note ?? '' };
            this.stations = now.stations.map((name) => ({ name, key: (lastKey += 1) }));
            this.boxes = now.boxes.map(box);
        }
    };

    get refusal() {
        return this.body && !this.body.can_edit ? this.intl.t('pallet.ui.fulfil.you-need-permission-to-update-pallet') : null;
    }

    nameStation = (one, event) => (this.stations = this.stations.map((row) => (row.key === one.key ? { ...row, name: event.target.value } : row)));
    addStation = () => (this.stations = [...this.stations, { name: this.intl.t('pallet.ui.fulfil.pack-station-n', { n: this.stations.length + 1 }), key: (lastKey += 1) }]);
    dropStation = (one) => (this.stations = this.stations.filter((row) => row.key !== one.key));

    setBox = (one, field, event) => {
        const { value } = event.target;
        this.boxes = this.boxes.map((row) => (row.key === one.key ? { ...row, [field]: field === 'name' ? value : value === '' ? null : Number(value) } : row));
    };
    addBox = () => (this.boxes = [...this.boxes, box()]);
    dropBox = (one) => (this.boxes = this.boxes.filter((row) => row.key !== one.key));

    save = async (event) => {
        event.preventDefault();
        const { draft } = this;
        const body = await this.act('save', () =>
            this.api.put('settings', {
                settings: {
                    fulfilment: {
                        ...draft,
                        slip_note: draft.slip_note.trim() || null,
                        stations: this.stations.map((row) => row.name.trim()).filter(Boolean),
                        boxes: this.boxes
                            .filter((row) => row.name.trim())
                            .map(({ name, length, width, height, weight }) => ({ name: name.trim(), length, width, height, weight: weight ?? 0 })),
                    },
                },
            })
        );
        if (body) {
            this.api.changed('settings', 'picks', 'packing');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.packing-and-shipping-rules-saved') });
            this.args.close(body);
        }
    };
}
