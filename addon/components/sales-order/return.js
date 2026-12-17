import PkComponent, { tracked } from '../../utils/pk-component';
import ReturnWords from '../../utils/return-words';
import { toField } from '../../utils/local-time';
import { registerDestructor } from '@ember/destroyable';

/** Starts a return on an order that shipped: which units, why, how they come back and what the customer gets. `@args`: `order` { id, number }, or none to choose it. */
export default class SalesOrderReturnComponent extends PkComponent {
    words = new ReturnWords(this.intl);

    @tracked order = this.args.args.order ?? null;
    @tracked sheet = null;
    @tracked lines = [];
    @tracked draft = null;
    @tracked photos = [];

    constructor() {
        super(...arguments);
        registerDestructor(this, () => this.photos.forEach((photo) => URL.revokeObjectURL(photo.url)));
        this.args.guard?.(() => this.units > 0 && this.intl.t('pallet.ui.kit.leave-without-saving'));
        if (this.order) {
            this.load();
        }
    }

    async load() {
        await Promise.resolve();
        const sheet = await this.read('sheet', () => this.api.get(`sales-returns/order/${this.order.id}/form`));
        if (!sheet || this.isDestroying) {
            return;
        }
        this.lines = sheet.lines.map((line) => ({ ...line, quantity: 0, reason: '', condition: 'unopened' }));
        this.draft = {
            method: 'drop_off',
            day: toField(new Date(Date.now() + 86400000), false),
            from: '09:00',
            to: '12:00',
            warehouse: sheet.warehouse,
            settle_as: sheet.settle_as,
            fee_percent: sheet.fee_percent,
            carrier: '',
            tracking_number: '',
            note: '',
            tell: false,
        };
    }

    choose = (order) => {
        this.order = order;
        this.sheet = null;
        this.lines = [];
        this.draft = null;
        if (order) {
            this.load();
        }
    };

    orderName = (order) => order.number;
    orderMeta = (order) => order.customer;

