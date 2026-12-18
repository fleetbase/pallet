import PkComponent, { tracked } from '../../utils/pk-component';

/** Who works at a warehouse and as what, and what has to be approved there. What they may do is in their permissions. */
export default class WarehouseTabStaffComponent extends PkComponent {
    @tracked body = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    get doc() {
        return this.args.doc;
    }

    load = () => this.read('body', () => this.api.get(`warehouses/${this.doc.id}/team`));

    roleName = (role) =>
        ({
            manager: this.intl.t('pallet.ui.warehousedoc.manager'),
            supervisor: this.intl.t('pallet.ui.warehousedoc.supervisor'),
            receiver: this.intl.t('pallet.ui.warehousedoc.receiver'),
            picker: this.intl.t('pallet.ui.warehousedoc.picker'),
            counter: this.intl.t('pallet.ui.warehousedoc.counter'),
        })[role];
    roleTone = (role) => ({ manager: 'pk-vio', supervisor: 'pk-info', receiver: 'pk-ok', picker: 'pk-sky', counter: 'pk-neu' })[role];

    get members() {
        const { zones } = this.body;
        return this.body.members.map((member) => {
            const { picks, counts, receipts } = member.tasks;
            return {
                ...member,
                id: member.uuid ?? `manager-${member.user.uuid}`,
                zoneText: member.zones.length
                    ? zones
                          .filter((zone) => member.zones.includes(zone.uuid))
                          .map((zone) => zone.code || zone.name)
                          .join(', ')
                    : this.intl.t('pallet.ui.warehousedoc.all'),
                active: member.is_me ? this.intl.t('pallet.ui.warehousedoc.now-2') : this.f.ago(member.last_active),
                work:
                    [
                        picks && this.intl.t('pallet.ui.warehousedoc.count-pick-lists-2', { count: picks }),
                        counts && this.intl.t('pallet.ui.warehousedoc.count-counts', { count: counts }),
                        receipts && this.intl.t('pallet.ui.warehousedoc.count-receipts', { count: receipts }),
                    ]
                        .filter(Boolean)
                        .join(', ') || '0',
            };
        });
    }

    get approvals() {
        const { approvals } = this.body.access;
        return [
            { id: 'adjustment', label: this.intl.t('pallet.ui.warehousedoc.adjustments-over'), unit: this.doc.info.figures.unit },
            { id: 'transfer', label: this.intl.t('pallet.ui.warehousedoc.transfers-out-worth-over'), isMoney: true },
        ].map((row) => ({ ...row, over: approvals[row.id]?.over ?? null }));
    }

    get currency() {
        return this.f.homeCurrency();
    }

    save = async (values) => {
        const body = await this.act('access', () => this.api.put(`warehouses/${this.doc.id}/settings/access`, values));
        if (body) {
            this.body = { ...this.body, access: body.settings };
            this.api.changed('warehouses');
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
            this.load();
        }
    };

    openIam = () => this.hostRouter.transitionTo('console.iam.roles');
    setOver = (row, event) => {
        const { value } = event.target;
        this.save({ approvals: { [row.id]: { over: value === '' ? null : Number(value) } } });
    };

    /** An amount is kept as it is typed and saved when the field is left, as the other limit is. */
    #typed = {};
    typeOver = (row, amount) => (this.#typed[row.id] = { over: amount });
    keepOver = (row) => {
        const { [row.id]: typed } = this.#typed;
        if (typed && typed.over !== row.over) {
            delete this.#typed[row.id];
            this.save({ approvals: { [row.id]: typed } });
        }
    };

    add = () => this.open({});
    edit = (member) => this.open({ member });
    open = (args) =>
        this.flow.dialog(
            'warehouse/member',
            { warehouse: this.doc.ref, zones: this.body.zones, roles: this.body.roles, roleName: this.roleName, ...args },
            { width: 520, label: this.intl.t('pallet.ui.warehousedoc.team-member'), onClose: (done) => done && !this.isDestroying && this.load() }
        );
    changeManager = () => this.doc.edit('manager');

    remove = async (member) => {
        if (
            !(await this.flow.confirm({
                title: this.intl.t('pallet.ui.warehousedoc.remove-name-from-the-team', { name: member.user.name }),
                body: this.intl.t('pallet.ui.warehousedoc.their-account-and-their-other-warehouses'),
                accept: this.intl.t('pallet.ui.warehousedoc.remove'),
                danger: true,
                icon: 'user',
            }))
        ) {
            return;
        }
        if (await this.act('remove', () => this.api.delete(`warehouses/${this.doc.id}/team/${member.uuid}`))) {
            this.load();
        } else {
            this.flow.toast({ text: this.error, tone: 'crit' });
        }
    };
}
