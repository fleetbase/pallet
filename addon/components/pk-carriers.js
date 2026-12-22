import PkComponent, { tracked } from '../utils/pk-component';

const CAN = ['rates', 'labels', 'track', 'cancel', 'pickup', 'returns', 'customs', 'multi_parcel', 'proof_of_delivery', 'webhooks'];
const STATES = { connected: 'pk-ok', failed: 'pk-crit', untested: 'pk-neu' };

/**
 * The Carriers page of Pallet's settings: the carriers that extensions brought, and the organization's accounts with
 * them. Pallet has no carrier of its own, so without such an extension the page says only that.
 */
export default class PkCarriersComponent extends PkComponent {
    @tracked page = null;
    @tracked tested = null;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['carriers', 'warehouses'], this.load);
    }

    load = async () => {
        await Promise.resolve();
        await this.read('page', () => this.api.get('carriers'));
    };

    /** The server's sentence for somebody who may only read. */
    get denied() {
        return this.page?.refusal ?? null;
    }

    get isLocked() {
        return Boolean(this.denied) || !this.page?.is_ready;
    }

    get isEmpty() {
        return Boolean(this.page) && !this.page.carriers.length && !this.page.accounts.length;
    }

    words(capability) {
        return {
            rates: this.intl.t('pallet.ui.carriers.rates'),
            labels: this.intl.t('pallet.ui.carriers.labels'),
            track: this.intl.t('pallet.ui.carriers.tracking'),
            cancel: this.intl.t('pallet.ui.carriers.voiding'),
            pickup: this.intl.t('pallet.ui.carriers.pickups'),
            returns: this.intl.t('pallet.ui.carriers.return-labels'),
            customs: this.intl.t('pallet.ui.carriers.international'),
            multi_parcel: this.intl.t('pallet.ui.carriers.several-parcels'),
            proof_of_delivery: this.intl.t('pallet.ui.carriers.proof-of-delivery'),
            webhooks: this.intl.t('pallet.ui.carriers.live-updates'),
        }[capability];
    }

    kind(kind) {
        return kind === 'courier' ? this.intl.t('pallet.ui.carriers.courier') : this.intl.t('pallet.ui.carriers.parcel-carrier');
    }

    get carriers() {
        return (this.page?.carriers ?? []).map((carrier) => ({
            ...carrier,
            kindName: this.kind(carrier.kind),
            does: CAN.filter((one) => carrier.capabilities.includes(one))
                .map((one) => this.words(one))
                .join(', '),
            where: carrier.countries.length ? carrier.countries.join(', ') : this.intl.t('pallet.ui.carriers.any-country'),
            count: carrier.accounts ? this.intl.t('pallet.ui.carriers.n-accounts', { n: carrier.accounts }) : this.intl.t('pallet.ui.carriers.not-connected'),
        }));
    }

    get accounts() {
        const houses = new Map((this.page?.warehouses ?? []).map((house) => [house.uuid, house.name]));
        return (this.page?.accounts ?? []).map((account) => {
            const state = account.is_missing ? 'missing' : !account.is_enabled ? 'off' : account.status;
            return {
                ...account,
                state: {
                    text: {
                        missing: this.intl.t('pallet.ui.carriers.extension-not-installed'),
                        off: this.intl.t('pallet.ui.carriers.turned-off'),
                        connected: this.intl.t('pallet.ui.carriers.connected'),
                        failed: this.intl.t('pallet.ui.carriers.not-working'),
                        untested: this.intl.t('pallet.ui.carriers.not-tested'),
                    }[state],
                    tone: STATES[state] ?? (state === 'missing' ? 'pk-warn' : 'pk-neu'),
                    dot: true,
                },
                kindName: this.kind(account.kind),
                where: account.warehouses.length ? account.warehouses.map((uuid) => houses.get(uuid) ?? '—').join(', ') : this.intl.t('pallet.ui.carriers.all-warehouses'),
                said: [account.status_message, account.note].filter(Boolean).join(' · '),
                note: account.note ?? '',
            };
        });
    }

    carrierOf(account) {
        return this.page.carriers.find((carrier) => carrier.key === account.carrier);
    }

    connect = (carrier) => this.form({ carrier });
    edit = (account) => this.form({ carrier: this.carrierOf(account), account });
    form = (args) => this.flow.sheet('pk-carrier-account', { ...args, warehouses: this.page.warehouses, others: this.page.accounts.length }, { width: 640 });

    changed(body) {
        if (body?.accounts) {
            this.page = body;
        }
        this.api.changed('carriers');
    }

    put = async (account, data, said) => {
        const body = await this.act('put', () => this.api.put(`carriers/accounts/${account.id}`, data));
        if (body) {
            this.changed(body);
            this.flow.toast({ text: said });
        }
    };

    test = async (account) => {
        this.tested = null;
        const body = await this.act('test', () => this.api.post(`carriers/accounts/${account.id}/test`));
        if (body) {
            this.changed(body);
            this.tested = { name: account.name, isGood: body.account.status === 'connected', text: body.account.status_message };
        }
    };

    makeDefault = (account) => this.put(account, { is_default: true }, this.intl.t('pallet.ui.carriers.name-is-the-default-account', { name: account.name }));
    turn = (account) =>
        this.put(
            account,
            { is_enabled: !account.is_enabled },
            account.is_enabled ? this.intl.t('pallet.ui.carriers.name-is-turned-off', { name: account.name }) : this.intl.t('pallet.ui.carriers.name-is-turned-on', { name: account.name })
        );

    remove = async (account) => {
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.carriers.remove-name', { name: account.name }),
            body: this.intl.t('pallet.ui.carriers.its-keys-are-deleted-shipments-it'),
            accept: this.intl.t('pallet.ui.carriers.remove-account'),
            danger: true,
        });
        if (!sure) {
            return;
        }
        const body = await this.act('remove', () => this.api.delete(`carriers/accounts/${account.id}`));
        if (body) {
            this.changed(body);
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.name-removed', { name: account.name }) });
        }
    };
}
