import PkDocBase from '../../utils/pk-doc';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { printPaper } from '../../utils/fulfil-paper';
import { assignPicks, fulfilSettings } from '../../utils/pk-open';

const OPEN = ['to_pick', 'in_progress', 'paused', 'asked'];

/** A pick list: its route in walking order, who walks it and where it goes next. */
export default class PickListDocumentComponent extends PkDocBase {
    icon = 'list';
    topic = 'picks';
    listRoute = 'operations.pick-lists';
    route = 'operations.pick-lists.details';
    words = new FulfilWords(this.intl);

    /** What is being typed in the hand-off card, or null. */
    @tracked draft = null;

    async load() {
        const model = this.first();
        await Promise.resolve();
        if (model) {
            this.record = model;
        }
        await this.read('record', () => this.api.get(`picking/lists/${this.id}`));
    }

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        const { record } = this;
        return record ? [this.words.list(record), { text: record.picker?.name ?? this.intl.t('pallet.ui.fulfil.unassigned'), tone: 'pk-neu' }] : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: record.wave?.number ?? this.intl.t('pallet.ui.fulfil.no-wave') },
                  ...(record.zone ? [{ text: this.intl.t('pallet.ui.fulfil.zone-zone', { zone: record.zone.code }) }] : []),
                  { text: this.intl.t('pallet.ui.fulfil.n-orders', { n: record.orders }) },
              ]
            : [];
    }

    get isOpen() {
        return OPEN.includes(this.record?.state);
    }

    get actions() {
        const { record } = this;
        return this.isOpen && record.route
            ? [
                  {
                      label: record.state === 'to_pick' ? this.intl.t('pallet.ui.fulfil.start-picking') : this.intl.t('pallet.ui.fulfil.go-on-picking'),
                      icon: 'play',
                      primary: true,
                      disabled: Boolean(record.refusal),
                      note: record.refusal ?? undefined,
                      run: this.pick,
                  },
              ]
            : [];
    }

    get menu() {
        const { record, isOpen } = this;
        const isRefused = Boolean(record?.edit_refusal);
        return record
            ? [
                  { label: this.intl.t('pallet.ui.fulfil.print-the-pick-list'), icon: 'printer', disabled: !record.route?.length, run: this.print },
                  ...(isOpen ? [{ label: this.intl.t('pallet.ui.fulfil.assign-picker'), icon: 'user', disabled: isRefused, run: this.assign }] : []),
                  ...(record.wave ? [{ label: this.intl.t('pallet.ui.fulfil.open-the-wave'), icon: 'waves', run: () => this.openRoute('operations.waves.details', record.wave.id) }] : []),
                  { label: this.intl.t('pallet.ui.fulfil.stations-and-boxes'), icon: 'sliders', run: () => fulfilSettings(this.flow) },
                  ...(isOpen || record.state === 'empty'
                      ? [
                            { rule: true },
                            {
                                label: this.intl.t('pallet.ui.fulfil.cancel-pick-list'),
                                icon: 'ban',
                                danger: true,
                                disabled: isRefused || record.picked > 0,
                                note: record.picked > 0 ? this.intl.t('pallet.ui.fulfil.units-are-picked') : undefined,
                                run: this.cancel,
                            },
                        ]
                      : []),
              ]
            : [];
    }

    get figures() {
        const { record, f } = this;
        return record
            ? [
                  { label: this.intl.t('pallet.ui.fulfil.stops'), value: f.num(record.stops), note: record.done ? this.intl.t('pallet.ui.fulfil.n-done', { n: record.done }) : '' },
                  {
                      label: this.intl.t('pallet.ui.fulfil.units'),
                      value: record.picked ? `${f.num(record.picked)} / ${f.num(record.units)}` : f.num(record.units),
                      note: record.short ? this.intl.t('pallet.ui.fulfil.n-short', { n: record.short }) : '',
                  },
                  { label: this.intl.t('pallet.ui.fulfil.orders'), value: f.num(record.orders) },
                  {
                      label: this.intl.t('pallet.ui.fulfil.walk'),
                      value: record.aisles?.length ? this.intl.t('pallet.ui.fulfil.n-aisles', { n: record.aisles.length }) : '—',
                      note: this.intl.t('pallet.ui.fulfil.location-order'),
                  },
                  { label: this.intl.t('pallet.ui.fulfil.tote'), value: f.text(record.tote) },
              ]
            : [];
    }

    get stops() {
        return (this.record?.route ?? []).map((stop) => ({
            ...stop,
            count: stop.is_done && stop.picked !== stop.quantity ? `${this.f.num(stop.picked)} / ${this.f.num(stop.quantity)}` : this.f.num(stop.quantity),
        }));
    }

    /** Starts the list and goes to its first stop, or goes on where it was left. */
    pick = async () => {
        const { state, public_id: id } = this.record;
        if (!['to_pick', 'paused'].includes(state) || (await this.act('start', () => this.api.post(`picking/lists/${id}/start`)))) {
            this.api.changed('picks', 'waves');
            this.openRoute('operations.pick-lists.pick', id);
        }
    };

    /** The route as a drawing: one box for each rack, its stops under it. Stops keep their order, not their distance. */
    get walk() {
        const groups = [];
        (this.record?.route ?? []).forEach((stop) => {
            const last = groups[groups.length - 1];
            const at = [stop.aisle, stop.rack].filter(Boolean).join('-');
            if (last && last.at === at) {
                last.stops.push(stop);
            } else {
                groups.push({ key: `${groups.length}`, at, name: at ? this.intl.t('pallet.ui.fulfil.aisle-aisle', { aisle: at }) : this.intl.t('pallet.ui.fulfil.no-aisle'), stops: [stop] });
            }
        });
        return groups;
    }

    get exceptions() {
        return (this.record?.exceptions ?? []).map(this.words.exception);
    }

    get priorities() {
        const now = this.record.priority || 5;
        return [
            { id: 8, label: this.intl.t('pallet.ui.fulfil.high'), isOn: now > 6 },
            { id: 5, label: this.intl.t('pallet.ui.fulfil.normal'), isOn: now >= 4 && now <= 6 },
            { id: 2, label: this.intl.t('pallet.ui.fulfil.low'), isOn: now < 4 },
        ];
    }

    get canEdit() {
        return this.isOpen && !this.record.edit_refusal;
    }

    openOrder = (order) => this.openRoute('orders.sales-orders.details', order.id);
    assign = () => assignPicks(this.flow, { lists: [this.record] }, { onClose: (done) => done && this.load() });

    startEdit = () => (this.draft = { tote: this.record.tote ?? '', station: this.record.station ?? '' });
    stopEdit = () => (this.draft = null);

    send = async (data) => {
        const record = await this.act('edit', () => this.api.put(`picking/lists/${this.id}`, data));
        if (record) {
            this.record = record;
            this.draft = null;
            this.api.changed('picks');
        }
    };

    setPriority = (event) => this.send({ priority: Number(event.target.value) });

    saveHandOff = (event) => {
        event.preventDefault();
        this.send(this.draft);
    };

    cancel = async () => {
        const yes = await this.flow.confirm({
            title: this.intl.t('pallet.ui.fulfil.cancel-number', { number: this.record.number }),
            body: this.intl.t('pallet.ui.fulfil.its-orders-go-back-to-ready'),
            accept: this.intl.t('pallet.ui.fulfil.cancel-pick-list'),
            cancel: this.intl.t('pallet.ui.fulfil.keep-it'),
            danger: true,
        });
        if (yes && (await this.act('cancel', () => this.api.post(`picking/lists/${this.id}/cancel`)))) {
            this.api.changed('picks', 'waves', 'sales-orders', 'reservations');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-cancelled', { number: this.record.number }) });
            this.close();
        }
    };

    print = () => {
        const { record, f } = this;
        return printPaper({
            title: record.number,
            kind: this.intl.t('pallet.ui.fulfil.pick-list'),
            code: record.number,
            facts: [
                record.wave?.number,
                record.warehouse?.name,
                record.zone && this.intl.t('pallet.ui.fulfil.zone-zone', { zone: record.zone.code }),
                record.picker?.name,
                record.tote && this.intl.t('pallet.ui.fulfil.tote-tote', { tote: record.tote }),
            ],
            columns: [
                { label: '#', width: 9, right: true },
                { label: this.intl.t('pallet.ui.fulfil.location'), width: 26, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.product'), width: 56 },
                { label: this.intl.t('pallet.ui.fulfil.sku'), width: 30, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.lot'), width: 26, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.qty'), width: 14, right: true },
                { label: this.intl.t('pallet.ui.fulfil.for-order'), width: 28, mono: true },
                { label: '', width: 10, box: true },
            ],
            rows: record.route.map((stop) => [
                stop.at,
                stop.location?.name ?? '',
                stop.product.name,
                stop.product.sku ?? '',
                stop.lot ?? '',
                f.num(stop.quantity),
                stop.order?.number ?? '',
                '',
            ]),
        });
    };
}
