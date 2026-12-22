import { format } from 'date-fns';
import PkComponent, { tracked } from '../../utils/pk-component';
import { printReceiptLabels } from '../../utils/receipts';

const ICONS = { serialized: 'barcode', lot_tracked: 'tag', perishable: 'thermometer', needs_check: 'shield' };
const DAY = 86400000;

/**
 * Takes a delivery in: scan or type what came, say what is wrong with it, look at what it will write, post it.
 * Nothing is stock until it is posted; until then it can be kept as a draft. `@args`: `order` (a row of the list or
 * the document's).
 */
export default class PurchaseOrderReceiveComponent extends PkComponent {
    @tracked sheet = null;
    /** What was counted, by line: `{ now, lot, expires, made, lots, serials, place, splits, damaged, missing, … }`. */
    @tracked typed = {};
    @tracked head = { delivery_note: '', dock_uuid: '', arrived_at: '' };
    @tracked isLater = false;
    @tracked log = [];
    @tracked current = null;
    @tracked mode = 'scan';
    @tracked code = '';
    /** The last scan that could not be used: `{ code, message, item }`. */
    @tracked refused = null;
    @tracked places = null;
    @tracked review = null;
    @tracked problems = [];
    @tracked pasted = '';
    isDirty = false;

    constructor() {
        super(...arguments);
        this.load();
        window.addEventListener('keydown', this.onKey);
        this.args.guard?.(() =>
            this.isDirty && this.units
                ? {
                      title: this.intl.t('pallet.ui.receiving.leave-without-saving'),
                      body: this.intl.t('pallet.ui.receiving.what-was-counted-so-far-is'),
                      accept: this.intl.t('pallet.ui.receiving.leave'),
                      cancel: this.intl.t('pallet.ui.receiving.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    willDestroy() {
        super.willDestroy(...arguments);
        window.removeEventListener('keydown', this.onKey);
    }

    get order() {
        return this.sheet?.order ?? this.args.args.order;
    }

    get path() {
        return `purchase-orders/${this.args.args.order.uuid}/receiving`;
    }

    get settings() {
        return this.sheet?.settings ?? {};
    }

    load = async () => {
        const sheet = await this.read('sheet', () => this.api.get(this.path));
        if (!sheet || this.isDestroying) {
            return;
        }
        const { receipt } = sheet;
        const at = receipt.arrived_at ? new Date(receipt.arrived_at) : new Date();
        this.head = { delivery_note: receipt.delivery_note ?? '', dock_uuid: receipt.dock_uuid ?? '', arrived_at: format(at, "yyyy-MM-dd'T'HH:mm") };
        this.isLater = receipt.put_away_later;
        this.typed = Object.fromEntries((receipt.draft?.lines ?? []).map((line) => [line.item, line.typed ?? {}]));
        this.log = receipt.draft?.log ?? [];
    };

    /* ── The lines ──────────────────────────────────────────────────────── */

    get lines() {
        return (this.sheet?.lines ?? []).map((line) => {
            const typed = this.typed[line.item] ?? {};
            const serials = typed.serials ?? [];
            const now = line.serialized ? serials.length : Number(typed.now) || 0;
            const left = line.outstanding;
            const gap = left === null ? 0 : now - left;
            const over = Math.max(0, gap);
            const short = now > 0 ? Math.max(0, -gap) : 0;
            const expires = typed.lots?.length
                ? typed.lots
                      .map((lot) => lot.expires)
                      .filter(Boolean)
                      .sort()[0]
                : typed.expires;
            const daysLeft = expires ? Math.round((new Date(`${expires}T00:00`) - new Date().setHours(0, 0, 0, 0)) / DAY) : null;
            const isShortLived = Boolean(now && line.min_days && daysLeft !== null && daysLeft < line.min_days);
            const isLate = short > 0 && line.later?.units >= short;
            const damaged = typed.damaged ?? 0;
            const row = {
                ...line,
                typed,
                now,
                serials,
                over,
                short,
                expires,
                daysLeft,
                isShortLived,
                isLate,
                damaged,
                missing: typed.missing ?? 0,
                refusedUnits: typed.refused ?? 0,
                isOver: over > line.allowance,
                percent: left ? Math.round((over / left) * 100) : 0,
                closes: typed.close_short ?? this.settings.short === 'close_short',
                needsLot: line.lot_tracked && now > 0 && !(typed.lots?.length ? typed.lots.every((lot) => lot.lot) : typed.lot),
                needsExpiry: line.perishable && now > 0 && !(typed.lots?.length ? typed.lots.every((lot) => lot.expires) : typed.expires),
                icon: ICONS[Object.keys(ICONS).find((key) => line[key])] ?? 'box',
                placeName: this.placeName(line, typed),
                isCurrent: this.current === line.item,
            };
            return { ...row, state: this.stateOf(row), damagedName: this.f.num(damaged) };
        });
    }

    placeName(line, typed) {
        const splits = typed.splits ?? [];
        return splits.length > 1 ? this.intl.t('pallet.ui.receiving.count-locations', { count: splits.length }) : (typed.place?.name ?? line.location?.name ?? null);
    }

    /** The chip at the end of a line. */
    stateOf(line) {
        const { now, damaged, over, short, left } = { ...line, left: line.outstanding };
        const n = this.f.num;
        if (line.is_done) {
            return { text: this.intl.t('pallet.ui.receiving.received'), tone: 'pk-ok' };
        }
        if (damaged || line.missing) {
            const good = now - damaged;
            const parts = [
                line.needs_check && good > 0 && this.intl.t('pallet.ui.receiving.n-qc', { n: n(good) }),
                damaged > 0 && this.intl.t('pallet.ui.receiving.n-damaged', { n: n(damaged) }),
                line.missing > 0 && this.intl.t('pallet.ui.receiving.n-missing', { n: n(line.missing) }),
            ];
            return { text: parts.filter(Boolean).join(' · '), tone: 'pk-warn' };
        }
        if (line.isOver && line.typed.over !== 'accept') {
            return { text: this.intl.t('pallet.ui.receiving.over-n-percent', { n: n(over), percent: line.percent }), tone: 'pk-crit' };
        }
        if (over) {
            return {
                text:
                    line.typed.over === 'accept'
                        ? this.intl.t('pallet.ui.receiving.over-n-accepted', { n: n(over) })
                        : this.intl.t('pallet.ui.receiving.over-n-within-percent', { n: n(over), percent: this.settings.tolerance }),
                tone: 'pk-info',
            };
        }
        if (line.refusedUnits) {
            return { text: this.intl.t('pallet.ui.receiving.n-refused', { n: n(line.refusedUnits) }), tone: 'pk-neu' };
        }
        if (line.isShortLived) {
            return line.typed.shelf === 'accept'
                ? { text: this.intl.t('pallet.ui.receiving.accepted-use-first'), tone: 'pk-info' }
                : line.typed.shelf === 'quarantine'
                  ? { text: this.intl.t('pallet.ui.receiving.quarantine-2'), tone: 'pk-warn' }
                  : { text: this.intl.t('pallet.ui.receiving.short-shelf-life'), tone: 'pk-warn' };
        }
        if (line.needsLot) {
            return { text: this.intl.t('pallet.ui.receiving.lot-needed'), tone: 'pk-warn' };
        }
        if (line.needsExpiry) {
            return { text: this.intl.t('pallet.ui.receiving.expiry-needed'), tone: 'pk-warn' };
        }
        if (line.isLate) {
            return { text: this.intl.t('pallet.ui.receiving.n-short-due-date', { n: n(short), date: this.f.date(line.later.at) }), tone: 'pk-warn' };
        }
        if (short) {
            return {
                text: line.closes ? this.intl.t('pallet.ui.receiving.n-short-closes', { n: n(short) }) : this.intl.t('pallet.ui.receiving.n-short-left-open', { n: n(short) }),
                tone: 'pk-warn',
            };
        }
        if (line.needs_check) {
            return { text: this.intl.t('pallet.ui.receiving.needs-qc'), tone: 'pk-neu' };
        }
        return now && left !== null ? { text: this.intl.t('pallet.ui.receiving.complete'), tone: 'pk-ok' } : null;
    }

    get open() {
        return this.lines.filter((line) => !line.is_done);
    }

    get done() {
        const done = this.lines.filter((line) => line.is_done);
        return done.length === 1
            ? this.intl.t('pallet.ui.receiving.name-already-received-in-full', { name: done[0].name })
            : done.length
              ? this.intl.t('pallet.ui.receiving.count-lines-already-received-in-full', { count: done.length })
              : null;
    }

    get counted() {
        return this.lines.filter((line) => line.now > 0 || line.missing > 0 || line.refusedUnits > 0 || (line.typed.close_short && line.outstanding > 0));
    }

    get units() {
        return this.lines.reduce((sum, line) => sum + line.now, 0);
    }

    get outstanding() {
        return this.lines.reduce((sum, line) => sum + (line.outstanding ?? 0), 0);
    }

    get line() {
        return this.lines.find((line) => line.item === this.current) ?? null;
    }

    get overs() {
        return this.open
            .filter((line) => line.over && line.typed.over !== 'accept')
            .map((line) => ({ ...line, most: line.outstanding + line.allowance, refuses: line.now - line.outstanding - line.allowance }));
    }

    get shorts() {
        return this.open.filter((line) => line.short && !line.isLate && line.missing < line.short);
    }

    get lates() {
        return this.open.filter((line) => line.isLate);
    }

    get shelves() {
        return this.open.filter((line) => line.isShortLived && !line.typed.shelf);
    }

    /** What stops the review, in a few words for the foot. */
    get issue() {
        const overs = this.overs.filter((line) => line.isOver).length;
        const damaged = this.lines.reduce((sum, line) => sum + line.damaged, 0);
        if (this.refused?.held) {
            return { text: this.intl.t('pallet.ui.receiving.n-1-duplicate-serial'), tone: 'pk-t-crit' };
        }
        if (overs) {
            return { text: this.intl.t('pallet.ui.receiving.over-tolerance-on-count-lines', { count: overs }), tone: 'pk-t-crit' };
        }
        if (this.overs.length) {
            return { text: this.intl.t('pallet.ui.receiving.extra-units-to-accept-on-count', { count: this.overs.length }), tone: 'pk-t-warn' };
        }
        const asks = this.open.filter((line) => line.needsLot || line.needsExpiry || (line.isShortLived && !line.typed.shelf)).length;
        if (asks) {
            return { text: this.intl.t('pallet.ui.receiving.count-lines-need-an-answer', { count: asks }), tone: 'pk-t-warn' };
        }
        return damaged ? { text: this.intl.t('pallet.ui.receiving.n-damaged', { n: this.f.num(damaged) }), tone: 'pk-t-warn' } : null;
    }

    get isReady() {
        return this.counted.length > 0 && !this.overs.length && !this.open.some((line) => line.needsLot || line.needsExpiry || (line.isShortLived && !line.typed.shelf));
    }

    write(item, more) {
        this.typed = { ...this.typed, [item]: { ...(this.typed[item] ?? {}), ...more } };
        this.isDirty = true;
        this.problems = this.problems.filter((problem) => problem.item !== item);
        this.error = null;
    }

    choose = (line) => {
        if (!line.is_done && this.current !== line.item) {
            this.current = line.item;
            this.refused = null;
        }
    };

    setNow = (line, event) => {
        const now = Math.max(0, parseInt(String(event.target.value).replace(/\D/g, ''), 10) || 0);
        event.target.value = now;
        if (now !== line.now) {
            this.setUnits(line, now);
        }
    };

    /** A new count takes back what was answered about the old one. */
    setUnits(line, now) {
        const { damaged = 0 } = line.typed;
        this.write(line.item, { now, over: null, refused: 0, splits: [], lots: [], ...(damaged > now ? { damaged: 0, reason: null, files: [] } : {}) });
    }

    /** Enter in a count goes on to the next line's. */
    nextCount = (line, event) => {
        if (event.key !== 'Enter') {
            return;
        }
        event.preventDefault();
        this.setNow(line, event);
        const fields = [...event.target.closest('table').querySelectorAll('[data-count]:not([disabled])')];
        const next = fields[fields.indexOf(event.target) + 1];
        next ? (next.focus(), next.select()) : this.focusScan();
    };

    setField = (line, key, event) => this.write(line.item, { [key]: event.target.value });

    takeAll = () => {
        this.open.filter((line) => !line.serialized && line.outstanding > 0 && !line.now).forEach((line) => this.setUnits(line, line.outstanding));
    };

    /* ── What is asked about a line ─────────────────────────────────────── */

    take = (line, units) => {
        this.setUnits(line, units);
        this.write(line.item, { refused: line.now - units, over: units > line.outstanding ? 'accept' : null });
    };

    acceptOver = (line) => this.write(line.item, { over: 'accept' });
    leaveOpen = (line) => this.write(line.item, { close_short: false });
    closeLine = (line) => this.write(line.item, { close_short: true });
    shelf = (line, shelf) => this.write(line.item, { shelf });

    refuse = (line) => {
        const { now } = line;
        this.setUnits(line, 0);
        this.write(line.item, { refused: now, refused_for: 'shelf_life', serials: [] });
    };

    ask = async (line) => {
        const answer = await this.act('ask', () => this.api.post(`${this.path}/ask`, { ...this.payload, item: line.item, units: line.now, over: line.over }));
        if (answer) {
            this.isDirty = false;
            this.api.changed('purchase-orders');
            this.flow.toast(this.intl.t('pallet.ui.receiving.names-will-be-asked-number-is', { names: answer.people.join(', '), number: answer.number }));
            this.args.close(answer);
        }
    };

    get asked() {
        const asked = this.sheet?.receipt.draft?.asked;
        const line = asked && this.lines.find((one) => one.item === asked.item);
        return line?.over && line.typed.over !== 'accept' && this.settings.can_accept_over ? { name: line.name, over: asked.over } : null;
    }

    condition = (line) =>
        this.flow.dialog(
            'purchase-order/condition',
            { line, order: this.order, settings: this.settings, places: this.sheet.places },
            { width: 600, label: this.intl.t('pallet.ui.receiving.condition-of-name', { name: line.name }), onClose: (result) => result && this.setCondition(line, result) }
        );

    setCondition(line, { now, ...more }) {
        if (!line.serialized && now !== line.now) {
            this.setUnits(line, now);
        }
        this.write(line.item, more);
    }

    /* ── Lots ───────────────────────────────────────────────────────────── */

    get lots() {
        const { typed, now } = this.line;
        return typed.lots?.length ? typed.lots : [{ lot: typed.lot ?? '', made: typed.made ?? '', expires: typed.expires ?? '', quantity: now }];
    }

    get lotsLeft() {
        return this.line.now - this.lots.reduce((sum, lot) => sum + (Number(lot.quantity) || 0), 0);
    }

    setLot = (index, key, event) => {
        const { line } = this;
        const value = key === 'quantity' ? Math.max(0, parseInt(event.target.value, 10) || 0) : event.target.value;
        const change = { [key]: value };
        // the product says how long it keeps, so the date of manufacture gives the expiry
        if (key === 'made' && value && line.shelf_days && !this.lots[index].expires) {
            change.expires = format(new Date(new Date(`${value}T00:00`).getTime() + line.shelf_days * DAY), 'yyyy-MM-dd');
        }
        if (line.typed.lots?.length) {
            this.write(line.item, { lots: line.typed.lots.map((lot, at) => (at === index ? { ...lot, ...change } : lot)) });
        } else {
            this.write(line.item, change);
        }
    };

    splitLot = () => {
        const { line } = this;
        const half = Math.floor(line.now / 2);
        this.write(line.item, {
            lots: [
                { ...this.lots[0], quantity: line.now - half },
                { lot: '', made: '', expires: '', quantity: half },
            ],
        });
    };

    joinLots = () => {
        const [first] = this.lots;
        this.write(this.line.item, { lots: [], lot: first.lot, made: first.made, expires: first.expires });
    };

    /* ── Serials ────────────────────────────────────────────────────────── */

    get serialsLeft() {
        return this.line.outstanding === null ? 0 : Math.max(0, this.line.outstanding - this.line.now);
    }

    addSerials = async (text) => {
        const { line } = this;
        const list = text.split(/[\s,;]+/).filter(Boolean);
        if (!list.length) {
            return;
        }
        const answer = await this.act('serials', () => this.api.post(`${this.path}/serials`, { serials: list }));
        if (!answer) {
            return;
        }
        const had = new Set(this.lines.flatMap((one) => one.serials.map((serial) => serial.serial)));
        const at = new Date().toISOString();
        const fresh = answer.serials.filter((one) => !one.held_at && !one.is_twice && !had.has(one.serial));
        const bad = answer.serials.filter((one) => !fresh.includes(one));
        this.write(line.item, { serials: [...line.serials, ...fresh.map(({ serial }) => ({ serial, at }))] });
        fresh.forEach(({ serial }) => this.note({ code: serial, name: line.name, item: line.item, units: 1, serial }));
        this.pasted = '';
        this.refused = bad.length
            ? {
                  code: bad.map((one) => one.serial).join(', '),
                  item: line.item,
                  held: true,
                  heldAt: bad[0].held_at,
                  message: bad[0].held_at
                      ? this.intl.t('pallet.ui.receiving.serial-is-already-in-stock-at', { serial: bad[0].serial, place: bad[0].held_at })
                      : this.intl.t('pallet.ui.receiving.serial-is-on-this-receipt-already', { serial: bad[0].serial }),
              }
            : null;
    };

    pasteSerials = (event) => {
        event.preventDefault();
        this.addSerials(this.pasted);
    };

    get serialRows() {
        return this.line.serials.map((one, index) => ({ ...one, at_number: index + 1 }));
    }

    dropSerial = (serial) => this.write(this.line.item, { serials: this.line.serials.filter((one) => one.serial !== serial) });
    markMissing = () => this.write(this.line.item, { missing: this.line.missing ? 0 : this.serialsLeft });

    /* ── Places ─────────────────────────────────────────────────────────── */

    openPlaces = (line) => {
        this.places = null;
        const { lots, lot } = line.typed;
        this.read('places', () => this.api.get(`${this.path}/places`, { item: line.item, quantity: line.now || line.outstanding || 1, lot: lots?.[0]?.lot ?? lot, expires: line.expires }));
    };

    placesOf = (line) => {
        const { best, others = [] } = this.places ?? {};
        const splits = line.typed.splits ?? [];
        const own = line.typed.place ?? line.location;
        const list = [best && { ...best, usable: true }, ...others].filter(Boolean);
        const all = own && !list.some((place) => place.uuid === own.uuid) ? [{ ...own, usable: true }, ...list] : list;
        return all.map((place) => ({
            ...place,
            isOn: splits.length ? splits.some((one) => one.location === place.uuid) : place.uuid === own?.uuid,
            part: splits.find((one) => one.location === place.uuid)?.quantity ?? '',
        }));
    };

    place = (line, place) => place.usable && this.write(line.item, { place: { uuid: place.uuid, name: place.name }, splits: [], isSplitting: false });
    flipSplit = (line) => this.write(line.item, { isSplitting: !line.typed.isSplitting, splits: line.typed.isSplitting ? [] : (line.typed.splits ?? []) });

    setSplit = (line, place, event) => {
        const quantity = Math.max(0, parseInt(event.target.value, 10) || 0);
        const splits = (line.typed.splits ?? []).filter((one) => one.location !== place.uuid);
        this.write(line.item, { splits: quantity ? [...splits, { location: place.uuid, name: place.name, quantity }] : splits });
    };

    splitLeft = (line) => line.now - line.damaged - (line.typed.splits ?? []).reduce((sum, one) => sum + one.quantity, 0);

    get dockName() {
        return this.sheet?.docks.find((dock) => dock.uuid === this.head.dock_uuid)?.name ?? this.sheet?.places.receiving?.name ?? this.intl.t('pallet.ui.receiving.the-dock');
    }

    get tasks() {
        return this.open.filter((line) => line.now - line.damaged > 0 && !line.needs_check).length;
    }

    flipLater = () => {
        this.isLater = !this.isLater;
        this.isDirty = true;
    };

    setHead = (key, event) => {
        this.head = { ...this.head, [key]: event.target.value };
        this.isDirty = true;
    };

    /* ── Scanning ───────────────────────────────────────────────────────── */

    setScan = (element) => {
        this.input = element;
        element.focus({ preventScroll: true });
    };

    focusScan = () => requestAnimationFrame(() => this.input?.isConnected && this.input.focus({ preventScroll: true }));

    setMode = (mode) => {
        this.mode = mode;
        this.focusScan();
    };

    get matches() {
        const needle = this.code.trim().toLowerCase();
        return this.mode === 'type' && needle ? this.open.filter((line) => `${line.name} ${line.sku} ${line.supplier_sku ?? ''}`.toLowerCase().includes(needle)).slice(0, 6) : [];
    }

    pickMatch = (line) => {
        this.code = '';
        this.choose(line);
        requestAnimationFrame(() => {
            const field = document.getElementById(`pk-rcv-${line.item}`);
            field?.focus();
            field?.select();
        });
    };

    onKey = (event) => {
        const { key, target, metaKey, ctrlKey, altKey } = event;
        const isBusyField = target.closest?.('input,textarea,select,[contenteditable]') && target !== this.input;
        if (this.review || altKey || isBusyField || !this.input?.isConnected || this.flow.entries.length > 1) {
            return;
        }
        if ((metaKey || ctrlKey) && key.toLowerCase() === 'a' && !this.code) {
            event.preventDefault();
            this.takeAll();
        } else if (metaKey || ctrlKey) {
            return;
        } else if (key === 'Backspace' && !this.code && this.log.length) {
            event.preventDefault();
            const last = this.log.find((entry) => entry.units || entry.note);
            last && this.undo(last);
        } else if (target !== this.input && key.length === 1 && !target.closest?.('button,a')) {
            this.input.focus();
        }
    };

    note(entry) {
        this.log = [{ id: `${Date.now()}-${this.log.length}`, at: new Date().toISOString(), ...entry }, ...this.log];
        this.isDirty = true;
    }

    submit = async (event) => {
        event.preventDefault();
        const code = this.code.trim();
        if (!code) {
            return;
        }
        const found = await this.act('scan', () => this.api.get(`${this.path}/scan`, { code, current: this.current, note: this.head.delivery_note ? null : 1 }));
        if (!found) {
            return;
        }
        this.code = '';
        this.refused = null;
        this.hit(code, found);
        this.focusScan();
    };

    hit(code, found) {
        if (found.kind === 'delivery_note') {
            this.head = { ...this.head, delivery_note: found.value };
            return this.note({ code, name: this.intl.t('pallet.ui.receiving.delivery-note'), note: true });
        }
        if (found.kind === 'location' && this.line) {
            this.write(this.line.item, { place: { uuid: found.record.uuid, name: found.record.name }, splits: [], isSplitting: false });
            return this.note({ code, name: this.intl.t('pallet.ui.receiving.name-goes-to-place', { name: this.line.name, place: found.record.name }) });
        }
        if (found.kind !== 'line') {
            const message = found.message ?? this.intl.t('pallet.ui.receiving.scan-a-product-first');
            this.refused = { code, message };
            return this.note({ code, name: this.intl.t('pallet.ui.receiving.not-matched') });
        }
        const line = this.lines.find((one) => one.item === found.item);
        this.current = found.item;
        if (found.refused || (found.serial && line.serials.some((one) => one.serial === found.serial))) {
            this.refused = {
                code: found.serial,
                item: line.item,
                held: true,
                heldAt: found.held_at,
                message: found.refused ?? this.intl.t('pallet.ui.receiving.serial-is-on-this-receipt-already', { serial: found.serial }),
            };
            return this.note({ code, name: this.intl.t('pallet.ui.receiving.rejected-duplicate') });
        }
        if (line.is_done) {
            this.refused = { code, message: this.intl.t('pallet.ui.receiving.name-is-already-received-in-full', { name: line.name }) };
            return this.note({ code, name: this.intl.t('pallet.ui.receiving.rejected-received-in-full') });
        }
        if (line.serialized) {
            if (!found.serial) {
                this.refused = null;
                return this.note({ code, name: this.intl.t('pallet.ui.receiving.name-scan-its-serials', { name: line.name }) });
            }
            this.write(line.item, { serials: [...line.serials, { serial: found.serial, at: new Date().toISOString() }] });
            return this.note({ code, name: line.name, item: line.item, units: 1, serial: found.serial });
        }
        const more = Object.fromEntries(Object.entries({ lot: found.lot, expires: found.expires, made: found.made }).filter(([, value]) => value));
        const other = line.typed.lot && found.lot && line.typed.lot !== found.lot;
        if (other) {
            // a second lot of the same line
            const lots = line.typed.lots?.length ? line.typed.lots : [{ lot: line.typed.lot, made: line.typed.made ?? '', expires: line.typed.expires ?? '', quantity: line.now }];
            const had = lots.find((lot) => lot.lot === found.lot);
            const next = had
                ? lots.map((lot) => (lot === had ? { ...lot, quantity: lot.quantity + found.units } : lot))
                : [...lots, { lot: found.lot, made: found.made ?? '', expires: found.expires ?? '', quantity: found.units }];
            this.setUnits(line, line.now + found.units);
            this.write(line.item, { lots: next });
        } else {
            found.units && this.setUnits(line, line.now + found.units);
            this.write(line.item, more);
        }
        return this.note({ code, name: line.name, item: line.item, units: found.units, lot: other ? found.lot : null });
    }

    undo = (entry) => {
        const line = entry.item && this.lines.find((one) => one.item === entry.item);
        if (entry.note) {
            this.head = { ...this.head, delivery_note: '' };
        } else if (line && entry.serial) {
            this.write(line.item, { serials: line.serials.filter((one) => one.serial !== entry.serial) });
        } else if (line && entry.units) {
            const lots = (line.typed.lots ?? []).map((lot) => (lot.lot === entry.lot ? { ...lot, quantity: lot.quantity - entry.units } : lot)).filter((lot) => lot.quantity > 0);
            this.setUnits(line, Math.max(0, line.now - entry.units));
            entry.lot && this.write(line.item, { lots: lots.length > 1 ? lots : [] });
        }
        this.log = this.log.filter((one) => one !== entry);
    };

    /* ── Keeping, checking and posting ──────────────────────────────────── */

    get payload() {
        const { head } = this;
        return {
            ...head,
            arrived_at: head.arrived_at ? new Date(head.arrived_at).toISOString() : null,
            put_away_later: this.isLater,
            log: this.log,
            lines: this.counted.map((line) => ({
                item: line.item,
                quantity: line.now,
                lot: line.typed.lot || null,
                expires: line.typed.expires || null,
                made: line.typed.made || null,
                lots: line.typed.lots ?? [],
                serials: line.serials.map((one) => one.serial),
                location: line.typed.place?.uuid ?? line.location?.uuid ?? null,
                splits: line.typed.splits ?? [],
                damaged: line.damaged,
                damage: line.damaged ? { reason: line.typed.reason, action: line.typed.action, files: (line.typed.files ?? []).map((file) => file.uuid) } : null,
                missing: line.missing,
                refused: line.refusedUnits,
                refused_for: line.typed.refused_for ?? null,
                shelf: line.isShortLived ? line.typed.shelf : null,
                over: line.over ? line.typed.over : null,
                close_short: line.short && !line.isLate ? line.closes : Boolean(line.typed.close_short),
                note: line.typed.note ?? null,
                typed: line.typed,
            })),
        };
    }

    blind = async () => {
        await this.act('print', () => this.api.download(`${this.path}/blind-list`, {}, { fileName: 'receiving-list.pdf' }));
    };

    keep = async () => {
        const kept = await this.act('keep', () => this.api.put(this.path, this.payload));
        if (kept) {
            this.isDirty = false;
            this.api.changed('purchase-orders');
            this.flow.toast(this.intl.t('pallet.ui.receiving.number-is-kept-nothing-is-in', { number: kept.number }));
            this.args.close(kept);
        }
    };

    check = async () => {
        const review = await this.act('review', () => this.api.post(`${this.path}/review`, this.payload));
        if (review) {
            this.problems = review.problems;
            this.review = review.problems.length || review.confirm.length ? null : review;
        }
    };

    back = () => {
        this.review = null;
        this.focusScan();
    };

    get moves() {
        return this.review.movements.map((row) => {
            const { serials } = row;
            const lot =
                serials.length > 1 ? `${serials[0]} … ${serials.at(-1).slice(-4)}` : (serials[0] ?? ([row.lot, row.expires && this.f.date(row.expires)].filter(Boolean).join(' · ') || '—'));
            const state = {
                available: [this.intl.t('pallet.ui.receiving.available'), 'pk-ok'],
                quarantine: [this.intl.t('pallet.ui.receiving.quarantine-2'), 'pk-warn'],
                damaged: [this.intl.t('pallet.ui.receiving.damaged'), 'pk-crit'],
            }[row.state];
            return { ...row, lot, stateName: state[0], tone: state[1], location: row.location ?? (this.isLater ? this.dockName : this.intl.t('pallet.ui.receiving.unbinned')) };
        });
    }

    /** What posting means for the order, one line each. */
    get effects() {
        const { review } = this;
        const n = this.f.num;
        const units = review.open.map((one) => `${n(one.units)} × ${one.name}${one.at ? ` (${this.f.date(one.at)})` : ''}`).join(', ');
        const types = {
            damaged: this.intl.t('pallet.ui.receiving.damaged-2'),
            over: this.intl.t('pallet.ui.receiving.over'),
            missing: this.intl.t('pallet.ui.receiving.missing'),
            shelf_life: this.intl.t('pallet.ui.receiving.short-lived'),
        };
        const how = {
            return: this.intl.t('pallet.ui.receiving.return'),
            keep: this.intl.t('pallet.ui.receiving.kept-as-damaged'),
            write_off: this.intl.t('pallet.ui.receiving.written-off'),
            accepted: this.intl.t('pallet.ui.receiving.accepted'),
            refused: this.intl.t('pallet.ui.receiving.refused'),
            quarantine: this.intl.t('pallet.ui.receiving.quarantine'),
            use_first: this.intl.t('pallet.ui.receiving.use-first'),
        };
        const problems = review.discrepancies.map((one) => `${n(one.quantity)} × ${one.name} ${types[one.type]}${how[one.resolution] ? ` (${how[one.resolution]})` : ''}`).join(', ');
        const { lines, serials } = review.labels;
        return [
            {
                icon: 'clock',
                text:
                    review.next_status === 'received'
                        ? this.intl.t('pallet.ui.receiving.becomes-received-nothing-is-open')
                        : this.intl.t('pallet.ui.receiving.stays-partially-received-units', { units }),
            },
            review.closing.length && {
                icon: 'check',
                text: this.intl.t('pallet.ui.receiving.closes-short-units', { units: review.closing.map((one) => `${n(one.units)} × ${one.name}`).join(', ') }),
            },
            review.discrepancies.length && {
                icon: 'warning',
                text: this.intl.t('pallet.ui.receiving.records-count-discrepancies-problems', { count: review.discrepancies.length, problems }),
            },
            review.tasks && { icon: 'move', text: this.intl.t('pallet.ui.receiving.count-rows-wait-to-be-put', { count: review.tasks }) },
            { icon: 'tag', text: this.intl.t('pallet.ui.receiving.count-labels-to-print-lines-for', { count: lines + serials, lines, serials }) },
            review.unpriced.length && { icon: 'info', text: this.intl.t('pallet.ui.receiving.no-cost-for-names-so-their', { names: review.unpriced.join(', ') }) },
        ].filter(Boolean);
    }

    get stillOpen() {
        return this.review.open.reduce((sum, one) => sum + one.units, 0);
    }

    get openNames() {
        return this.review.open.map((one) => one.name).join(', ');
    }

    post = async () => {
        const receipt = await this.act('post', () => this.api.post(`${this.path}/post`, this.payload));
        if (!receipt) {
            return;
        }
        this.isDirty = false;
        this.api.changed('purchase-orders', 'stock', 'locations', 'products');
        const { api, flow } = this;
        const labels = { label: this.intl.t('pallet.ui.receiving.print-labels'), fn: () => printReceiptLabels({ api, flow }, [receipt]) };
        this.flow.toast({
            text: this.intl.t('pallet.ui.receiving.number-posted-units-units-in', { number: receipt.number, units: receipt.units }),
            action: receipt.labels ? labels : undefined,
        });
        this.args.close(receipt);
    };
}
