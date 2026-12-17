import PkComponent, { tracked } from '../../utils/pk-component';

/** Who works at a warehouse and as what, who may see it at all, and what needs somebody’s approval. */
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

    get abilities() {
        const names = {
            see: this.intl.t('pallet.ui.warehousedoc.see-stock-and-queues'),
            receive: this.intl.t('pallet.ui.warehousedoc.receive'),
            move: this.intl.t('pallet.ui.warehousedoc.put-away-and-move'),
            pick: this.intl.t('pallet.ui.warehousedoc.pick-and-pack'),
            count: this.intl.t('pallet.ui.warehousedoc.count-blind'),
            approve_counts: this.intl.t('pallet.ui.warehousedoc.approve-counts'),
            adjust: this.intl.t('pallet.ui.warehousedoc.adjust-stock'),
            transfer: this.intl.t('pallet.ui.warehousedoc.transfer-out'),
            structure: this.intl.t('pallet.ui.warehousedoc.edit-structure'),
            rules: this.intl.t('pallet.ui.warehousedoc.edit-rules-and-labels'),
        };
        return this.body.abilities.map((id) => ({ id, label: names[id], roles: this.body.roles.map((role) => ({ role, may: this.body.can[role].includes(id) })) }));
    }

    get sights() {
        return [
            { id: 'everyone', label: this.intl.t('pallet.ui.warehousedoc.everyone-with-pallet-access'), note: this.intl.t('pallet.ui.warehousedoc.what-each-person-may-do-comes') },
            { id: 'members', label: this.intl.t('pallet.ui.warehousedoc.only-members-listed-here'), note: this.intl.t('pallet.ui.warehousedoc.lists-pickers-and-search-hide-it') },
            { id: 'members_read', label: this.intl.t('pallet.ui.warehousedoc.members-and-read-only-for-all'), note: this.intl.t('pallet.ui.warehousedoc.others-see-it-and-its-stock') },
        ];
    }

    get approvals() {
        const { approvals } = this.body.access;
        return [
            { id: 'adjustment', label: this.intl.t('pallet.ui.warehousedoc.adjustments-over'), unit: this.doc.info.figures.unit },
            { id: 'count', label: this.intl.t('pallet.ui.warehousedoc.count-variance-over'), unit: '%' },
            { id: 'transfer', label: this.intl.t('pallet.ui.warehousedoc.transfers-out-worth-over'), unit: this.f.symbol(this.currency), isMoney: true },
            { id: 'retire', label: this.intl.t('pallet.ui.warehousedoc.retiring-a-location'), isPlain: true },
        ].map((row) => ({ ...row, role: approvals[row.id]?.role, over: row.isMoney ? this.f.toMajor(approvals[row.id]?.over) : approvals[row.id]?.over }));
    }

    get currency() {
        return this.currentUser.getCompany?.()?.currency ?? this.currentUser.company?.currency;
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

    setSight = (visibility) => this.save({ visibility });
    setRole = (row, event) => this.save({ approvals: { [row.id]: { role: event.target.value || null } } });
    setOver = (row, event) => {
        const { value } = event.target;
        this.save({ approvals: { [row.id]: { over: value === '' ? null : row.isMoney ? this.f.toMinor(value) : Number(value) } } });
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
