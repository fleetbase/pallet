import PkComponent, { tracked } from '../../utils/pk-component';

const LARGEST = 20 * 1024 * 1024;
const ACCEPTS = '.pdf,.csv,.xls,.xlsx,.ods,image/*';

/** The files of an order: its own PDF, what the supplier sent, and the photos its receipts took. */
export default class PurchaseOrderTabAttachmentsComponent extends PkComponent {
    @tracked body = null;
    @tracked isOver = false;
    accepts = ACCEPTS;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['purchase-orders'], this.load);
    }

    get order() {
        return this.args.doc.order;
    }

    load = () => {
        this.loadError = null;
        return this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/attachments`));
    };

    get kinds() {
        return [
            { id: 'quote', label: this.intl.t('pallet.ui.purchasing.quote') },
            { id: 'confirmation', label: this.intl.t('pallet.ui.purchasing.confirmation') },
            { id: 'delivery_note', label: this.intl.t('pallet.ui.purchasing.delivery-note') },
            { id: 'invoice', label: this.intl.t('pallet.ui.purchasing.invoice') },
            { id: 'photo', label: this.intl.t('pallet.ui.purchasing.photo') },
            { id: 'file', label: this.intl.t('pallet.ui.purchasing.file') },
        ];
    }

    get files() {
        return (this.body?.files ?? []).map((file) => ({
            ...file,
            kindName: this.kinds.find((kind) => kind.id === file.kind)?.label ?? this.f.label(file.kind),
            tone: file.kind === 'confirmation' ? 'pk-sky' : 'pk-neu',
            icon: file.kind === 'photo' || file.type?.startsWith('image/') ? 'image' : file.kind === 'confirmation' ? 'mail' : 'clipboard',
            fromName: file.from === 'supplier' ? this.intl.t('pallet.ui.purchasing.supplier') : (file.from ?? '—'),
            sizeText: size(file.size),
        }));
    }

    get count() {
        return this.files.length + (this.body?.document ? 1 : 0);
    }

    over = (event) => {
        event.preventDefault();
        this.isOver = true;
    };

    out = () => {
        this.isOver = false;
    };

    drop = (event) => {
        event.preventDefault();
        this.isOver = false;
        this.add([...event.dataTransfer.files]);
    };

    choose = (event) => {
        this.add([...event.target.files]);
        event.target.value = '';
    };

    add = async (files) => {
        const large = files.filter((file) => file.size > LARGEST);
        const fits = files.filter((file) => file.size <= LARGEST);
        if (fits.length) {
            await this.act('add', async () => {
                for (const file of fits) {
                    await this.api.attach(file, { subject: { uuid: this.order.uuid, type: 'pallet:purchase-order' }, type: 'pallet_purchase_order', path: 'pallet-purchase-orders' });
                }
            });
            this.api.changed('purchase-orders');
        }
        if (large.length) {
            this.error = this.intl.t('pallet.ui.purchasing.name-is-larger-than-20-mb', { name: large.map((file) => file.name).join(', ') });
        }
    };

    change = async (file, change) => {
        if (await this.act('file', () => this.api.put(`purchase-orders/${this.order.uuid}/attachments/${file.uuid}`, change))) {
            this.load();
        }
    };

    flip = (file) => this.change(file, { goes_out: !file.goes_out });
    call = (file, kind) => this.change(file, { kind });
    view = (file) => window.open(file.url, '_blank', 'noopener');

    remove = async (file) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.purchasing.delete-name', { name: file.name }),
            body: this.intl.t('pallet.ui.purchasing.it-is-taken-off-this-order'),
            accept: this.intl.t('pallet.ui.purchasing.delete'),
            danger: true,
        });
        if (isSure && (await this.act('file', () => this.api.delete(`purchase-orders/${this.order.uuid}/attachments/${file.uuid}`)))) {
            this.api.changed('purchase-orders');
        }
    };
}

/** 84 KB, 2.1 MB */
function size(bytes) {
    return !bytes ? '—' : bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}
