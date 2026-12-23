import PkComponent, { tracked } from '../../utils/pk-component';
import { differenceInCalendarDays } from 'date-fns';

const LARGEST = 20 * 1024 * 1024;

/** Contracts, certificates and price lists of a supplier, with when they run out. */
export default class SupplierTabDocumentsComponent extends PkComponent {
    @tracked body = null;
    @tracked isOver = false;

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['suppliers'], this.load);
    }

    get record() {
        return this.args.doc.record;
    }

    load = () => this.read('body', () => this.api.get(`suppliers/${this.record.uuid}/documents`));

    get kinds() {
        return [
            { id: 'contract', label: this.intl.t('pallet.ui.suppliers.contract') },
            { id: 'certificate', label: this.intl.t('pallet.ui.suppliers.certificate') },
            { id: 'price_list', label: this.intl.t('pallet.ui.suppliers.price-list') },
            { id: 'invoice', label: this.intl.t('pallet.ui.suppliers.invoice') },
            { id: 'photo', label: this.intl.t('pallet.ui.suppliers.photo') },
            { id: 'file', label: this.intl.t('pallet.ui.suppliers.file') },
        ];
    }

    get files() {
        return (this.body?.files ?? []).map((file) => {
            const left = file.expires_at ? differenceInCalendarDays(new Date(`${file.expires_at}T00:00:00`), new Date()) : null;
            return {
                ...file,
                icon: file.type?.startsWith('image/') ? 'image' : 'clipboard',
                sizeText: sizeOf(file.size),
                endTone: left === null ? '' : left < 0 ? 'pk-t-crit' : left <= 30 ? 'pk-t-warn' : '',
                endNote: left === null ? null : left < 0 ? this.intl.t('pallet.ui.suppliers.expired') : this.intl.t('pallet.ui.suppliers.days-days-left', { days: left }),
            };
        });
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
                    await this.api.attach(file, { subject: { uuid: this.record.uuid, type: 'pallet:supplier' }, type: 'pallet_supplier', path: 'pallet-suppliers' });
                }
            });
            this.api.changed('suppliers');
        }
        if (large.length) {
            this.error = this.intl.t('pallet.ui.suppliers.name-is-larger-than-20-mb', { name: large.map((file) => file.name).join(', ') });
        }
    };

    change = async (file, change) => {
        if (await this.act('file', () => this.api.put(`suppliers/${this.record.uuid}/documents/${file.uuid}`, change))) {
            this.load();
        }
    };

    call = (file, event) => this.change(file, { kind: event.target.value });
    setEnd = (file, event) => this.change(file, { expires_at: event.target.value || null });
    view = (file) => window.open(file.url, '_blank', 'noopener');

    remove = async (file) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.suppliers.delete-name', { name: file.name }),
            body: this.intl.t('pallet.ui.suppliers.it-is-taken-off-this-supplier'),
            accept: this.intl.t('pallet.ui.suppliers.delete'),
            danger: true,
        });
        if (isSure && (await this.act('file', () => this.api.delete(`suppliers/${this.record.uuid}/documents/${file.uuid}`)))) {
            this.api.changed('suppliers');
        }
    };
}

/** 84 KB, 2.1 MB */
function sizeOf(bytes) {
    return !bytes ? '—' : bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}
