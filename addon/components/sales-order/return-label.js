import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * A return's label from a connected carrier: the one it has, or a short form to make one. `@record` is the return as
 * its card has it. Draws nothing when the return has no label and no connected carrier makes them.
 */
export default class SalesOrderReturnLabelComponent extends PkComponent {
    @tracked draft = null;

    get about() {
        return this.args.record.carrier_label ?? { label: null, accounts: [] };
    }

    get label() {
        const { label } = this.about;
        return label && !label.voided_at ? label : null;
    }

    get accounts() {
        return this.about.accounts;
    }

    get account() {
        return this.accounts.find((one) => one.id === this.draft?.account) ?? this.accounts[0];
    }

    get text() {
        const { label, f } = this;
        return [`${label.carrier}${label.service ? ` ${label.service}` : ''}`, label.price === null ? null : f.money(label.price, label.currency), f.when(label.made_at)]
            .filter(Boolean)
            .join(' · ');
    }

    get papers() {
        return this.label.documents.map((paper) => ({ ...paper, name: [this.intl.t('pallet.ui.carriers.label'), paper.parcel].filter(Boolean).join(' ') }));
    }

    get needs() {
        const { draft, account } = this;
        if (account.needs_weight && !(draft.weight > 0)) {
            return this.intl.t('pallet.ui.carriers.give-the-parcels-weight');
        }
        return account.needs_size && !(draft.length > 0 && draft.width > 0 && draft.height > 0) ? this.intl.t('pallet.ui.carriers.give-the-parcels-length-width-and') : null;
    }

    start = () => {
        const [first] = this.accounts;
        this.error = null;
        this.draft = { account: first.id, service: first.default_service ?? '', weight: null, length: null, width: null, height: null };
    };

    stop = () => (this.draft = null);

    setAccount = (event) => {
        const next = this.accounts.find((one) => one.id === event.target.value);
        this.draft = { ...this.draft, account: next.id, service: next.default_service ?? '' };
    };

    changed() {
        this.api.changed('sales-orders', 'returns');
        this.args.onChanged?.();
    }

    make = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const { draft } = this;
        const done = await this.act('label', () =>
            this.api.post(`sales-returns/${this.args.record.public_id}/label`, {
                account: draft.account,
                service: draft.service || null,
                parcels: [{ weight: draft.weight, length: draft.length, width: draft.width, height: draft.height }],
            })
        );
        if (done) {
            this.draft = null;
            this.changed();
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.return-label-made-for-number', { number: this.args.record.number }) });
        }
    };

    open = (paper) =>
        paper.url
            ? window.open(paper.url, '_blank', 'noopener')
            : this.act('file', () =>
                  this.api.download(`sales-returns/${this.args.record.public_id}/label/${paper.id}`, {}, { fileName: `${this.args.record.number}-label.${paper.format}` })
              );

    void = async () => {
        const names = { carrier: this.label.carrier, number: this.args.record.number };
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.carriers.void-the-return-label-of-number', names),
            body: this.intl.t('pallet.ui.carriers.carrier-is-told-to-cancel-it-2', names),
            accept: this.intl.t('pallet.ui.carriers.void-the-label'),
            cancel: this.intl.t('pallet.ui.carriers.keep-it'),
            danger: true,
        });
        if (sure && (await this.act('void', () => this.api.post(`sales-returns/${this.args.record.public_id}/label/void`)))) {
            this.changed();
            this.flow.toast({ text: this.intl.t('pallet.ui.carriers.return-label-voided') });
        }
    };
}
