import PkComponent, { tracked } from '../../utils/pk-component';
import { fromPrice, toPrice } from '../../utils/supplier';

/** What a supplier charges for one product. `@args`: `supplier`, and the `row` to change; without one a product is picked. */
export default class SupplierPriceComponent extends PkComponent {
    @tracked product = this.row ? { product_uuid: this.row.product_uuid, name: this.row.name } : null;
    @tracked draft = {
        supplier_sku: this.row?.supplier_sku ?? '',
        pack_name: this.row?.pack_name ?? '',
        pack_size: this.row?.pack_size ?? '',
        moq: this.row?.moq ?? '',
        price: fromPrice(this.row?.price, this.currency),
        lead_days: this.row?.lead_days ?? '',
        is_preferred: this.row?.is_preferred ?? false,
    };
    @tracked breaks = (this.row?.breaks ?? []).map((step) => ({ from: step.from, price: fromPrice(step.price, this.currency) }));

    get row() {
        return this.args.args.row;
    }

    get supplier() {
        return this.args.args.supplier;
    }

    get currency() {
        return this.row?.currency ?? this.supplier.currency;
    }

    get unit() {
        return this.f.symbol(this.currency);
    }

    get packs() {
        return [
            this.intl.t('pallet.ui.suppliers.each'),
            this.intl.t('pallet.ui.suppliers.case'),
            this.intl.t('pallet.ui.suppliers.carton'),
            this.intl.t('pallet.ui.suppliers.box'),
            this.intl.t('pallet.ui.suppliers.bag'),
            this.intl.t('pallet.ui.suppliers.pack'),
            this.intl.t('pallet.ui.suppliers.pallet'),
            this.intl.t('pallet.ui.suppliers.roll'),
        ];
    }

    pickProduct = (product) => {
        this.product = product;
        this.error = null;
    };

    metaOf = (product) => product.sku;
    addBreak = () => (this.breaks = [...this.breaks, { from: '', price: '' }]);
    dropBreak = (index) => (this.breaks = this.breaks.filter((step, at) => at !== index));
    setBreak = (index, key) => (event) => {
        this.breaks = this.breaks.map((step, at) => (at === index ? { ...step, [key]: event.target.value } : step));
        this.error = null;
    };

    save = async (event) => {
        event.preventDefault();
        const { draft, currency } = this;
        const number = (value) => (value === '' || value === null ? null : Number(value));
        const body = {
            ...draft,
            currency,
            price: toPrice(draft.price, currency),
            pack_size: number(draft.pack_size),
            moq: number(draft.moq),
            lead_days: number(draft.lead_days),
            breaks: this.breaks.filter((step) => step.from && step.price).map((step) => ({ from: Number(step.from), price: toPrice(step.price, currency) })),
        };
        if (await this.act('save', () => this.api.put(`suppliers/${this.supplier.uuid}/products/${this.product.product_uuid}`, body))) {
            this.api.changed('suppliers', 'products');
            this.args.close(true);
        }
    };
}
