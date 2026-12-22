import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';

let lastKey = 0;

/**
 * The screen a counter works from: one location at a time, scan first. A scan adds one to a line, the pad types the
 * total. What is expected stays hidden unless somebody asks, and that is written down with their reason.
 */
export default class CycleCountCountComponent extends PkDocBase {
    icon = 'scan';
    topic = 'count-screen';
    listRoute = 'operations.cycle-counts';

    @tracked at = null;
    /** Figures not sent yet, by line: `{ [item]: 12 }`. */
    @tracked typed = {};
    /** Items found that the location does not list, by location. */
    @tracked extra = {};
    @tracked current = null;
    /** The pad starts a new number on a line it has just been moved to. */
    isFresh = true;

    async load() {
        const record = await this.read('record', () => this.api.get(`counts/${this.id}/screen`));
        if (record && !this.isDestroying && !this.at) {
            this.goNext(record);
        }
    }

    /** The screen's own answer, or the count itself once there is nothing left to count. */
    take(screen) {
        this.record = screen;
        this.api.changed('counts');
        if (!screen.locations.length || screen.locations.every((place) => place.done)) {
            const isOpen = ['counting', 'recount'].includes(screen.state) && screen.stage !== 'recount_pending';
            this.flow.toast({
                text: isOpen
                    ? this.intl.t('pallet.ui.counts.your-part-is-counted')
                    : screen.stage === 'recount_pending'
                      ? this.intl.t('pallet.ui.counts.counted-some-lines-need-another-look')
                      : this.intl.t('pallet.ui.counts.counted-it-is-ready-for-review'),
            });
            this.openRoute('operations.cycle-counts.details', screen.public_id);
            return;
        }
        this.goNext(screen);
    }

