import PkComponent, { tracked } from '../utils/pk-component';

/**
 * Connects an account with a carrier, or changes one. The fields are the ones the carrier's driver declared; a secret
 * is never read back, so an empty one keeps what is saved. `@args`: `carrier` (its profile), `account` when changing,
 * `warehouses` [{ uuid, name }], `others` how many accounts there are already.
 */
export default class PkCarrierAccountComponent extends PkComponent {
    @tracked draft = this.fresh();
    @tracked saved = null;
    @tracked isCopied = false;

    constructor() {
        super(...arguments);
        this.args.guard?.(() =>
            this.isDirty
                ? {
                      title: this.intl.t('pallet.ui.carriers.leave-without-saving'),
                      body: this.intl.t('pallet.ui.carriers.what-you-typed-is-not-kept'),
                      accept: this.intl.t('pallet.ui.carriers.leave'),
                      cancel: this.intl.t('pallet.ui.carriers.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    fresh() {
        const { carrier, account, others } = this.args.args;
        const values = {};
        carrier.fields.forEach((field) => (values[field.key] = field.type === 'secret' ? '' : (account?.values?.[field.key] ?? field.default ?? (field.type === 'toggle' ? false : ''))));
        return {
            name: account?.name ?? '',
            source: account?.credentials_source ?? '',
            values,
            is_sandbox: account?.is_sandbox ?? false,
            is_default: account ? account.is_default : !others,
            warehouses: account?.warehouses ?? [],
            default_service: account?.options?.default_service ?? '',
            label_format: account?.options?.label_format ?? '',
            label_size: account?.options?.label_size ?? '',
        };
    }

    isDirty = false;

    /** Anything typed through `bind` or `setter` counts as a change. */
    didPut() {
        this.isDirty = true;
    }

    get carrier() {
        return this.args.args.carrier;
    }

    get account() {
        return this.saved ?? this.args.args.account ?? null;
    }

    get title() {
        return this.account ? this.intl.t('pallet.ui.carriers.change-name', { name: this.account.name }) : this.intl.t('pallet.ui.carriers.connect-name', { name: this.carrier.name });
    }

    get isShared() {
        return Boolean(this.draft.source);
    }

    get fields() {
        const kept = this.account?.secrets ?? {};
        return this.carrier.fields.map((field) => ({
            ...field,
            id: `pk-car-field-${field.key}`,
            isToggle: field.type === 'toggle',
            isSelect: field.type === 'select',
            isSecret: field.type === 'secret',
            inputType: field.type === 'secret' ? 'password' : field.type === 'number' ? 'number' : 'text',
            value: this.draft.values[field.key],
            isKept: field.type === 'secret' && Boolean(kept[field.key]),
            hint: field.type === 'secret' && kept[field.key] ? this.intl.t('pallet.ui.carriers.saved-type-a-new-one-to') : field.placeholder || field.label,
            isNeeded: field.required && !(field.type === 'secret' && kept[field.key]),
        }));
    }

    get formats() {
        return this.carrier.label_formats.map((id) => ({ id, name: id.toUpperCase() }));
    }

    get houses() {
        return this.args.args.warehouses.map((house) => ({ ...house, isOn: this.draft.warehouses.includes(house.uuid) }));
    }

    get failed() {
        return this.saved && this.saved.status !== 'connected' ? (this.saved.status_message ?? this.intl.t('pallet.ui.carriers.the-connection-could-not-be-tested')) : null;
    }

    get needs() {
        if (this.isShared) {
            return null;
        }
        const missing = this.fields.find((field) => field.isNeeded && (field.value === '' || field.value === null || field.value === undefined));
        return missing ? this.intl.t('pallet.ui.carriers.field-is-needed', { field: missing.label }) : null;
    }

    type = (field, event) => {
        const { target } = event;
        const value = field.type === 'toggle' ? target.checked : target.value;
        this.draft = { ...this.draft, values: { ...this.draft.values, [field.key]: value } };
        this.isDirty = true;
        this.error = null;
    };

    /** A switch hands over its value, not an event. */
    setField = (field, value) => {
        this.draft = { ...this.draft, values: { ...this.draft.values, [field.key]: Boolean(value) } };
        this.isDirty = true;
        this.error = null;
    };

    setSource = (id) => {
        this.draft = { ...this.draft, source: id };
        this.isDirty = true;
    };

    house = (house) => {
        const { warehouses } = this.draft;
        this.draft = { ...this.draft, warehouses: house.isOn ? warehouses.filter((uuid) => uuid !== house.uuid) : [...warehouses, house.uuid] };
        this.isDirty = true;
    };

    copy = async () => {
        await navigator.clipboard?.writeText(this.account.webhook_url);
        this.isCopied = true;
    };

    save = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const { draft, account, carrier } = this;
        const data = {
            name: draft.name.trim() || null,
            credentials_source: draft.source || null,
            values: draft.values,
            is_sandbox: draft.is_sandbox,
            is_default: draft.is_default,
            warehouses: draft.warehouses,
            options: { default_service: draft.default_service || null, label_format: draft.label_format || null, label_size: draft.label_size || null },
        };
        const body = await this.act('save', () => (account ? this.api.put(`carriers/accounts/${account.id}`, data) : this.api.post('carriers/accounts', { ...data, carrier: carrier.key })));
        if (!body) {
            return;
        }
        this.isDirty = false;
        this.api.changed('carriers');
        if (body.account.status === 'connected') {
            this.args.close(body.account);
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.name-is-connected', { name: body.account.name }) });
            return;
        }
        // it is saved, and the carrier said no: the form stays, with what the carrier said
        this.saved = body.account;
        const values = { ...this.draft.values };
        carrier.fields.filter((field) => field.type === 'secret').forEach((field) => (values[field.key] = ''));
        this.draft = { ...this.draft, name: body.account.name, values };
    };
}
