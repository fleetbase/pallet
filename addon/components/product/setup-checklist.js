import PkComponent from '../../utils/pk-component';

/** What a product made by hand still misses, each with its way in. Gone once it is complete or put away. */
export default class ProductSetupChecklistComponent extends PkComponent {
    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    get isOpen() {
        return Boolean(this.product?.meta?.setup?.open) && this.doc.stock && this.needed.some((row) => !row.isDone);
    }

    get rows() {
        const { product, doc } = this;
        const prices = [product.unit_price, product.unit_cost].map((price) => (Number(price) > 0 ? this.f.money(price, product.currency) : null));
        const stock = doc.insight.movements_30d || doc.stock.rows.length;
        const isPrinted = Boolean(product.meta.setup.printed) || doc.stock.rows.some((row) => row.printed_at);
        return [
            {
                id: 'codes',
                title: this.intl.t('pallet.ui.productedit.name-sku-and-barcode'),
                note: [product.sku, product.barcode ?? this.intl.t('pallet.ui.productedit.no-barcode')].filter(Boolean).join(' · '),
                isDone: Boolean(product.sku && product.barcode),
                label: this.intl.t('pallet.ui.productedit.add'),
                run: () => doc.edit('identification'),
            },
            {
                id: 'price',
                title: this.intl.t('pallet.ui.productedit.price-cost-and-supplier'),
                note: [
                    prices[0] ?? this.intl.t('pallet.ui.productedit.no-price'),
                    prices[1] ?? this.intl.t('pallet.ui.productedit.no-cost'),
                    product.supplier?.name ?? this.intl.t('pallet.ui.productedit.no-supplier'),
                ].join(' · '),
                isDone: Boolean(prices[0] && prices[1] && product.supplier),
                label: this.intl.t('pallet.ui.productedit.set'),
                run: () => doc.edit('pricing'),
            },
            {
                id: 'photo',
                title: this.intl.t('pallet.ui.productedit.add-a-photo'),
                note: this.intl.t('pallet.ui.productedit.prints-on-labels-and-pick-lists'),
                isDone: Boolean(product.photo_uuid),
                label: this.intl.t('pallet.ui.productedit.upload'),
                run: () => doc.edit('media'),
            },
            {
                id: 'reorder',
                title: this.intl.t('pallet.ui.productedit.set-a-reorder-point'),
                note: this.intl.t('pallet.ui.productedit.so-low-stock-can-warn-you'),
                isDone: product.reorder_point !== null,
                label: this.intl.t('pallet.ui.productedit.set'),
                run: () => doc.edit('reorder'),
            },
            {
                id: 'stock',
                title: this.intl.t('pallet.ui.productedit.receive-opening-stock'),
                note: this.intl.t('pallet.ui.productedit.on-a-purchase-order-or-as'),
                isDone: stock > 0,
                label: this.intl.t('pallet.ui.productedit.receive'),
                run: this.receive,
            },
            {
                id: 'labels',
                title: this.intl.t('pallet.ui.productedit.print-shelf-labels'),
                note: this.intl.t('pallet.ui.productedit.once-stock-has-a-location'),
                isDone: isPrinted,
                label: this.intl.t('pallet.ui.productedit.print'),
                run: doc.printLabel,
            },
            ...this.extensions.collect('product', 'setup', product, this.extensions.t, doc),
        ];
    }

    get needed() {
        return this.rows.filter((row) => !row.isOptional);
    }

    get done() {
        return this.rows.filter((row) => row.isDone).length;
    }

    receive = () =>
        this.flow.sheet(
            'product/adjust',
            { product: this.product, preset: { type: 'add', reason: this.intl.t('pallet.ui.productedit.opening-balance') } },
            { width: 640, label: this.intl.t('pallet.ui.productedit.adjust-stock') }
        );

    dismiss = async () => {
        const { meta, uuid } = this.product;
        if (await this.act('dismiss', () => this.api.put(`products/${uuid}`, { product: { meta: { ...meta, setup: { ...meta.setup, open: false } } } }))) {
            this.api.changed('products');
        }
    };
}