    close = () => this.openRoute('operations.cycle-counts.details', this.id);

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        const { record } = this;
        return record
            ? [
                  {
                      text: record.is_recount
                          ? this.intl.t('pallet.ui.counts.recount')
                          : this.isWaiting
                            ? this.intl.t('pallet.ui.counts.not-started')
                            : this.intl.t('pallet.ui.counts.counting'),
                      tone: 'pk-info',
                      dot: true,
                  },
                  ...(record.is_blind ? [{ text: this.intl.t('pallet.ui.counts.blind'), tone: 'pk-neu' }] : []),
              ]
            : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: record.warehouse.name },
                  ...(record.tasks.length ? [{ text: this.intl.t('pallet.ui.counts.aisle-names', { names: record.tasks.join(', ') }) }] : []),
                  ...(record.due_at ? [{ text: this.intl.t('pallet.ui.counts.due-at', { at: this.f.when(record.due_at) }) }] : []),
                  ...(record.only_mine ? [{ text: this.intl.t('pallet.ui.counts.your-part') }] : []),
              ]
            : [];
    }

    get isWaiting() {
        return ['planned', 'assigned'].includes(this.record?.state);
    }

    get isOver() {
        return Boolean(this.record) && !this.isWaiting && !this.record.locations.length;
    }

    get actions() {
        if (this.isWaiting) {
            return [{ label: this.intl.t('pallet.ui.counts.start-counting'), icon: 'play', primary: true, run: this.begin, disabled: Boolean(this.busy) }];
        }
        return this.place
            ? [
                  { label: this.intl.t('pallet.ui.counts.skip-location'), run: this.skip, disabled: Boolean(this.busy) || this.left < 2 },
                  {
                      label: this.left > 1 ? this.intl.t('pallet.ui.counts.next-location') : this.intl.t('pallet.ui.counts.finish'),
                      icon: this.left > 1 ? 'chevron-right' : 'check',
                      primary: true,
                      run: this.send,
                      disabled: Boolean(this.busy) || !this.isComplete,
                  },
              ]
            : [];
    }

    begin = async () => {
        const screen = await this.act('start', () => this.api.post(`counts/${this.id}/start`, {}));
        if (screen) {
            this.take(screen);
        }
    };

    /* ── Where ──────────────────────────────────────────────────────────── */

    keyOf = (place) => place.uuid ?? 'unbinned';

    nameOf = (place) => place?.name ?? this.intl.t('pallet.ui.counts.unbinned');

    get places() {
        return (this.record?.locations ?? []).map((place) => ({ ...place, key: this.keyOf(place), label: this.nameOf(place), isOn: this.keyOf(place) === this.at }));
    }

    get place() {
        return this.places.find((place) => place.isOn);
    }

    get left() {
        return this.places.filter((place) => !place.done).length;
    }

    get done() {
        return this.places.length - this.left;
    }

    get share() {
        return (this.done / Math.max(1, this.places.length)) * 100;
    }

    goNext(screen) {
        const list = screen.locations ?? [];
        const next = list.find((place) => !place.done) ?? list[0];
        this.go(next ? this.keyOf(next) : null, next);
    }

    go = (key, place = this.places.find((one) => one.key === key)) => {
        this.at = key;
        this.current = place?.items[0]?.uuid ?? null;
        this.isFresh = true;
        this.error = null;
    };

    /* ── What ───────────────────────────────────────────────────────────── */

    get items() {
        const { place } = this;
        if (!place) {
            return [];
        }
        return [
            ...place.items.map((item) => ({
                ...item,
                key: item.uuid,
                figure: item.uuid in this.typed ? this.typed[item.uuid] : item.count,
                barcodes: [item.variant_barcode ?? item.product.barcode, item.product.sku],
            })),
            ...(this.extra[place.key] ?? []).map((item) => ({ ...item, key: item.uuid, figure: this.typed[item.uuid] ?? null, isFound: true })),
        ].map((item) => ({ ...item, isOn: item.key === this.current, isCounted: item.figure !== null && item.figure !== undefined && item.figure !== '' }));
    }

    get line() {
        return this.items.find((item) => item.isOn);
    }

    get total() {
        return this.line?.isCounted ? this.f.num(this.line.figure) : '—';
    }

    get isComplete() {
        return this.items.every((item) => item.isCounted);
    }

    get unanswered() {
        return this.items.filter((item) => !item.isCounted).length;
    }

    choose = (item) => {
        this.current = item.key;
        this.isFresh = true;
    };

    put(field, key, value) {
        this[field] = { ...this[field], [key]: value };
    }

    setFigure = (item, event) => {
        this.current = item.key;
        this.put('typed', item.key, event.target.value === '' ? null : Math.max(0, parseInt(event.target.value, 10) || 0));
    };

    press = (digit) => {
        if (!this.line) {
            return;
        }
        const now = this.isFresh || !this.line.isCounted ? '' : String(this.line.figure);
        const next = digit === 'back' ? String(this.line.figure ?? '').slice(0, -1) : `${now}${digit}`.slice(0, 7);
        this.isFresh = false;
        this.put('typed', this.line.key, next === '' ? null : Number(next));
    };

    /** The pad's tick: on to the next line without a figure, or the next location. */
    tick = () => {
        const next = this.items.find((item) => !item.isCounted);
        if (next) {
            this.choose(next);
        } else {
            this.send();
        }
    };

    addFound = (product, patch = {}) => {
        if (!product || !this.place) {
            return null;
        }
        const made = { uuid: `found-${(lastKey += 1)}`, product, lot: '', variant_uuid: null, ...patch };
        this.put('extra', this.place.key, [...(this.extra[this.place.key] ?? []), made]);
        this.current = made.uuid;
        this.isFresh = true;
        return made;
    };

    pickFound = (product) => this.addFound(product);

    setLot = (item, event) =>
        this.put(
            'extra',
            this.place.key,
            this.extra[this.place.key].map((one) => (one.uuid === item.key ? { ...one, lot: event.target.value } : one))
        );

    dropFound = (item) => {
        this.put(
            'extra',
            this.place.key,
            this.extra[this.place.key].filter((one) => one.uuid !== item.key)
        );
        this.put('typed', item.key, null);
        this.current = this.place.items[0]?.uuid ?? null;
    };

    found = ({ kind, record }) => {
        if (kind === 'location') {
            const place = this.places.find((one) => one.uuid === record.uuid);
            if (!place) {
                return { text: this.intl.t('pallet.ui.counts.place-is-not-in-this-count', { place: record.name }), tone: 'pk-crit' };
            }
            this.go(place.key);
            return { text: this.intl.t('pallet.ui.counts.at-place', { place: place.label }), tone: 'pk-ok' };
        }
        const product = kind === 'product' ? record : record.product;
        if (!product || !['product', 'variant', 'lot'].includes(kind)) {
            return { text: this.intl.t('pallet.ui.counts.scan-a-location-a-product-or'), tone: 'pk-warn' };
        }
        if (!this.place) {
            return { text: this.intl.t('pallet.ui.counts.scan-a-location-first'), tone: 'pk-warn' };
        }
        const fits = this.items.filter(
            (item) => item.product.uuid === product.uuid && (kind !== 'variant' || item.variant_uuid === record.uuid) && (kind !== 'lot' || item.lot === record.name)
        );
        const line = fits.find((item) => item.isOn) ?? fits[0];
        const target = line ?? this.addFound(product, { lot: kind === 'lot' ? record.name : '', variant_uuid: kind === 'variant' ? record.uuid : null });
        const now = (Number(line?.figure) || 0) + 1;
        this.current = line?.key ?? target.uuid;
        this.put('typed', this.current, now);
        this.isFresh = true;
        return {
            text: line ? this.intl.t('pallet.ui.counts.n-name', { n: now, name: product.name }) : this.intl.t('pallet.ui.counts.not-listed-here-added'),
            tone: line ? 'pk-ok' : 'pk-warn',
        };
    };

    /* ── Sending ────────────────────────────────────────────────────────── */

    send = async () => {
        const { place, items } = this;
        const lines = items.map((item) =>
            item.isFound ? { product: item.product.uuid, variant: item.variant_uuid, lot: item.lot, quantity: item.figure } : { item: item.uuid, quantity: item.figure }
        );
        const screen = await this.act('send', () => this.api.post(`counts/${this.id}/record`, { location: place.uuid, lines }));
        if (screen && !this.isDestroying) {
            this.put('extra', place.key, []);
            this.take(screen);
        }
    };

    /** An empty location is counted by having been looked at. */
    isEmpty = () => this.send();

    skip = async () => {
        const screen = await this.act('skip', () => this.api.post(`counts/${this.id}/skip`, { location: this.place.uuid }));
        if (screen) {
            const at = this.at;
            this.record = screen;
            const next = screen.locations.find((place) => !place.done && this.keyOf(place) !== at);
            this.go(next ? this.keyOf(next) : at, next);
        }
    };

    reveal = () =>
        this.flow.dialog(
            'cycle-count/reveal',
            { id: this.id, place: this.place },
            {
                width: 460,
                label: this.intl.t('pallet.ui.counts.reveal-expected-quantities'),
                onClose: (screen) => {
                    if (screen) {
                        this.record = screen;
                    }
                },
            }
        );

    digits = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];
}