    get window() {
        const { window: time } = this.sheet;
        const date = this.f.date(time.delivered_at);
        return [
            time.delivered_at
                ? time.is_delivered
                    ? this.intl.t('pallet.ui.fulfil.delivered-date-2', { date })
                    : this.intl.t('pallet.ui.fulfil.shipped-date-2', { date })
                : this.intl.t('pallet.ui.fulfil.shipped'),
            this.intl.t('pallet.ui.fulfil.return-window-n-days', { n: time.days }),
            time.until &&
                (time.is_open
                    ? this.intl.t('pallet.ui.fulfil.open-until-date', { date: this.f.date(time.until) })
                    : this.intl.t('pallet.ui.fulfil.closed-since-date', { date: this.f.date(time.until) })),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get isLate() {
        return Boolean(this.sheet) && !this.sheet.window.is_open;
    }

    get refusal() {
        return this.sheet?.refusal ?? (this.isLate ? this.sheet.late_refusal : null);
    }

    get rows() {
        const { f, sheet } = this;
        return this.lines.map((line) => ({
            ...line,
            isOn: line.quantity > 0,
            isOff: line.can < 1,
            isOver: line.quantity > line.can,
            value: line.quantity && line.unit_price !== null ? f.money(line.quantity * line.unit_price, sheet.order.currency) : '—',
        }));
    }

    setLine = (line, data) => {
        this.lines = this.lines.map((one) => (one.key === line.key ? { ...one, ...data } : one));
        this.error = null;
    };

    toggle = (line) => this.setLine(line, { quantity: line.quantity ? 0 : line.can });
    setUnits = (line, event) => this.setLine(line, { quantity: Math.max(0, parseInt(event.target.value, 10) || 0) });
    setField = (line, field, event) => this.setLine(line, { [field]: event.target.value });

    get going() {
        return this.rows.filter((line) => line.isOn);
    }

    get units() {
        return this.lines.reduce((sum, line) => sum + line.quantity, 0);
    }

    get value() {
        return this.lines.reduce((sum, line) => sum + line.quantity * (line.unit_price ?? 0), 0);
    }

    get methods() {
        return ['drop_off', ...(this.sheet.fleetops ? ['fleetops'] : []), 'carrier'].map((id) => ({ id, name: this.words.method(id), isOn: this.draft.method === id }));
    }

    get ways() {
        return ['credit_note', 'refund', 'replace'].map((id) => ({ id, name: this.words.settle(id), isOn: this.draft.settle_as === id }));
    }

    get time() {
        const { day, from, to } = this.draft;
        const at = (clock) => (day && clock ? new Date(`${day}T${clock}`) : null);
        return { start: at(from), end: at(to) };
    }

    get needs() {
        const line = this.going.find((one) => one.isOver);
        const { start, end } = this.draft ? this.time : {};
        return (
            this.refusal ??
            (!this.units ? this.intl.t('pallet.ui.fulfil.say-how-many-units-come-back') : null) ??
            (line ? this.intl.t('pallet.ui.fulfil.name-only-n-can-come-back', { name: line.product.name, n: line.can }) : null) ??
            (this.going.some((one) => !one.reason) ? this.intl.t('pallet.ui.fulfil.say-why-each-line-comes-back') : null) ??
            (this.draft.method === 'fleetops' && (!start || !end || end <= start) ? this.intl.t('pallet.ui.fulfil.give-the-driver-a-window') : null)
        );
    }

    get writes() {
        const { draft, sheet, f } = this;
        const { order } = sheet;
        const who = order.customer ?? this.intl.t('pallet.ui.fulfil.the-customer-2');
        return [
            {
                name: this.intl.t('pallet.ui.fulfil.return'),
                text: this.intl.t('pallet.ui.fulfil.number-n-units-expected-on-order', { number: sheet.number, n: this.units, order: order.number }),
            },
            ...(draft.method === 'fleetops'
                ? [
                      {
                          name: 'Fleet-Ops',
                          text: this.intl.t('pallet.ui.fulfil.pickup-order-from-to-at', {
                              from: who,
                              to: draft.warehouse?.name ?? '—',
                              at: [f.date(draft.day), [draft.from, draft.to].filter(Boolean).join('–')].join(' '),
                          }),
                      },
                  ]
                : []),
            { plain: this.intl.t('pallet.ui.fulfil.no-stock-moves-until-the-return') },
            ...(draft.tell ? [{ name: this.intl.t('pallet.ui.fulfil.email'), text: this.intl.t('pallet.ui.fulfil.the-return-paper-to-to', { to: order.contact?.email }) }] : []),
        ];
    }

    addPhotos = (event) => {
        const files = [...event.target.files];
        event.target.value = '';
        this.photos = [...this.photos, ...files.map((file) => ({ file, name: file.name, url: URL.createObjectURL(file) }))].slice(0, 10);
    };

    dropPhoto = (photo) => (this.photos = this.photos.filter((one) => one !== photo));

    save = async (event) => {
        event.preventDefault();
        if (this.needs) {
            return;
        }
        const { draft, sheet, time } = this;
        const made = await this.act('save', async () => {
            const files = [];
            for (const { file } of this.photos) {
                files.push((await this.api.attach(file, { subject: { uuid: sheet.order.uuid, type: 'pallet:sales-order' }, type: 'return_photo', path: 'pallet/returns' })).uuid);
            }
            return this.api.post(`sales-returns/order/${this.order.id}`, {
                lines: this.going.map((line) => ({ item_uuid: line.item_uuid, lot: line.lot, quantity: line.quantity, reason: line.reason, condition: line.condition })),
                method: draft.method,
                ...(draft.method === 'fleetops' ? { window_start: time.start.toISOString(), window_end: time.end.toISOString() } : {}),
                ...(draft.method === 'carrier' ? { carrier: draft.carrier, tracking_number: draft.tracking_number } : {}),
                warehouse_uuid: draft.warehouse?.uuid,
                settle_as: draft.settle_as,
                fee_percent: draft.fee_percent ?? 0,
                note: draft.note,
                tell: draft.tell,
                files,
            });
        });
        if (made) {
            this.api.changed('sales-returns', 'sales-orders');
            this.args.close(made);
            this.flow.toast({
                text: this.intl.t('pallet.ui.fulfil.number-created', { number: made.number }),
                action: {
                    label: this.intl.t('pallet.ui.fulfil.print-its-paper'),
                    fn: () => this.api.download(`sales-returns/${made.public_id}/pdf`, {}, { fileName: `${made.number}.pdf` }),
                },
            });
        }
    };
}
