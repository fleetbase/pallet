import LocationComponent, { tracked } from '../../utils/pk-location';

/** Sets the barcode of one location, by scanner or keyboard: `{ location }`. */
export default class BinLocationBarcodeComponent extends LocationComponent {
    @tracked code = this.args.args.location.barcode ?? this.args.args.location.name;

    get label() {
        return { top: '', code: this.args.args.location.name, value: this.code.trim() || this.args.args.location.name };
    }

    save = async (event) => {
        event?.preventDefault();
        const { uuid, name } = this.args.args.location;
        const done = await this.act('save', () => this.api.post('bin-locations/barcodes', { codes: { [uuid]: this.code.trim() || name } }));
        if (done) {
            this.told(this.intl.t('pallet.ui.locationflows.barcode-of-name-saved', { name }), done.change_set);
            this.args.close(done);
        }
    };
}
