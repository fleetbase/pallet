import PkComponent, { tracked } from '../../utils/pk-component';

/** How often each class is counted, where, and whether counts are planned by themselves. `@args.programme` is the overview. */
export default class CycleCountProgrammeComponent extends PkComponent {
    @tracked draft = this.start;
    @tracked warehouses = [];

    constructor() {
        super(...arguments);
        this.read('warehouses', async () => (await this.api.get('warehouses/table', { limit: 200 })).data ?? []);
    }

    get start() {
        const { on, settings } = this.args.args.programme;
        return {
            on,
            A: settings.classes.A,
            B: settings.classes.B,
            C: settings.classes.C,
            lead_days: settings.lead_days ?? 2,
            warehouses: settings.warehouses ?? [],
            blind: settings.blind ?? true,
            freeze: settings.freeze ?? true,
        };
    }

    get classes() {
        const notes = { A: this.intl.t('pallet.ui.counts.the-first-80-of-what-is'), B: this.intl.t('pallet.ui.counts.the-next-15'), C: this.intl.t('pallet.ui.counts.the-rest') };
        return this.args.args.programme.classes.map((row) => ({ ...row, days: this.draft[row.class], note: notes[row.class] }));
    }

    get places() {
        return this.warehouses.map((row) => ({ ...row, isOn: this.draft.warehouses.includes(row.uuid) }));
    }

    flip = (key) => this.put('draft', key, !this.draft[key]);

    flipPlace = (row) => this.put('draft', 'warehouses', row.isOn ? this.draft.warehouses.filter((uuid) => uuid !== row.uuid) : [...this.draft.warehouses, row.uuid]);

    save = async () => {
        const { on, A, B, C, lead_days, warehouses, blind, freeze } = this.draft;
        const body = await this.act('save', () => this.api.put('counts/programme', { on, classes: { A, B, C }, lead_days, warehouses, blind, freeze }));
        if (body) {
            this.flow.toast({ text: this.intl.t('pallet.ui.counts.programme-saved') });
            this.args.close(body);
        }
    };
}
