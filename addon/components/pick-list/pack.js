import PkDocBase from '../../utils/pk-doc';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { stationHere } from './pack-queue';
import { paperPages, printPages, cartonLabel, CARTON_LABEL } from '../../utils/fulfil-paper';
import { shipOrder } from '../../utils/pk-open';

const OWN = 'own';

/**
 * The pack station for one order: scan its items into cartons, weigh and close them, then the slip and the labels.
 * Finishing waits until everything is packed, closed and inside the weight tolerance.
 */
export default class PickListPackComponent extends PkDocBase {
    icon = 'box';
    topic = 'packing';
    alsoOn = ['settings'];
    listRoute = 'operations.packing';
    words = new FulfilWords(this.intl);

    @tracked code = '';
    /** What the last scan came to when nothing was packed by it. */
    @tracked wrong = null;
    @tracked at = null;
    @tracked weight = null;
    @tracked own = null;
    @tracked isPaper = false;
    @tracked isShort = false;
    #shown = '';
    @tracked short = { key: null, units: null, then: 'back' };

    async load() {
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`packing/${this.id}`));
        if (record && !this.isDestroying && record.status === 'new' && record.lines.length && !record.refusal && !record.picking.length) {
            this.send('start', () => this.api.post(`packing/${this.id}/start`, { station: record.stations.includes(stationHere()) ? stationHere() : null }));
        }
    }

    /** One step at the station; its answer is the station as it now is. */
    send = async (name, fn) => {
        const record = await this.act(name, fn);
        if (record && !this.isDestroying) {
            this.record = record;
            this.api.changed('sales-orders');
        }
        return record;
    };

    get title() {
        const { record } = this;
        return record
            ? record.station
                ? this.intl.t('pallet.ui.fulfil.pack-station-2', { station: record.station })
                : this.intl.t('pallet.ui.fulfil.pack-number', { number: record.order.number })
            : '';
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: this.intl.t('pallet.ui.fulfil.focused') },
                  { text: this.f.text(record.order.warehouse?.name) },
                  { text: this.intl.t('pallet.ui.fulfil.a-scanner-or-scale-that-types') },
              ]
            : [];
    }

    get badges() {
        return this.record?.status === 'finished' ? [{ text: this.intl.t('pallet.ui.fulfil.packed-2'), tone: 'pk-ok', dot: true }] : [];
    }

    get pickingLists() {
        return this.record.picking.join(', ');
    }

    get orderFacts() {
        const { order } = this.record;
        return [
            order.customer ?? this.intl.t('pallet.ui.fulfil.no-customer'),
            order.delivery && this.words.delivery(order.delivery).toLowerCase(),
            order.ship_by && this.intl.t('pallet.ui.fulfil.ship-by-date', { date: this.f.date(order.ship_by) }),
            order.totes.length && this.intl.t('pallet.ui.fulfil.from-tote', { tote: order.totes.map((tote) => this.intl.t('pallet.ui.fulfil.tote-tote', { tote })).join(', ') }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get channel() {
        const { channel, channel_reference: ref } = this.record.order;
        return ref ? [channel && channel !== 'manual' ? this.f.label(channel) : null, ref].filter(Boolean).join(' ') : null;
    }

    get isLocked() {
        return Boolean(
            this.busy || this.record.refusal || this.record.stage === 'handed' || this.record.stage === 'stuck' || this.record.stage === 'shipped' || this.record.stage === 'delivered'
        );
    }

    get lines() {
        return this.record.lines.map((line) => ({
            ...line,
            left: line.picked - line.packed,
            over: line.packed - line.picked,
            carton: line.cartons.map((number) => `CTN-${number}`).join(', ') || '—',
            row: line.picked > line.packed ? 'pk-warnrow' : line.packed > line.picked ? 'pk-badrow' : '',
        }));
    }

    get missing() {
        return this.lines.filter((line) => line.left > 0);
    }

    /* ── Scanning ───────────────────────────────────────────────────────── */

    enter = async (event) => {
        event.preventDefault();
        const typed = this.code.trim();
        // the field still shows the code that was refused, with its SKU behind it
        const code = this.wrong && typed === this.#shown ? this.wrong.code : typed;
        if (!code) {
            return;
        }
        const found = await this.act('scan', () => this.api.post('packing/scan', { code, order: this.id, package: this.active?.uuid }));
        if (!found || this.isDestroying) {
            return;
        }
        if (found.station) {
            this.record = found.station;
        }
        if (found.result === 'order' && found.id !== this.id) {
            this.openRoute('operations.pack', found.id);
            return;
        }
        this.wrong = ['packed', 'order'].includes(found.result) ? null : { ...found, code };
        this.code = this.#shown = this.wrong ? [code, found.sku && found.sku !== code ? found.sku : null].filter(Boolean).join(' · ') : '';
        event.target.querySelector('input')?.[this.wrong ? 'select' : 'focus']();
    };

    get told() {
        const { wrong, record } = this;
        if (!wrong) {
            return null;
        }
        const thing = [wrong.name, wrong.sku && `(${wrong.sku})`].filter(Boolean).join(' ');
        return {
            extra: { lead: this.intl.t('pallet.ui.fulfil.not-on-this-order'), text: this.intl.t('pallet.ui.fulfil.thing-was-scanned-number-has-no', { thing, number: record.order.number }) },
            full: { lead: this.intl.t('pallet.ui.fulfil.all-of-these-are-packed'), text: this.intl.t('pallet.ui.fulfil.thing-was-scanned-and-the-n', { thing, n: wrong.units }) },
            unknown: { lead: this.intl.t('pallet.ui.fulfil.code-is-not-known', { code: wrong.code }), text: this.intl.t('pallet.ui.fulfil.no-product-lot-tote-or-order') },
        }[wrong.result];
    }

    setAside = (extra) => {
        this.wrong = null;
        this.code = '';
        return this.send('aside', () => this.api.post(`packing/${this.id}/set-aside`, { extra: extra.id }));
    };

    /** Without a scanner: the rest of a line goes into the open carton. */
    packRest = (line) => this.setItem(this.active, line.key, (this.active?.items.find((item) => item.key === line.key)?.quantity ?? 0) + line.left);

    setItem = (carton, key, units) => carton && this.send('items', () => this.api.put(`packing/${this.id}/items`, { carton: carton.uuid, key, units }));

    takeOut = (carton, item) => this.setItem(carton, item.key, item.quantity - 1);

    /* ── Cartons ────────────────────────────────────────────────────────── */

    get cartons() {
        const { words, record } = this;
        const active = this.active?.uuid;
        return record.cartons.map((carton) => ({
            ...carton,
            isOpen: carton.status === 'open' && !carton.shipment,
            isOn: carton.uuid === active,
            boxText: [carton.box.name ?? this.intl.t('pallet.ui.fulfil.own-packaging'), words.size(carton.box)].filter(Boolean).join(' · '),
            weightText: words.weight(carton.weight),
            expectedText: carton.expected ? this.intl.t('pallet.ui.fulfil.expected-weight', { weight: words.weight(carton.expected) }) : null,
            isGood: carton.weight !== null && carton.expected && !carton.is_off,
        }));
    }

    get active() {
        const open = this.record.cartons.filter((carton) => carton.status === 'open' && !carton.shipment);
        return open.find((carton) => carton.uuid === this.at) ?? open[open.length - 1] ?? null;
    }

    goCarton = (carton) => {
        if (carton.isOpen && this.at !== carton.uuid) {
            this.at = carton.uuid;
            this.weight = null;
            this.own = null;
        }
    };

    addCarton = async () => {
        const record = await this.send('carton', () => this.api.post(`packing/${this.id}/cartons`));
        if (record) {
            this.at = record.cartons[record.cartons.length - 1]?.uuid;
            this.weight = null;
        }
    };

    setCarton = (carton, data) => this.send('carton', () => this.api.put(`packing/${this.id}/cartons/${carton.uuid}`, data));

    typeWeight = (carton, event) => (this.weight = { uuid: carton.uuid, value: event.target.value === '' ? null : Number(event.target.value) });

    weighed(carton) {
        return this.weight?.uuid === carton.uuid && this.weight.value !== carton.weight ? { weight: this.weight.value } : {};
    }

    /** Leaving the field saves the weight, unless Close carton is about to send it along. */
    weigh = (carton, event) => {
        const data = this.weighed(carton);
        return 'weight' in data && !event.relatedTarget?.closest?.('[data-closes]') ? this.setCarton(carton, data) : undefined;
    };

    weighNow = (event) => event.key === 'Enter' && event.target.blur();

    closeCarton = async (carton) => {
        const data = this.weighed(carton);
        if (await this.setCarton(carton, { ...data, status: 'closed' })) {
            this.weight = null;
            this.printLabels([carton.uuid]);
        } else if ('weight' in data) {
            // the weight is off: keep it, so the check says by how much and what may be missing
            await this.setCarton(carton, data);
        }
    };

    dropCarton = (carton) => this.setCarton(carton, { status: 'removed' });

    reopen = (carton) => {
        this.at = carton.uuid;
        return this.setCarton(carton, { status: 'open' });
    };

    recheck = (carton) => (carton.isOpen ? this.setCarton(carton, { weight: null }) : this.reopen(carton));

    accept = (carton) => this.setCarton(carton, { accept: true });

    get boxes() {
        const now = this.active?.box;
        const isOwn = Boolean(this.own) || (Boolean(now) && !this.record.boxes.some((box) => box.name === now.name));
        return [
            ...this.record.boxes.map((box) => ({
                ...box,
                id: box.name,
                text: [box.name, [box.length, box.width, box.height].filter(Boolean).join('×')].filter(Boolean).join(' '),
                isOn: !this.own && now?.name === box.name,
            })),
            { id: OWN, text: this.intl.t('pallet.ui.fulfil.own-packaging'), isOn: isOwn },
        ];
    }

    get ownBox() {
        return this.own ?? (this.boxes.find((box) => box.id === OWN).isOn ? this.active?.box : null);
    }

    setBox = (box) => {
        if (box.id === OWN) {
            const { length = null, width = null, height = null } = this.active.box ?? {};
            this.own = { length, width, height };
            return undefined;
        }
        this.own = null;
        return this.setCarton(this.active, { box: box.name, length: box.length ?? null, width: box.width ?? null, height: box.height ?? null });
    };

    saveOwn = async () => {
        const { length, width, height } = this.own;
        if (await this.setCarton(this.active, { box: null, length, width, height })) {
            this.own = null;
        }
    };

    get offs() {
        const { words } = this;
        return this.cartons
            .filter((carton) => carton.is_off)
            .map((carton) => ({
                ...carton,
                offText: `${carton.variance > 0 ? '+' : '−'}${words.weight(Math.abs(carton.variance))}`,
                why: [
                    this.intl.t('pallet.ui.fulfil.over-the-n-tolerance', { n: this.f.num(this.record.tolerance) }),
                    carton.likely &&
                        (carton.variance < 0
                            ? this.intl.t('pallet.ui.fulfil.likely-missing-name-each-each', { name: carton.likely.name, each: words.weight(carton.likely.each) })
                            : this.intl.t('pallet.ui.fulfil.likely-too-many-name-each-each', { name: carton.likely.name, each: words.weight(carton.likely.each) })),
                ]
                    .filter(Boolean)
                    .join(' '),
            }));
    }

    /* ── Short ──────────────────────────────────────────────────────────── */

    openShort = () => {
        const line = this.missing[0];
        this.isShort = true;
        this.short = { key: line.key, units: line.left, then: 'back' };
    };

    get shortLine() {
        return this.missing.find((line) => line.key === this.short.key) ?? this.missing[0];
    }

    setShortLine = (event) => {
        const line = this.missing.find((one) => one.key === event.target.value);
        this.short = { ...this.short, key: line.key, units: line.left };
    };

    saveShort = async (event) => {
        event.preventDefault();
        const { units, then } = this.short;
        const line = this.shortLine;
        const record = await this.send('short', () => this.api.post(`packing/${this.id}/short`, { key: line.key, units, then }));
        if (record) {
            this.isShort = false;
            this.api.changed('picks', 'stock', 'reservations');
            this.flow.toast({
                text:
                    then === 'back'
                        ? this.intl.t('pallet.ui.fulfil.a-new-pick-list-goes-back', { n: units, name: line.product.name })
                        : this.intl.t('pallet.ui.fulfil.n-name-stay-behind-as-backordered', { n: units, name: line.product.name }),
            });
        }
    };

    /* ── Slip, labels, finish ───────────────────────────────────────────── */

    get issues() {
        const names = (issue) =>
            ({
                picking: this.intl.t('pallet.ui.fulfil.still-being-picked'),
                left: this.intl.t('pallet.ui.fulfil.n-to-pack', { n: issue.count }),
                over: this.intl.t('pallet.ui.fulfil.n-too-many', { n: issue.count }),
                extra: this.intl.t('pallet.ui.fulfil.extra-item'),
                weight: this.intl.t('pallet.ui.fulfil.weight'),
                open: issue.count === 1 ? this.intl.t('pallet.ui.fulfil.open-carton') : this.intl.t('pallet.ui.fulfil.n-open-cartons', { n: issue.count }),
                empty: this.intl.t('pallet.ui.fulfil.nothing-packed'),
            })[issue.kind];
        return this.record.issues.map((issue) => ({ ...issue, text: names(issue) }));
    }

    /** What is wrong, as opposed to what is simply not done yet. */
    get troubles() {
        return this.issues.filter((issue) => ['over', 'extra', 'weight'].includes(issue.kind));
    }

    get troubleText() {
        return this.troubles.map((issue) => issue.text).join(', ');
    }

    get stillText() {
        return this.issues.map((issue) => issue.text).join(', ');
    }

    get footText() {
        const { record } = this;
        return [
            record.weight === null ? null : this.words.weight(record.weight),
            this.intl.t('pallet.ui.fulfil.n-of-all-packed', { n: this.f.num(record.packed), all: this.f.num(record.picked) }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get canFinish() {
        return !this.record.issues.length && this.record.status !== 'finished' && !this.isLocked;
    }

    get slipPages() {
        const { record, f, words } = this;
        const { slip, order } = record;
        const hasPrices = !record.hide_prices && slip.lines.some((line) => line.price !== null);
        const count = this.intl.t('pallet.ui.fulfil.n-cartons', { n: record.cartons.length });
        return paperPages({
            kind: this.intl.t('pallet.ui.fulfil.packing-slip'),
            title: this.intl.t('pallet.ui.fulfil.packing-slip'),
            code: order.number,
            company: slip.company,
            facts: [order.warehouse?.name],
            blocks: [
                { label: this.intl.t('pallet.ui.fulfil.ship-to'), lines: [order.ship_to.name ?? this.intl.t('pallet.ui.fulfil.no-customer'), ...order.ship_to.lines] },
                {
                    label: this.intl.t('pallet.ui.fulfil.order'),
                    lines: [
                        order.number,
                        [this.channel, f.date(order.placed_on)].filter(Boolean).join(' · '),
                        [order.ship_by && this.intl.t('pallet.ui.fulfil.ship-by-date-2', { date: f.date(order.ship_by) }), order.delivery && words.delivery(order.delivery).toLowerCase()]
                            .filter(Boolean)
                            .join(' · '),
                    ].filter(Boolean),
                },
            ],
            columns: [
                { label: this.intl.t('pallet.ui.fulfil.product'), width: 72 },
                { label: this.intl.t('pallet.ui.fulfil.sku'), width: 36, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.lot'), width: 24, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.qty'), width: 14, right: true },
                ...(hasPrices ? [{ label: this.intl.t('pallet.ui.fulfil.price'), width: 24, right: true }] : []),
                { label: this.intl.t('pallet.ui.fulfil.carton'), width: 18 },
            ],
            rows: slip.lines.map((line) => [
                line.name,
                line.sku,
                line.lot ?? '—',
                f.num(line.quantity),
                ...(hasPrices ? [line.price === null ? '—' : f.money(line.price, slip.currency)] : []),
                `CTN-${line.carton}`,
            ]),
            foot: [
                [
                    count,
                    record.weight === null ? null : words.weight(record.weight),
                    record.hide_prices ? this.intl.t('pallet.ui.fulfil.prices-hidden') : null,
                    record.finished_at ? this.intl.t('pallet.ui.fulfil.packed-at-by-name', { at: f.when(record.finished_at), name: f.text(record.finished_by) }) : null,
                ]
                    .filter(Boolean)
                    .join(' · '),
                this.intl.t('pallet.ui.fulfil.returns-within-n-days-with-number', { n: slip.return_days, number: order.number }),
                slip.note,
            ].filter(Boolean),
        });
    }

    labelOf(carton) {
        const { order, cartons } = this.record;
        return cartonLabel({
            from: this.intl.t('pallet.ui.fulfil.from-name', { name: this.f.text(order.warehouse?.name) }),
            to: [order.ship_to.name ?? this.intl.t('pallet.ui.fulfil.no-customer'), ...order.ship_to.lines],
            number: carton.name,
            of: cartons.length,
            code: carton.code,
            order: order.number,
            weight: carton.weight === null ? null : this.words.weight(carton.weight),
            note: carton.box.name,
        });
    }

    picture = (svg) => `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;

    get papers() {
        return { slip: this.slipPages.map(this.picture), labels: this.record.cartons.map((carton) => ({ id: carton.uuid, name: carton.name, src: this.picture(this.labelOf(carton)) })) };
    }

    mark = (data) =>
        this.api.put(`packing/${this.id}`, data).then(
            (record) => !this.isDestroying && (this.record = record),
            () => {}
        );

    printSlip = async () => {
        await printPages(this.slipPages);
        this.mark({ slip_printed: true });
    };

    printLabels = async (ids) => {
        const cartons = this.record.cartons.filter((carton) => (ids ? ids.includes(carton.uuid) : carton.units));
        await printPages(
            cartons.map((carton) => this.labelOf(carton)),
            CARTON_LABEL
        );
        this.mark({ labels_printed: cartons.map((carton) => carton.uuid) });
    };

    reprint = (carton) => this.printLabels([carton.uuid]);

    printAll = async () => {
        await this.printSlip();
        await this.printLabels();
    };

    hidePrices = (event) => this.send('note', () => this.api.put(`packing/${this.id}`, { hide_prices: event.target.checked }));

    setStation = (event) => this.send('note', () => this.api.put(`packing/${this.id}`, { station: event.target.value }));

    finish = async () => {
        const record = await this.send('finish', () => this.api.post(`packing/${this.id}/finish`));
        if (record) {
            this.api.changed('packing', 'sales-orders', 'picks');
            this.flow.toast({
                text: this.intl.t('pallet.ui.fulfil.number-is-packed', { number: record.order.number }),
                action: { label: this.intl.t('pallet.ui.fulfil.ship'), fn: () => shipOrder(this.flow, { order: record.order }) },
            });
            this.close();
        }
    };

    ship = () => shipOrder(this.flow, { order: this.record.order });
    openOrder = () => this.openRoute('orders.sales-orders.details', this.id);
}
