import { htmlSafe } from '@ember/template';
import { taskbarState } from '@fleetbase/ember-ui/utils/taskbar';
import PkComponent, { tracked } from '../../utils/pk-component';
import { barcodeBars, labelSvg, labelTemplates, printLabels } from '../../utils/product-labels';

const MOST = 2000;

/** Prints labels for one product or many, drawn to size, from the browser's print dialog. */
export default class ProductLabelsComponent extends PkComponent {
    @tracked lines = null;
    @tracked template = null;
    @tracked how = 'row';
    @tracked counts = {};
    @tracked show = { name: true, sku: true, barcode: true, lot: true, expires: false, price: false, location: false };
    @tracked at = 0;
    @tracked codes = {};

    templates = labelTemplates.call(this);

    constructor() {
        super(...arguments);
        this.load();
    }

    get products() {
        return this.args.args.products ?? [];
    }

    get isMany() {
        return this.products.length > 1;
    }

    get first() {
        return this.products[0];
    }

    get sub() {
        const labels = this.intl.t('pallet.ui.productflows.count-labels', { count: this.total });
        return this.isMany ? this.intl.t('pallet.ui.productflows.count-products-labels', { count: this.products.length, labels }) : `${this.first?.name} · ${labels}`;
    }

    /** Every stock row of every product; one without stock still gets a line, for a label of the product itself. */
    async load() {
        const sizes = new Set(this.products.map((product) => product.label_template).filter(Boolean));
        const settings = sizes.size === 1 ? null : await this.api.get('settings').catch(() => null);
        this.template = (sizes.size === 1 ? [...sizes][0] : null) ?? (settings?.settings ?? settings)?.labels?.product_label ?? '100x50';
        await this.read('lines', async () => {
            const lines = [];
            for (let index = 0; index < this.products.length; index += 6) {
                const part = this.products.slice(index, index + 6);
                const stocks = await Promise.all(part.map((product) => this.api.get(`products/${product.uuid}/stock`)));
                part.forEach((product, place) => {
                    const held = stocks[place].rows.filter((row) => row.on_hand > 0);
                    lines.push(...(held.length ? held : [null]).map((row) => ({ key: row?.uuid ?? product.uuid, product, row, units: row?.on_hand ?? 0, lot: row?.lot ?? null })));
                });
            }
            return lines;
        });
    }

    get size() {
        return this.templates.find((size) => size.id === this.template) ?? this.templates[0];
    }

    /* ── How many ───────────────────────────────────────────────────────── */

    countIn(line, how) {
        if (how === 'unit') {
            return line.row ? line.units : 1;
        }
        if (how === 'lot') {
            return line.lot ? Number(this.lines.find((other) => other.product === line.product && other.lot === line.lot) === line) : 0;
        }
        return 1;
    }

    get ways() {
        const total = (how) => this.f.num((this.lines ?? []).reduce((sum, line) => sum + this.countIn(line, how), 0));
        return [
            { id: 'unit', name: this.intl.t('pallet.ui.productflows.one-per-unit-on-hand'), count: total('unit') },
            { id: 'row', name: this.intl.t('pallet.ui.productflows.one-per-stock-row'), count: total('row') },
            { id: 'lot', name: this.intl.t('pallet.ui.productflows.one-per-lot'), count: total('lot') },
            { id: 'set', name: this.intl.t('pallet.ui.productflows.set-per-row'), count: null },
        ];
    }

    get rows() {
        return (this.lines ?? []).map((line) => ({
            ...line,
            place: line.row
                ? `${line.row.warehouse?.name} · ${line.row.location?.name ?? this.intl.t('pallet.ui.productflows.unbinned')}`
                : this.intl.t('pallet.ui.productflows.the-product-itself-no-stock'),
            count: this.how === 'set' ? (this.counts[line.key] ?? this.countIn(line, 'row')) : this.countIn(line, this.how),
        }));
    }

    get total() {
        return this.rows.reduce((sum, row) => sum + row.count, 0);
    }

    get isTooMany() {
        return this.total > MOST;
    }

    most = MOST;

    /** Typing a number means it is set per row from then on. */
    setCount = (row, event) => {
        if (this.how !== 'set') {
            this.counts = Object.fromEntries(this.rows.map((one) => [one.key, one.count]));
            this.how = 'set';
        }
        this.counts = { ...this.counts, [row.key]: Math.max(0, parseInt(event.target.value, 10) || 0) };
        this.at = 0;
    };

    setHow = (how) => {
        this.how = how;
        this.at = 0;
    };

    /* ── On the label ───────────────────────────────────────────────────── */

    get parts() {
        return [
            { id: 'name', name: this.intl.t('pallet.ui.productflows.name') },
            { id: 'sku', name: this.intl.t('pallet.ui.productflows.sku') },
            { id: 'barcode', name: this.intl.t('pallet.ui.productflows.barcode') },
            { id: 'lot', name: this.intl.t('pallet.ui.productflows.lot') },
            { id: 'expires', name: this.intl.t('pallet.ui.productflows.expiry') },
            { id: 'price', name: this.intl.t('pallet.ui.productflows.price') },
            { id: 'location', name: this.intl.t('pallet.ui.productflows.location') },
        ].map((part) => ({ ...part, isOn: this.show[part.id] }));
    }

    setPart = (id, event) => {
        this.show = { ...this.show, [id]: event.target.checked };
    };

