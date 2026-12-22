import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';

/** Who counts what: a count is cut into tasks by aisle, and each goes to somebody. */
export default class CycleCountAssignComponent extends DocStage {
    @tracked people = null;
    @tracked chosen = {};

    constructor() {
        super(...arguments);
        this.loadPeople();
        this.listen(['counts'], () => this.loadPeople());
    }

    loadPeople() {
        return this.read('people', () => this.api.get(`counts/${this.record.public_id}/people`));
    }

    get tasks() {
        return this.record.tasks.map((task) => ({
            ...task,
            name: task.task ? this.intl.t('pallet.ui.counts.aisle-name', { name: task.task }) : this.intl.t('pallet.ui.counts.without-an-aisle'),
            person: task.task in this.chosen ? this.chosen[task.task] : task.assigned_to,
            share: (task.counted / Math.max(1, task.lines)) * 100,
        }));
    }

    get isChanged() {
        return this.tasks.some((task) => (task.person?.uuid ?? null) !== (task.assigned_to?.uuid ?? null));
    }

    get isStarted() {
        return ['counting', 'recount'].includes(this.record.state);
    }

    get actions() {
        return [
            ...(this.isChanged ? [{ label: this.intl.t('pallet.ui.counts.assign-and-notify'), icon: 'send', primary: true, run: this.assign, disabled: Boolean(this.busy) }] : []),
            {
                label: this.isStarted ? this.intl.t('pallet.ui.counts.continue-counting') : this.intl.t('pallet.ui.counts.start-counting'),
                icon: 'scan',
                primary: !this.isChanged,
                run: this.doc.openScreen,
            },
        ];
    }

    get counters() {
        const most = Math.max(1, ...(this.people ?? []).map((person) => this.linesOf(person).total));
        return (this.people ?? []).map((person) => {
            const { tasks, lines, total } = this.linesOf(person);
            return {
                ...person,
                roleName: person.role ? this.f.label(person.role) : '—',
                taskNames: tasks.map((task) => task.name).join(', ') || '—',
                linesText: lines,
                load: (total / most) * 100,
                total,
                today: [...person.others, ...person.picks].join(', ') || this.intl.t('pallet.ui.counts.nothing-else-open'),
            };
        });
    }

    linesOf(person) {
        const tasks = this.tasks.filter((task) => task.person?.uuid === person.uuid);
        const lines = tasks.reduce((sum, task) => sum + task.lines, 0);
        return { tasks, lines, total: lines + Math.max(0, person.load - person.lines) };
    }

    choose = (task, person) => {
        this.chosen = { ...this.chosen, [task.task]: person };
    };

    everyone = (person) => {
        this.chosen = Object.fromEntries(this.record.tasks.map((task) => [task.task, person]));
    };

    roleOf = (person) => (person.role ? this.f.label(person.role) : null);

    assign = async () => {
        const people = Object.fromEntries(this.tasks.map((task) => [task.task, task.person?.uuid ?? null]));
        if (await this.step('assign', `counts/${this.record.public_id}/assign`, { people }, this.intl.t('pallet.ui.counts.assigned-they-were-told-in-pallet'))) {
            this.chosen = {};
        }
    };
}
