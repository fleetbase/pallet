import PkComponent, { tracked } from '../../utils/pk-component';
import { managePrinters } from '../../utils/pk-open';

/**
 * Where labels go, inside a label flow: this computer's print dialog, or one of the organization's printers. A network
 * label printer gets the labels as ZPL from the server; "Download ZPL" gives the same text for any ZPL printer.
 *
 * - `@kind` product, location or lot; `@warehouse` the uuid of the one the labels are for, when there is one
 * - `@size` `{ width, height }` in millimetres, `@labels` a function that gives `[{ …, copies }]`, `@count` how many
 * - `@disabled` while there is nothing to print; `@onSent(result, printer)` once a printer took the job
 */
export default class WarehousePrintToComponent extends PkComponent {
    @tracked list = null;
    /** null until somebody chooses; an empty id is the print dialog. */
    @tracked picked = null;
    @tracked sent = null;

    constructor() {
        super(...arguments);
        this.load();
    }

    load() {
        return this.read('list', () => this.api.get('printers'));
    }

    get printers() {
        return (this.list?.printers ?? []).map((printer) => ({
            ...printer,
            label: printer.kind === 'network' ? `${printer.name} · ${printer.host}:${printer.port}` : `${printer.name} · ${this.intl.t('pallet.ui.printers.print-dialog')}`,
        }));
    }

    /** The default for these labels: the warehouse's own first, else the organization's. */
    get preferred() {
        const { kind, warehouse } = this.args;
        const mine = this.printers.filter((printer) => printer.default_for.includes(kind));
        const one = mine.find((printer) => warehouse && printer.warehouse_uuid === warehouse) ?? mine.find((printer) => !printer.warehouse_uuid) ?? (warehouse ? null : mine[0]);
        return one?.id ?? '';
    }

    get chosen() {
        return this.picked ?? this.preferred;
    }

    get printer() {
        return this.printers.find((printer) => printer.id === this.chosen) ?? null;
    }

    get isNetwork() {
        return this.printer?.kind === 'network';
    }

    get hint() {
        const { printer } = this;
        if (!printer) {
            return this.intl.t('pallet.ui.printers.print-opens-this-computers-print-dialog');
        }
        return printer.kind === 'network'
            ? this.intl.t('pallet.ui.printers.the-server-sends-the-labels-to', { address: `${printer.host}:${printer.port}` })
            : this.intl.t('pallet.ui.printers.print-opens-this-computers-print-dialog-2', { name: printer.name });
    }

    choose = (event) => {
        this.picked = event.target.value;
        this.error = null;
        this.sent = null;
    };

    get payload() {
        const { kind, size, labels } = this.args;
        return { kind, size, labels: typeof labels === 'function' ? labels() : labels };
    }

    send = async () => {
        const { printer } = this;
        this.sent = null;
        const done = await this.act('send', () => this.api.post(`printers/${printer.id}/print`, this.payload));
        if (done) {
            this.sent = done;
            this.args.onSent?.(done, printer);
        }
    };

    /** The same labels as text, in the dots of the chosen printer (203 dpi without one). */
    download = async () => {
        const body = await this.act('zpl', () => this.api.post('printers/zpl', { ...this.payload, printer: this.isNetwork ? this.chosen : null }));
        if (body) {
            const link = Object.assign(document.createElement('a'), {
                href: URL.createObjectURL(new Blob([body.zpl], { type: 'text/plain' })),
                download: `${this.args.fileName ?? `${this.args.kind}-labels`}.zpl`,
            });
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        }
    };

    manage = () => managePrinters(this.flow, {}, { onClose: () => !this.isDestroying && this.load() });
}
