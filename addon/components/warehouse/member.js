import PkComponent, { tracked } from '../../utils/pk-component';

/** Puts somebody on a warehouse’s team, or changes what they do there. */
export default class WarehouseMemberComponent extends PkComponent {
    @tracked draft = {
        user: this.args.args.member?.user ?? null,
        role: this.args.args.member?.role ?? 'picker',
        zones: this.args.args.member?.zones ?? [],
        shift: this.args.args.member?.shift ?? '',
        device: this.args.args.member?.device ?? '',
    };

    emailOf = (person) => person.email;

    toggleZone = (uuid) => {
        const { zones } = this.draft;
        this.put('draft', 'zones', zones.includes(uuid) ? zones.filter((zone) => zone !== uuid) : [...zones, uuid]);
    };

    save = async () => {
        const { warehouse, member } = this.args.args;
        const { user, ...values } = this.draft;
        const path = `warehouses/${warehouse.uuid}/team`;
        if (await this.act('save', () => (member ? this.api.patch(`${path}/${member.uuid}`, values) : this.api.post(path, { ...values, user: user.uuid })))) {
            this.args.close(true);
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.name-is-role-here', { name: user.name, role: this.args.args.roleName(values.role).toLowerCase() }));
        }
    };
}
