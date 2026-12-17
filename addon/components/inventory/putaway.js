import PkComponent, { tracked } from '../../utils/pk-component';
import { printLocationLabels } from '../../utils/pk-open';

/**
 * Puts received stock where it belongs, scan by scan: the item, then the location, then the next item. A window of its
 * own with everything that waits, or a sheet about one row. `@args`: `{ row, warehouse }`.
 */
export default class InventoryPutawayComponent extends PkComponent {
    @tracked queue = null;
    @tracked house = this.args.args?.warehouse?.uuid ?? this.args.args?.row?.warehouse?.uuid ?? null;
    @tracked row = null;
    @tracked offer = null;
    @tracked quantity = 0;
    @tracked splits = [];
    @tracked allowed = [];
    /** A location or code that cannot be used, and why: `{ name, message }`. */
    @tracked refused = null;
    @tracked done = null;
    @tracked code = '';
    @tracked skipped = [];

    constructor() {
        super(...arguments);
        this.load().then(() => !this.isDestroying && this.only && this.choose({ uuid: this.only }));
        this.listen(['stock', 'locations'], () => this.load());
        window.addEventListener('keydown', this.onKey);
        this.args.guard?.(() =>
            this.splits.length
                ? {
                      title: this.intl.t('pallet.ui.moves.leave-without-putting-it-away'),
                      body: this.intl.t('pallet.ui.moves.the-locations-you-scanned-are-not'),
                      accept: this.intl.t('pallet.ui.moves.leave'),
                      cancel: this.intl.t('pallet.ui.moves.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    willDestroy() {
        super.willDestroy(...arguments);
        window.removeEventListener('keydown', this.onKey);
    }

    /** The one row the sheet was opened for. */
    get only() {
        return this.args.args?.row?.uuid ?? null;
    }

    load = () => this.read('queue', () => this.api.get('inventories/put-away-queue', { warehouse: this.house }));

    goHouse = (uuid) => {
        this.house = uuid;
        this.clear();
        this.load();
    };

    get houses() {
        return (this.queue?.warehouses ?? []).filter((house) => house.waiting || house.uuid === this.house);
    }

    get waiting() {
        return this.queue?.rows ?? [];
    }

    get units() {
        return this.waiting.reduce((sum, row) => sum + row.quantity, 0);
    }

    get oldest() {
        return this.waiting[0]?.days ?? 0;
    }

    get upNext() {
        return this.waiting.find((row) => row.available > 0 && !this.skipped.includes(row.uuid)) ?? null;
    }

    /* ── The item ───────────────────────────────────────────────────────── */

    choose = async (row) => {
        const offer = await this.act('choose', () => this.api.get(`inventories/${row.uuid}/suggest-location`));
        if (offer) {
            this.offer = offer;
            this.row = offer.row;
            this.quantity = offer.row.available;
            this.splits = [];
            this.allowed = [];
            this.refused = null;
            this.done = null;
            this.focusScan();
        }
    };

    clear = () => {
        this.row = null;
        this.offer = null;
        this.splits = [];
        this.allowed = [];
        this.refused = null;
        this.error = null;
        this.code = '';
    };

    skip = (row) => {
        this.skipped = [...this.skipped, row.uuid];
    };

    setQuantity = async (event) => {
        const most = this.row.available;
        this.quantity = Math.min(most, Math.max(1, parseInt(event.target.value, 10) || 1));
        this.splits = [];
        this.read('offer', () => this.api.get(`inventories/${this.row.uuid}/suggest-location`, { quantity: this.quantity }));
    };

    get placed() {
        return this.splits.reduce((sum, split) => sum + split.quantity, 0);
    }

    get left() {
        return this.quantity - this.placed;
    }

    /* ── Scanning ───────────────────────────────────────────────────────── */

    setScan = (element) => {
        this.input = element;
        element.focus({ preventScroll: true });
    };

    focusScan = () => requestAnimationFrame(() => this.input?.focus({ preventScroll: true }));
    setCount = (element) => {
        this.count = element;
    };

    /** A scan anywhere in this window lands in the scan field; F2 types, Esc clears, Q goes to the quantity. */
    onKey = (event) => {
        const { key, target, metaKey, ctrlKey, altKey } = event;
        const isTop = this.args.close ? true : !this.flow.entries.length;
        if (metaKey || ctrlKey || altKey || !isTop || !this.input?.isConnected || this.input.offsetParent === null) {
            return;
        }
        if (key === 'F2') {
            event.preventDefault();
            this.input.select();
            this.input.focus();
        } else if (target === this.input) {
            if (key === 'Escape' && (this.code || this.row) && !this.only) {
                event.preventDefault();
                event.stopPropagation();
                this.code ? (this.code = '') : this.clear();
            }
        } else if (!target.closest?.('input,textarea,select,[contenteditable],button') && key.length === 1) {
            if (key.toLowerCase() === 'q' && this.count) {
                event.preventDefault();
                this.count.focus();
                this.count.select();
            } else {
                this.input.focus();
            }
        }
    };

    submit = async (event) => {
        event.preventDefault();
        const code = this.code.trim();
        if (!code) {
            if (this.row && this.splits.length && !this.left) {
                this.post();
            }
            return;
        }
        const found = await this.act('scan', () => this.api.get('scan', { code, warehouse: this.row?.warehouse_uuid ?? this.house }));
        if (!found) {
            return;
        }
        this.code = '';
        this.refused = null;
        const { kind, record } = found;
        if (!record) {
            this.refused = { name: code, message: found.message };
        } else if (kind === 'location') {
            if (this.row) {
                await this.place(record);
            } else {
                this.refused = { name: record.name, message: this.intl.t('pallet.ui.moves.that-is-a-location-scan-the') };
            }
        } else {
            const row = this.waiting.find(
                (one) =>
                    (kind === 'stock' && one.uuid === record.uuid) ||
                    (kind === 'product' && one.product_uuid === record.uuid) ||
                    (kind === 'variant' && one.sku === record.sku) ||
                    (kind === 'lot' && one.lot === record.name && one.product_uuid === record.product.uuid)
            );
            if (row) {
                await this.choose(row);
            } else {
                this.refused = { name: record.name ?? code, message: this.intl.t('pallet.ui.moves.nothing-of-that-waits-to-be') };
            }
        }
        this.focusScan();
    };

    /** Puts what is left in this location, as much of it as fits. */
    place = async (place) => {
        const already = this.splits.find((split) => split.uuid === place.uuid);
        const left = this.left + (already?.quantity ?? 0);
        if (left <= 0) {
            this.refused = { name: place.name, message: this.intl.t('pallet.ui.moves.all-count-units-already-have-a', { count: this.quantity }) };
            return;
        }
        const look = await this.act('place', () => this.api.get(`inventories/${this.row.uuid}/check-location`, { to: place.uuid, quantity: left }));
        if (!look) {
            return;
        }
        const { location, issues } = look;
        const isFull = issues.some((issue) => issue.kind === 'full');
        const stop = issues.find((issue) => issue.level === 'stop' && issue.kind !== 'full');
        if (stop || (isFull && location.free < 1)) {
            this.refused = { name: location?.name ?? place.name, message: (stop ?? issues[0]).message };
            return;
        }
        this.refused = null;
        const split = { ...location, quantity: isFull ? Math.floor(location.free) : left, issues: issues.filter((issue) => issue.kind !== 'full') };
        this.splits = already ? this.splits.map((one) => (one.uuid === split.uuid ? split : one)) : [...this.splits, split];
    };

    use = async (place) => {
        await this.place(place);
        this.focusScan();
    };

    unplace = (split) => {
        this.splits = this.splits.filter((one) => one !== split);
    };

    setSplit = (split, event) => {
        const others = this.placed - split.quantity;
        const quantity = Math.min(this.quantity - others, Math.max(1, parseInt(event.target.value, 10) || 1));
        this.splits = this.splits.map((one) => (one.uuid === split.uuid ? { ...one, quantity } : one));
    };

    fillOf = (split) => Math.round(((split.load + split.quantity) / split.capacity) * 100);
    fillTone = (split) => (this.fillOf(split) > 100 ? 'pk-crit' : this.fillOf(split) > 90 ? 'pk-warn' : '');

    /** What has to be said yes to before it can be posted. */
    get asks() {
        return this.splits.flatMap((split) => split.issues).filter((issue) => !this.allowed.includes(issue.kind));
    }

    allow = (issue) => {
        this.allowed = [...this.allowed, issue.kind];
    };

    get suggestion() {
        return this.splits.length ? null : this.offer?.best;
    }

    get others() {
        const taken = [this.suggestion?.uuid, ...this.splits.map((split) => split.uuid)];
        return (this.offer?.others ?? []).filter((place) => !taken.includes(place.uuid));
    }

    get isReady() {
        return this.splits.length > 0 && !this.left && !this.asks.length;
    }

    get places() {
        return this.splits.map((split) => `${this.f.num(split.quantity)} → ${split.name}`).join(', ');
    }

    /* ── Posting ────────────────────────────────────────────────────────── */

    post = async () => {
        if (!this.isReady) {
            return;
        }
        const { row, splits, allowed, places } = this;
        const answer = await this.act('post', () =>
            this.api.post(`inventories/${row.uuid}/put-away`, { splits: splits.map((split) => ({ bin_location: split.uuid, quantity: split.quantity })), allow: [...allowed, 'full'] })
        );
        if (!answer) {
            return;
        }
        this.clear();
        this.done = { ...answer, row, places, splits };
        this.api.changed('stock', 'locations');
        if (this.only) {
            this.flow.toast({
                text: this.intl.t('pallet.ui.moves.put-away-count-name-places', { count: this.f.num(answer.moved), name: row.product, places }),
                action: { label: this.intl.t('pallet.ui.moves.undo'), fn: this.undoer(answer.change_set.id) },
            });
            this.args.close(answer);
        }
        this.focusScan();
    };

    /** Works after the sheet is gone, so it holds on to what it needs. */
    undoer(id) {
        const { api, flow } = this;
        const text = this.intl.t('pallet.ui.moves.put-back-as-it-was');
        return async () => {
            try {
                await api.post(`change-sets/${id}/undo`);
                api.changed('stock', 'locations');
                flow.toast({ text });
                return true;
            } catch (error) {
                flow.toast({ text: api.message(error), tone: 'crit' });
                return false;
            }
        };
    }

    undo = async () => {
        if (await this.undoer(this.done.change_set.id)()) {
            this.done = null;
        }
    };

    print = () => printLocationLabels(this.flow, { warehouse: { uuid: this.done.row.warehouse_uuid, name: this.done.row.warehouse }, locations: this.done.splits });
}
