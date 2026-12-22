import PkComponent, { tracked } from '../../utils/pk-component';

const EMPTY = { name: '', kind: 'network', host: '', port: 9100, dpmm: 8, width: 100, height: 50, warehouse_uuid: '', default_for: [] };
const DPI = { 6: 152, 8: 203, 12: 300, 24: 600 };

/** The organization's label printers: add, change, remove, and send a test label. Closes with nothing. */
export default class WarehousePrintersComponent extends PkComponent {
    @tracked list = null;
    /** The printer being written, or null while the list shows. */
    @tracked draft = null;
    @tracked tested = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    load() {
        return this.read('list', () => this.api.get('printers'));
    }

    get refusal() {
        return this.list?.refusal ?? null;
    }

    get kinds() {
        return [
            { id: 'product', name: this.intl.t('pallet.ui.printers.product-labels') },
            { id: 'location', name: this.intl.t('pallet.ui.printers.location-labels') },
            { id: 'lot', name: this.intl.t('pallet.ui.printers.lot-labels') },
        ];
    }

    get rows() {
        const names = Object.fromEntries(this.kinds.map((kind) => [kind.id, kind.name]));
        return (this.list?.printers ?? []).map((printer) => ({
            ...printer,
            isNetwork: printer.kind === 'network',
            address: printer.kind === 'network' ? `${printer.host}:${printer.port}` : this.intl.t('pallet.ui.printers.print-dialog-2'),
            paper: this.intl.t('pallet.ui.printers.width-height-mm-dpi-dpi', { width: printer.width, height: printer.height, dpi: DPI[printer.dpmm] ?? 203 }),
            place: printer.warehouse ?? this.intl.t('pallet.ui.printers.any-warehouse'),
            defaults: printer.default_for.map((kind) => names[kind]).join(', ') || '—',
        }));
    }

    get dots() {
        return (this.list?.dots ?? [6, 8, 12, 24]).map((id) => ({ id, name: this.intl.t('pallet.ui.printers.dots-dots-per-mm-dpi-dpi', { dots: id, dpi: DPI[id] }) }));
    }

    get isNetwork() {
        return this.draft?.kind === 'network';
    }

    get title() {
        return this.draft
            ? this.draft.id
                ? this.intl.t('pallet.ui.printers.change-name', { name: this.draft.was })
                : this.intl.t('pallet.ui.printers.add-a-printer')
            : this.intl.t('pallet.ui.printers.label-printers');
    }

    add = () => {
        this.error = null;
        this.tested = null;
        this.draft = { ...EMPTY, port: this.list?.port ?? 9100 };
    };

    edit = (printer) => {
        this.error = null;
        this.tested = null;
        this.draft = {
            ...EMPTY,
            ...printer,
            was: printer.name,
            port: printer.port ?? this.list?.port ?? 9100,
            host: printer.host ?? '',
            warehouse_uuid: printer.warehouse_uuid ?? '',
            default_for: [...printer.default_for],
        };
    };

    back = () => {
        this.error = null;
        this.draft = null;
    };

    isDefault = (kind) => this.draft.default_for.includes(kind);

    flip = (kind, event) => {
        const others = this.draft.default_for.filter((one) => one !== kind);
        this.put('draft', 'default_for', event.target.checked ? [...others, kind] : others);
    };

    save = async (event) => {
        event.preventDefault();
        const { id, ...printer } = this.draft;
        const body = await this.act('save', () => (id ? this.api.put(`printers/${id}`, { printer }) : this.api.post('printers', { printer })));
        if (body) {
            this.list = { ...this.list, printers: body.printers };
            this.draft = null;
            this.flow.toast({ text: this.intl.t('pallet.ui.printers.name-saved', { name: body.printer.name }) });
        }
    };

    remove = async (printer) => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.printers.remove-name', { name: printer.name }),
            body: this.intl.t('pallet.ui.printers.it-leaves-the-list-for-everybody'),
            accept: this.intl.t('pallet.ui.printers.remove-printer'),
            danger: true,
            icon: 'trash',
        });
        if (!isSure) {
            return;
        }
        const body = await this.act('remove', () => this.api.delete(`printers/${printer.id}`));
        if (body) {
            this.list = { ...this.list, printers: body.printers };
        }
    };

    test = async (printer) => {
        this.tested = null;
        const done = await this.act(`test-${printer.id}`, () => this.api.post(`printers/${printer.id}/test`));
        if (done) {
            this.tested = done;
        }
    };
}
