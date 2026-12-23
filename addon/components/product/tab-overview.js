import PkComponent, { tracked } from '../../utils/pk-component';

const IMAGE = /^image\//;

/** The facts of a product, each card with its own way in to edit them. */
export default class ProductTabOverviewComponent extends PkComponent {
    @tracked history = 'cost';
    @tracked isOver = false;

    get doc() {
        return this.args.doc;
    }

    get product() {
        return this.doc.record;
    }

    /* ── Media ──────────────────────────────────────────────────────────── */

    get files() {
        const { photo_uuid: photo, files = [] } = this.product;
        return [...files]
            .map((file) => ({ ...file, isImage: IMAGE.test(file.content_type ?? ''), isPrimary: file.uuid === photo, name: file.original_filename }))
            .sort((one, other) => Number(other.isPrimary) - Number(one.isPrimary));
    }

    get primary() {
        return this.files.find((file) => file.isPrimary);
    }

    get others() {
        return this.files.filter((file) => !file.isPrimary);
    }

    browse = (event) => this.upload([...event.target.files]);

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    leave = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.upload([...event.dataTransfer.files]);
    };

    upload = async (files) => {
        if (!files.length) {
            return;
        }

        const tooBig = files.find((file) => file.size > 10 * 1024 * 1024);
        if (tooBig) {
            this.error = this.intl.t('pallet.ui.product.name-is-over-10-mb', { name: tooBig.name });
            return;
        }

        await this.act('upload', async () => {
            for (const file of files) {
                const stored = await this.api.attach(file, {
                    subject: { uuid: this.product.uuid, type: 'pallet:product' },
                    type: 'pallet_product',
                    path: `pallet-products/${this.product.public_id}`,
                });
                if (!this.product.photo_uuid && IMAGE.test(file.type)) {
                    await this.api.put(`products/${this.product.uuid}`, { product: { photo_uuid: stored.uuid } });
                }
            }
        });
        this.api.changed('products');
    };

    makePrimary = (file) => this.save({ photo_uuid: file.uuid });

    /** Takes a file off the product for good. When it was the primary image, the next image takes its place. */
    removeFile = async (file) => {
        const agreed = await this.flow.confirm({
            title: this.intl.t('pallet.ui.product.remove-name-2', { name: file.name }),
            body: this.intl.t('pallet.ui.product.the-file-is-deleted-from-this'),
            accept: this.intl.t('pallet.ui.product.remove'),
            danger: true,
            icon: 'trash',
        });
        if (!agreed) {
            return;
        }
        const next = file.isPrimary ? this.others.find((one) => one.isImage) : null;
        const done = await this.act('remove', async () => {
            await this.api.put(`products/${this.product.uuid}/files`, { remove: [file.uuid] });
            if (next) {
                await this.api.put(`products/${this.product.uuid}`, { product: { photo_uuid: next.uuid } });
            }
            return true;
        });
        if (done) {
            this.api.changed('products');
            this.flow.toast({ text: this.intl.t('pallet.ui.product.removed-name', { name: file.name }) });
        }
    };

    save = async (product) => {
        if (await this.act('save', () => this.api.put(`products/${this.product.uuid}`, { product }))) {
            this.api.changed('products');
        }
    };

    /* ── Pricing ────────────────────────────────────────────────────────── */

    get prices() {
        const { product, doc } = this;
        const { currency } = product;
        const price = Number(product.unit_price) || 0;
        const sale = Number(product.sale_price) || 0;
        const cost = Number(product.unit_cost) || 0;
        const average = doc.insight.cost_history[0]?.moving_avg;
        return [
            {
                label: this.intl.t('pallet.ui.product.unit-price'),
                value: price ? this.f.money(price, currency) : this.intl.t('pallet.ui.product.not-set'),
                tone: price ? '' : 'pk-t-crit',
                note: price
                    ? cost
                        ? this.intl.t('pallet.ui.product.margin-margin', { margin: Math.round(((price - cost) / price) * 100) })
                        : this.intl.t('pallet.ui.product.no-cost-to-compare')
                    : this.intl.t('pallet.ui.product.cant-be-valued-or-quoted'),
            },
            {
                label: this.intl.t('pallet.ui.product.sale-price'),
                value: sale ? this.f.money(sale, currency) : '—',
                note: sale ? this.intl.t('pallet.ui.product.on-sale') : this.intl.t('pallet.ui.product.not-on-sale'),
            },
            {
                label: this.intl.t('pallet.ui.product.unit-cost'),
                value: cost ? this.f.money(cost, currency) : '—',
                note: average ? this.intl.t('pallet.ui.product.average-cost', { cost: this.f.money(average, currency) }) : this.intl.t('pallet.ui.product.no-receipt-carried-a-cost'),
            },
            {
                label: this.intl.t('pallet.ui.product.declared-value'),
                value: Number(product.declared_value) ? this.f.money(product.declared_value, currency) : '—',
                note: this.intl.t('pallet.ui.product.customs-and-insurance'),
            },
        ];
    }

    get companyCurrency() {
        return this.currentUser.company?.currency;
    }

    get isOddCurrency() {
        return Boolean(this.companyCurrency && this.product.currency && this.companyCurrency !== this.product.currency);
    }

    get priceChanges() {
        return (this.priceLog?.events ?? [])
            .filter((event) => event.kind === 'change')
            .flatMap((event) => (event.changes ?? []).filter((change) => ['unit_price', 'sale_price'].includes(change.field)).map((change) => ({ ...change, at: event.at, by: event.by })));
    }

    @tracked priceLog = null;

    showHistory = (kind) => {
        this.history = kind;
        if (kind === 'price' && !this.priceLog) {
            this.read('priceLog', () => this.api.get(`products/${this.doc.id}/activity`, { kind: 'change' }));
        }
    };

    /* ── Identification ─────────────────────────────────────────────────── */

    get size() {
        const { length, width, height, dimensions_unit: unit } = this.product;
        return [length, width, height].some(Boolean) ? `${[length, width, height].map((side) => this.f.num(side, '—')).join(' × ')} ${unit ?? 'cm'}` : null;
    }

    get weight() {
        return this.product.weight ? `${this.f.num(this.product.weight)} ${this.product.weight_unit ?? 'kg'}` : null;
    }

    generateBarcode = async () => {
        const codes = await this.act('barcode', () => this.api.get('products/next-codes', { count: 1 }));
        if (codes) {
            await this.save({ barcode: codes.barcodes[0] });
        }
    };

    /* ── Side cards ─────────────────────────────────────────────────────── */

    get warehouses() {
        const held = new Map();
        this.doc.stock.settings.forEach((row) => held.set(row.warehouse_uuid, { name: row.name, onHand: 0, available: 0, unbinned: 0, places: new Set() }));
        this.doc.stock.rows.forEach((row) => {
            const at = held.get(row.warehouse?.uuid) ?? { name: row.warehouse?.name, onHand: 0, available: 0, unbinned: 0, places: new Set() };
            at.onHand += row.on_hand;
            at.available += row.available;
            if (row.location) {
                at.places.add(row.location.name);
            } else {
                at.unbinned += row.on_hand;
            }
            held.set(row.warehouse?.uuid, at);
        });
        return [...held.values()].map((at) => ({ ...at, place: at.places.size > 1 ? this.intl.t('pallet.ui.product.count-locations', { count: at.places.size }) : [...at.places][0] }));
    }

    get tracking() {
        const { product } = this;
        const lots = this.doc.stock.rows.filter((row) => row.lot && row.on_hand > 0).reduce((sum, row) => sum + row.on_hand, 0);
        return [
            {
                flag: 'is_lot_tracked',
                label: this.intl.t('pallet.ui.product.lots'),
                note:
                    !product.is_lot_tracked && lots
                        ? this.intl.t('pallet.ui.product.count-units-already-carry-a-lot', { count: this.f.num(lots) })
                        : this.intl.t('pallet.ui.product.each-receipt-names-its-lot'),
                isOff: !product.is_lot_tracked && lots > 0,
            },
            { flag: 'is_serialized', label: this.intl.t('pallet.ui.product.serial-numbers'), note: this.intl.t('pallet.ui.product.every-unit-has-its-own') },
            {
                flag: 'is_perishable',
                label: this.intl.t('pallet.ui.product.perishable'),
                note:
                    product.is_perishable && product.shelf_life_days
                        ? this.intl.t('pallet.ui.product.days-days-shelf-life', { days: product.shelf_life_days })
                        : this.intl.t('pallet.ui.product.expiry-dates-picked-first-to-expire'),
            },
            { flag: 'requires_quality_check', label: this.intl.t('pallet.ui.product.quality-check'), note: this.intl.t('pallet.ui.product.held-on-receipt-until-checked') },
            { flag: 'is_kit', label: this.intl.t('pallet.ui.product.kit'), note: this.intl.t('pallet.ui.product.made-of-other-products'), isLocked: true },
        ].map((row) => ({ ...row, isOn: Boolean(product[row.flag]) }));
    }

    toggleTracking = (row) => {
        if (row.isLocked) {
            if (row.isOn) {
                this.doc.goTab('kit');
            } else {
                this.doc.convert();
            }
            return;
        }
        this.flow.dialog('product/tracking', { product: this.product, flag: row.flag, label: row.label, value: !row.isOn }, { width: 740, label: row.label });
    };

    get recent() {
        return this.doc.insight.recent;
    }
}
