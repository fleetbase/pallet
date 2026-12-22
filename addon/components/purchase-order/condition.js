import { registerDestructor } from '@ember/destroyable';
import PkComponent, { tracked } from '../../utils/pk-component';

/** Says what condition a line came in. Closes with what changed on the line. `@args`: `line`, `order`, `settings`, `places`. */
export default class PurchaseOrderConditionComponent extends PkComponent {
    @tracked damaged = this.line.damaged;
    @tracked missing = this.line.missing;
    @tracked draft = { reason: this.line.typed.reason ?? '', action: this.line.typed.action ?? 'return', note: this.line.typed.note ?? '' };
    @tracked kept = this.line.typed.files ?? [];
    @tracked photos = [];

    constructor() {
        super(...arguments);
        registerDestructor(this, () => this.photos.forEach((photo) => URL.revokeObjectURL(photo.url)));
    }

    get line() {
        return this.args.args.line;
    }

    /** All that was counted, with what the delivery note says should be there. */
    get total() {
        return this.line.now + this.line.missing;
    }

    get most() {
        return this.line.serialized ? this.line.now : this.total - this.missing;
    }

    get good() {
        return Math.max(0, (this.line.serialized ? this.line.now : this.total - this.missing) - this.damaged);
    }

    get goodPlace() {
        const { line } = this;
        return (line.needs_check ? this.args.args.places.quarantine?.name : null) ?? line.placeName ?? '';
    }

    get damagedPlace() {
        return this.args.args.places.damaged?.name ?? this.line.placeName ?? '';
    }

    get reasons() {
        const { reason } = this.draft;
        const list = this.args.args.settings.damage_reasons ?? [];
        return reason && !list.includes(reason) ? [...list, reason] : list;
    }

    get actions() {
        return [
            {
                id: 'return',
                name: this.intl.t('pallet.ui.receiving.return-to-supplier'),
                hint: this.intl.t('pallet.ui.receiving.return-opens-a-discrepancy-on-the', { place: this.damagedPlace || this.intl.t('pallet.ui.receiving.quarantine') }),
            },
            {
                id: 'keep',
                name: this.intl.t('pallet.ui.receiving.keep-as-damaged-stock'),
                hint: this.intl.t('pallet.ui.receiving.they-stay-in-place-as-damaged', { place: this.damagedPlace || this.intl.t('pallet.ui.receiving.quarantine') }),
            },
            { id: 'write_off', name: this.intl.t('pallet.ui.receiving.write-off'), hint: this.intl.t('pallet.ui.receiving.they-are-received-and-taken-off') },
        ];
    }

    get hint() {
        return this.actions.find((action) => action.id === this.draft.action)?.hint;
    }

    get needs() {
        return this.damaged > 0
            ? !this.draft.reason
                ? this.intl.t('pallet.ui.receiving.choose-what-is-wrong')
                : !this.kept.length && !this.photos.length
                  ? this.intl.t('pallet.ui.receiving.add-a-photo-of-the-damage')
                  : null
            : null;
    }

    setCount = (field, event) => {
        const value = Math.max(0, parseInt(event.target.value, 10) || 0);
        const most = field === 'damaged' ? this.most : this.line.serialized ? Infinity : this.total - this.damaged;
        this[field] = Math.min(value, most);
        event.target.value = this[field];
    };

    addPhotos = (event) => {
        const files = [...event.target.files];
        event.target.value = '';
        this.photos = [...this.photos, ...files.map((file) => ({ file, name: file.name, url: URL.createObjectURL(file) }))].slice(0, 10);
    };

    dropPhoto = (photo) => {
        this.photos = this.photos.filter((one) => one !== photo);
        this.kept = this.kept.filter((one) => one !== photo);
    };

    save = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const stored = await this.act('save', async () => {
            const files = [];
            for (const { file, name } of this.damaged ? this.photos : []) {
                const { uuid, url } = await this.api.attach(file, {
                    subject: { uuid: this.args.args.order.uuid, type: 'pallet:purchase-order' },
                    type: 'receipt_photo',
                    path: 'pallet/receipts',
                });
                files.push({ uuid, name, url });
            }
            return files;
        });
        if (stored) {
            const { damaged, missing, draft } = this;
            this.args.close({
                now: this.good + damaged,
                damaged,
                missing,
                reason: damaged ? draft.reason : null,
                action: draft.action,
                note: draft.note || null,
                files: damaged ? [...this.kept, ...stored] : [],
            });
        }
    };
}