    barcodeOf(line) {
        const variant = line.row?.variant;
        return this.codes[line.product.uuid] ?? (variant ? (variant.barcode ?? variant.sku) : null) ?? (line.product.barcode || line.product.sku);
    }

    /** What one label says, for the drawing and for a label printer alike. */
    fields(line) {
        const { show } = this;
        const { product, row } = line;
        return {
            name: show.name ? [product.name, row?.variant?.name].filter(Boolean).join(' · ') : null,
            sku: show.sku ? (row?.variant?.sku ?? product.sku) : null,
            barcode: show.barcode ? this.barcodeOf(line) : null,
            lot: show.lot ? line.lot : null,
            expires: show.expires && row?.expires_at ? this.f.fullDate(row.expires_at) : null,
            price: show.price && Number(product.unit_price) > 0 ? this.f.money(product.unit_price, product.currency) : null,
            location: show.location ? row?.location?.name : null,
        };
    }

    draw(line) {
        return labelSvg(this.size, this.fields(line));
    }

    /** The labels as a label printer takes them: the same lines and code, with how many of each. */
    zpl = () => this.printed.map((line) => ({ ...this.fields(line), copies: line.count }));

    get fileName() {
        return this.isMany ? 'product-labels' : `labels-${this.first.sku ?? this.first.name}`;
    }

    /** Keeps on each product that its labels were printed, and on which rows. */
    async record(printed, size) {
        for (const product of new Set(printed.map((line) => line.product))) {
            const own = printed.filter((line) => line.product === product);
            await this.api.post(`products/${product.uuid}/labels`, {
                count: own.reduce((sum, line) => sum + line.count, 0),
                template: size.id,
                rows: own.filter((line) => line.row).map((line) => line.row.uuid),
            });
        }
    }

    /** A network printer took the job: it is recorded as a print from the dialog is. */
    sentTo = async (sent, printer) => {
        const { printed, total, size, api, flow } = this;
        const done = await this.act('record', () => this.record(printed, size));
        if (done) {
            api.changed('stock', 'products');
            flow.toast({ text: this.intl.t('pallet.ui.productflows.count-labels-sent-to-name-and', { count: total, name: printer.name }) });
            this.args.close(true);
        }
    };

    get printed() {
        return this.rows.filter((row) => row.count > 0);
    }

    get current() {
        return this.printed[Math.min(this.at, this.printed.length - 1)];
    }

    /** Every value in it is escaped by `labelSvg`. */
    get drawing() {
        return this.current ? htmlSafe(this.draw(this.current)) : null;
    }

    get paper() {
        return htmlSafe(`aspect-ratio: ${this.size.width} / ${this.size.height}`);
    }

    get place() {
        return Math.min(this.at, this.printed.length - 1) + 1;
    }

    step = (by) => {
        const { length } = this.printed;
        this.at = (this.place - 1 + by + length) % length;
    };

    get uncoded() {
        return this.products.filter((product) => !product.barcode && !this.codes[product.uuid]);
    }

    get unprintable() {
        return this.show.barcode && this.printed.some((line) => !barcodeBars(this.barcodeOf(line)));
    }

    makeBarcodes = async () => {
        const products = this.uncoded;
        const made = await this.act('barcodes', async () => {
            const { barcodes } = await this.api.get('products/next-codes', { count: products.length });
            const codes = {};
            for (const [index, product] of products.entries()) {
                await this.api.put(`products/${product.uuid}`, { product: { barcode: barcodes[index] } });
                codes[product.uuid] = barcodes[index];
            }
            return codes;
        });
        if (made) {
            this.codes = { ...this.codes, ...made };
            this.api.changed('products');
        }
    };

    print = async () => {
        const { printed, total, size } = this;
        const name = this.isMany ? this.intl.t('pallet.ui.productflows.count-products', { count: this.products.length }) : (this.first.sku ?? this.first.name);
        const title = this.intl.t('pallet.ui.productflows.print-count-labels-name', { count: total, name });
        const job = taskbarState.startJob(`pallet-labels-${Date.now()}`, {
            label: this.intl.t('pallet.ui.productflows.printing'),
            title,
            detail: this.intl.t('pallet.ui.productflows.in-the-browsers-print-dialog'),
            progress: 50,
            status: 'running',
            group: this.intl.t('pallet.ui.productflows.jobs'),
            icon: { letter: 'P', color: 'var(--fb-mod-pallet)' },
        });
        const labels = printed.map((line) => ({ svg: this.draw(line), copies: line.count }));
        const again = () => printLabels(size, labels);
        const { api, flow } = this;
        const done = await this.act('print', async () => {
            await again();
            await this.record(printed, size);
        });
        const actions = [{ label: this.intl.t('pallet.ui.productflows.print-again'), kind: 'ghost', onClick: again }];
        if (done) {
            job.update({ progress: 100, status: 'done', detail: this.intl.t('pallet.ui.productflows.sent-to-the-print-dialog-time', { time: this.f.time(new Date()) }), actions });
            setTimeout(() => job.finish(), 60000);
            api.changed('stock', 'products');
            flow.toast({ text: this.intl.t('pallet.ui.productflows.count-labels-sent-to-print-recorded', { count: total }) });
            this.args.close(true);
        } else {
            job.update({ status: 'failed', detail: this.error, actions });
        }
    };
}
