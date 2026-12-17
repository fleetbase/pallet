import PkComponent, { tracked } from '../../utils/pk-component';
import { toField } from '../../utils/local-time';

/** Makes part of a lot a lot of its own. */
export default class BatchSplitComponent extends PkComponent {
    @tracked draft = {
        row: this.places[0]?.uuid ?? '',
        quantity: 1,
        number: `${this.record.number}-B`,
        expiry: toField(this.record.expires, false),
        supplier: this.record.supplier_lot ?? '',
    };

    get record() {
        return this.args.args.record;
    }

    get places() {
        return this.args.args.record.places
            .filter((place) => place.free > 0)
            .map((place) => ({
                ...place,
                name: `${place.warehouse} · ${place.location ?? this.intl.t('pallet.ui.lots.unbinned')} · ${this.intl.t('pallet.ui.lots.n-free', { n: this.f.num(place.free) })}`,
            }));
    }

    get place() {
        return this.places.find((place) => place.uuid === this.draft.row);
    }

    get left() {
        return (this.place?.free ?? 0) - (this.draft.quantity || 0);
    }

    save = async (event) => {
        event.preventDefault();
        const { row, quantity, number, expiry, supplier } = this.draft;
        const record = await this.act('save', () =>
            this.api.post(`lots/${this.record.public_id}/split`, { row, quantity, batch_number: number, expiry_date_at: expiry || null, supplier_lot: supplier || null })
        );
        if (record) {
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.n-units-are-lot-number-now', { n: this.f.num(quantity), number: record.number }) });
            this.args.close(record);
        }
    };
}
