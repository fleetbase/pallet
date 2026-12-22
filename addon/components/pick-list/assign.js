import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * Who walks a pick list. With `lists` it gives each one out; with `list` it hands one over while it is being picked,
 * keeping the stops already done.
 */
export default class PickListAssignComponent extends PkComponent {
    @tracked staff = null;
    @tracked chosen = Object.fromEntries(this.lists.map((list) => [list.public_id, list.picker?.uuid ?? '']));

    constructor() {
        super(...arguments);
        this.load();
    }

    load = () => this.read('staff', () => this.api.get('picking/staff'));

    get isHandOver() {
        return Boolean(this.args.args.list);
    }

    get lists() {
        const { lists, list } = this.args.args;
        return lists ?? [list];
    }

    get rows() {
        return this.lists.map((list) => ({ ...list, chosen: this.chosen[list.public_id], left: list.stops - list.done }));
    }

    give = (id, event) => {
        this.chosen = { ...this.chosen, [id]: event.target.value };
        this.error = null;
    };

    giveAll = (event) => (this.chosen = Object.fromEntries(this.lists.map((list) => [list.public_id, event.target.value])));

    get changed() {
        return this.lists.filter((list) => (list.picker?.uuid ?? '') !== this.chosen[list.public_id]);
    }

    get isReady() {
        return this.changed.length > 0 && (!this.isHandOver || Boolean(this.chosen[this.lists[0].public_id]));
    }

    save = async (event) => {
        event.preventDefault();
        const { changed, isHandOver, chosen } = this;
        const done = await this.act('save', async () => {
            for (const { public_id } of changed) {
                await (isHandOver
                    ? this.api.post(`picking/lists/${public_id}/hand-over`, { to: chosen[public_id] })
                    : this.api.put(`picking/lists/${public_id}`, { assigned_to_uuid: chosen[public_id] || null }));
            }
        });
        if (done) {
            this.api.changed('picks', 'waves');
            const name = this.staff.find((person) => person.uuid === chosen[changed[0].public_id])?.name;
            this.flow.toast({
                text: isHandOver
                    ? this.intl.t('pallet.ui.fulfil.number-handed-over-to-name', { number: changed[0].number, name })
                    : this.intl.t('pallet.ui.fulfil.n-pick-lists-given-out', { n: changed.length }),
            });
            this.args.close(true);
        }
    };
}
