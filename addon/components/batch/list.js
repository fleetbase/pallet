import PkListBase from '../../utils/pk-list';
import LotWords from '../../utils/lot-words';

/** Every lot: what is left of it, when it expires, and whether it may be picked. */
export default class BatchListComponent extends PkListBase {
    key = 'lots';
    endpoint = 'lots';
    topics = ['lots', 'stock'];
    words = new LotWords(this.intl);

    async loadCounts() {
        this.read('counts', async () => {
            const [lots, quality] = await Promise.all([this.api.get('lots/counts'), this.api.get('lots/quality/counts')]);
            return { views: lots.views, queue: quality.views.queue };
        });
    }

    get tabs() {
        const { views = {} } = this.counts;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.lots.all'), count: views.all },
            { id: 'released', label: this.intl.t('pallet.ui.lots.released'), count: views.released },
            { id: 'held', label: this.intl.t('pallet.ui.lots.held-2'), count: views.held },
            { id: 'expiring', label: this.intl.t('pallet.ui.lots.expiring-in-30-days'), count: views.expiring },
            { id: 'expired', label: this.intl.t('pallet.ui.lots.expired'), count: views.expired },
        ];
    }

    get fields() {
        return [
            {
                key: 'product',
                label: this.intl.t('pallet.ui.lots.product'),
                type: 'pick',
                endpoint: 'products',
                ops: [{ id: 'is', label: this.intl.t('pallet.ui.lots.is') }],
                params: (op, value) => ({ product: value }),
            },
        ];
    }

    get columns() {
        const { f } = this;
        return [
            { id: 'number', label: this.intl.t('pallet.ui.lots.lot'), sort: 'number', cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'product', label: this.intl.t('pallet.ui.lots.product'), cell: (row) => ({ text: f.text(row.product?.name), icon: 'box', photo: row.product?.photo }) },
            { id: 'sku', label: this.intl.t('pallet.ui.lots.sku'), cell: (row) => ({ text: f.text(row.product?.sku), mono: true }) },
            {
                id: 'on_hand',
                label: this.intl.t('pallet.ui.lots.on-hand'),
                align: 'r',
                sort: 'on_hand',
                cell: (row) => ({ text: f.num(row.on_hand), strong: row.on_hand > 0, muted: !row.on_hand }),
            },
            { id: 'made', label: this.intl.t('pallet.ui.lots.made'), sort: 'made', cell: (row) => ({ text: f.fullDate(row.made), muted: !row.made }) },
            { id: 'expires', label: this.intl.t('pallet.ui.lots.expires'), sort: 'expiry', cell: (row) => ({ text: f.fullDate(row.expires), muted: !row.expires }) },
            { id: 'shelf', label: this.intl.t('pallet.ui.lots.shelf-life'), cell: (row) => this.words.shelf(row.shelf) },
            { id: 'status', label: this.intl.t('pallet.ui.lots.status'), cell: (row) => this.words.state(row.status) },
            { id: 'supplier_lot', label: this.intl.t('pallet.ui.lots.supplier-lot'), hidden: true, cell: (row) => ({ text: f.text(row.supplier_lot), mono: true }) },
            { id: 'created_at', label: this.intl.t('pallet.ui.lots.recorded'), sort: 'created_at', hidden: true, cell: (row) => ({ text: f.date(row.created_at) }) },
        ];
    }

    show = (row, show = '') => {
        this.args.controller.show = show;
        this.args.controller.open = row.public_id;
    };

    open = (row) => this.show(row);

    trace = (row) => this.show(row, 'trace');

    expiry = (row) => this.show({ public_id: row.product?.public_id }, 'expiry');

    openQuality = () => this.openRoute('inventory.quality');

    copy = async (row) => {
        await navigator.clipboard.writeText(row.number);
        this.flow.toast({ text: this.intl.t('pallet.ui.lots.number-copied', { number: row.number }) });
    };

    export = () => this.act('export', () => this.api.download('lots/export', this.scope, { fileName: 'lots.csv' }));
}
