import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';

/** After the first count: the lines too far off are counted again, by whoever is asked, without seeing either figure. */
export default class CycleCountRecountComponent extends DocStage {
    @tracked people = [];
    @tracked chosen = {};

    constructor() {
        super(...arguments);
        this.read('people', () => this.api.get(`counts/${this.record.public_id}/people`));
    }

    get over() {
        return this.record.items
            .filter((item) => item.is_over)
            .map((item) => ({
                ...item,
                person: item.uuid in this.chosen ? this.chosen[item.uuid] : (this.people.find((person) => person.uuid === item.recount_by?.uuid) ?? null),
                isDone: this.isSent && Boolean(item.recounted_at),
            }));
    }

    get held() {
        return this.record.items.filter((item) => !item.is_over);
    }

    /** They were sent: what is left is counting them. */
    get isSent() {
        return this.record.stage === 'recount';
    }

    get actions() {
        if (this.isSent) {
            return [{ label: this.intl.t('pallet.ui.counts.continue-counting'), icon: 'scan', primary: true, run: this.doc.openScreen }];
        }
        return [
            { label: this.intl.t('pallet.ui.counts.go-on-without-a-recount'), run: this.skip, disabled: Boolean(this.busy) },
            { label: this.intl.t('pallet.ui.counts.send-n-to-recount', { n: this.over.length }), icon: 'refresh', primary: true, run: this.send, disabled: Boolean(this.busy) },
        ];
    }

    choose = (item, person) => {
        this.chosen = { ...this.chosen, [item.uuid]: person };
    };

    send = () =>
        this.step(
            'recount',
            `counts/${this.record.public_id}/recount`,
            { people: Object.fromEntries(this.over.map((item) => [item.uuid, item.person?.uuid ?? null])) },
            this.intl.t('pallet.ui.counts.sent-to-recount')
        );

    skip = async () => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.counts.go-on-without-a-recount-2'),
            body: this.intl.t('pallet.ui.counts.the-first-figures-stand-and-the'),
            accept: this.intl.t('pallet.ui.counts.go-to-review'),
            cancel: this.intl.t('pallet.ui.counts.back'),
        });
        if (isSure) {
            await this.step('skip', `counts/${this.record.public_id}/skip-recount`, {});
        }
    };

    get progress() {
        const { record, f } = this;
        return [
            { name: this.intl.t('pallet.ui.counts.lines'), value: f.num(record.lines) },
            { name: this.intl.t('pallet.ui.counts.counted'), value: f.num(record.counted) },
            { name: this.intl.t('pallet.ui.counts.over-tolerance'), value: f.num(this.over.length) },
            {
                name: this.intl.t('pallet.ui.counts.recounted'),
                value: this.intl.t('pallet.ui.counts.done-of-all', { done: this.over.filter((item) => item.isDone).length, all: this.over.length }),
            },
        ];
    }

    get tolerance() {
        const { rules } = this.record;
        return [
            { name: this.intl.t('pallet.ui.counts.units'), value: `±${rules.units}` },
            { name: this.intl.t('pallet.ui.counts.percent'), value: `±${rules.percent}%` },
            { name: this.intl.t('pallet.ui.counts.recounts'), value: this.intl.t('pallet.ui.counts.up-to-n-then-review', { n: rules.recounts }) },
        ];
    }
}
