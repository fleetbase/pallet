import LocationComponent, { tracked } from '../../utils/pk-location';
import { registerDestructor } from '@ember/destroyable';

const MOMENT = 350;

/**
 * Moves what is in a location to others of the same warehouse: `{ location, warehouse, to, quantity }`, where `to` and
 * `quantity` start it at part of the stock and one target. Merging (`bin-location/merge`) is this with everything going
 * to one location. Nothing is posted before the review.
 */
export default class BinLocationMoveComponent extends LocationComponent {
    @tracked body = null;
    @tracked lines = [];
    @tracked way = 'row';
    @tracked all = null;
    @tracked step = 0;
    @tracked dry = null;
    @tracked allow = [];
    @tracked room = null;
    @tracked scan = '';
    @tracked options = { holds: true, retire: this.isMerge };
    @tracked reason = '';
    #key = 0;
    #timer = null;

    constructor() {
        super(...arguments);
        this.load();
        registerDestructor(this, () => clearTimeout(this.#timer));
        this.args.guard?.(() =>
            this.step === 1
                ? {
                      title: this.intl.t('pallet.ui.locationflows.leave-without-moving'),
                      body: this.intl.t('pallet.ui.locationflows.nothing-has-been-moved-yet'),
                      accept: this.intl.t('pallet.ui.locationflows.leave'),
                      cancel: this.intl.t('pallet.ui.locationflows.stay'),
                      icon: 'warning',
                  }
                : null
        );
    }

    get ref() {
        return this.args.args.location;
    }

    get isMerge() {
        return false;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`bin-locations/${this.ref.uuid}/insight`));
        if (!body || this.isDestroying) {
            return;
        }
        const { to, quantity } = this.args.args;
        let left = quantity ?? Infinity;
        this.way = this.isMerge || to ? 'one' : 'row';
        this.all = to ?? null;
        this.lines = body.contents.map((row) => {
            const count = Math.max(0, Math.min(left, row.on_hand));
            left -= count;
            return { key: ++this.#key, inventory: row.uuid, row, quantity: count || row.on_hand, isOn: count > 0, to: to ?? null };
        });
        const { locations } = (await this.api.get('bin-locations/room', { near: this.ref.uuid, quantity: 1, limit: 5 }).catch(() => null)) ?? { locations: [] };
        if (this.isDestroying) {
            return;
        }
        this.room = locations;
        if (!to && !this.isMerge && body.contents.length) {
            await this.suggest();
        } else {
            this.check();
        }
    };

    get title() {
        return this.isMerge
            ? this.intl.t('pallet.ui.locationflows.merge-name-into-another', { name: this.ref.name })
            : this.intl.t('pallet.ui.locationflows.move-contents-of-name', { name: this.ref.name });
    }

    get sub() {
        const { location, contents } = this.body ?? {};
        return location
            ? [
                  this.zoneCode(location.zone),
                  this.intl.t('pallet.ui.locationflows.units-units-in-count-rows', { units: location.on_hand, count: contents.length }),
                  location.reserved && this.intl.t('pallet.ui.locationflows.count-reserved', { count: this.f.num(location.reserved) }),
              ]
                  .filter(Boolean)
                  .join(' · ')
            : '';
    }

    get steps() {
        return [this.intl.t('pallet.ui.locationflows.what-and-where'), this.intl.t('pallet.ui.locationflows.review'), this.intl.t('pallet.ui.locationflows.done')];
    }

    get ways() {
        return [
            { id: 'one', label: this.intl.t('pallet.ui.locationflows.one-location') },
            { id: 'split', label: this.intl.t('pallet.ui.locationflows.split-by-rule') },
            { id: 'row', label: this.intl.t('pallet.ui.locationflows.per-row') },
        ];
    }

    /* ── What goes where ────────────────────────────────────────────────── */

    get places() {
        return { warehouse: this.body.location.warehouse.public_id, sort: 'place' };
    }

    metaOfPlace = (row) =>
        row.capacity ? this.intl.t('pallet.ui.locationflows.count-free', { count: this.f.num(Math.max(0, row.capacity - row.on_hand)) }) : this.intl.t('pallet.ui.locationflows.no-capacity');

    goWay = (way) => {
        this.way = way;
        this.allow = [];
        if (way === 'one') {
            this.sendAll(this.all ?? this.lines.find((line) => line.to)?.to ?? null);
        } else if (way === 'split') {
            this.suggest();
        } else {
            this.check();
        }
    };

    /** Rows of the same stock become one again, so a new way starts from what is really here. */
    joined() {
        const wants = new Map();
        this.lines.filter((line) => line.isOn).forEach((line) => wants.set(line.inventory, (wants.get(line.inventory) ?? 0) + (Number(line.quantity) || 0)));
        return this.body.contents.map((row) => ({
            key: ++this.#key,
            inventory: row.uuid,
            row,
            quantity: wants.get(row.uuid) || row.on_hand,
            isOn: !wants.size || wants.has(row.uuid),
            to: null,
        }));
    }

    sendAll = (to) => {
        this.all = to;
        this.lines = this.joined().map((line) => ({ ...line, to }));
        this.check();
    };

    /** Where each row could go by the warehouse's put-away rules, split where one location does not have the room. */
    suggest = async () => {
        const lines = this.joined();
        const plan = await this.act('suggest', () =>
            this.api.post(`bin-locations/${this.ref.uuid}/plan`, { rows: lines.filter((line) => line.isOn).map(({ inventory, quantity }) => ({ inventory, quantity })) })
        );
        if (plan) {
            this.lines = lines.flatMap((line) => {
                const parts = plan.lines.filter((part) => part.inventory === line.inventory);
                return line.isOn && parts.length ? parts.map((part) => ({ ...line, key: ++this.#key, quantity: part.quantity, to: part.to, why: part.why })) : [line];
            });
            this.check();
        }
    };

    change(key, values) {
        this.lines = this.lines.map((line) => (line.key === key ? { ...line, ...values } : line));
        this.allow = [];
        this.check();
    }

    toggleLine = (line) => this.change(line.key, { isOn: !line.isOn });
    setQuantity = (line, event) => this.change(line.key, { quantity: event.target.value === '' ? null : parseInt(event.target.value, 10) });
    setTo = (line, to) => this.change(line.key, { to, why: null });

    get isEvery() {
        return this.lines.length > 0 && this.lines.every((line) => line.isOn);
    }

    toggleAll = () => {
        const isOn = !this.isEvery;
        this.lines = this.lines.map((line) => ({ ...line, isOn }));
        this.check();
    };

    /** A scanned or typed code goes to the first row that still needs a place, or to all in one-location mode. */
    scanned = async (event) => {
        if (event.key !== 'Enter' || !this.scan.trim()) {
            return;
        }
        event.preventDefault();
        const code = this.scan.trim();
        const body = await this.act('scan', () => this.api.get('bin-locations/table', { ...this.places, query: code, limit: 10 }));
        const found = body?.data.find((row) => [row.name, row.barcode].some((value) => value?.toLowerCase() === code.toLowerCase()));
        if (!found) {
            this.error ??= this.intl.t('pallet.ui.locationflows.there-is-no-location-code-in', { code });
            return;
        }
        this.scan = '';
        this.use(found);
    };

    use = (place) => {
        if (this.way === 'one') {
            this.sendAll(place);
            return;
        }
        const line = this.chosen.find((one) => !one.to) ?? this.chosen.find((one) => this.problems.some((problem) => problem.line.key === one.key)) ?? this.chosen[0];
        if (line) {
            this.setTo(line, place);
        }
    };

    get chosen() {
        return this.lines.filter((line) => line.isOn);
    }

    get rows() {
        return this.chosen.map((line) => ({ inventory: line.inventory, to: line.to?.uuid, quantity: line.quantity }));
    }

    /* ── Would it work ──────────────────────────────────────────────────── */

    /** What is wrong before asking the server. */
    get missing() {
        const { chosen } = this;
        if (!chosen.length) {
            return this.intl.t('pallet.ui.locationflows.choose-at-least-one-row');
        }
        if (chosen.some((line) => !line.quantity || line.quantity <= 0)) {
            return this.intl.t('pallet.ui.locationflows.enter-how-many-of-each-row');
        }
        const over = this.body.contents.find((row) => chosen.filter((line) => line.inventory === row.uuid).reduce((sum, line) => sum + line.quantity, 0) > row.on_hand);
        if (over) {
            return this.intl.t('pallet.ui.locationflows.there-are-only-count-of-name', { count: over.on_hand, name: over.product });
        }
        return chosen.some((line) => !line.to) ? this.intl.t('pallet.ui.locationflows.choose-a-location-for-every-row') : null;
    }

    check() {
        clearTimeout(this.#timer);
        this.error = null;
        if (!this.body || this.missing) {
            this.dry = null;
            return;
        }
        this.#timer = setTimeout(async () => {
            if (this.isDestroying || this.missing) {
                return;
            }
            const keys = this.chosen.map((line) => line.key);
            this.loadError = null;
            this.dry = null;
            await this.read('dry', async () => ({ ...(await this.api.post(`bin-locations/${this.ref.uuid}/move`, { ...this.input, dry_run: true })), keys }));
        }, MOMENT);
    }

    get input() {
        return { rows: this.rows, move_reservations: this.options.holds, allow: this.allow, reason: this.reason || null };
    }

    /** What each location would hold after the rows up to and including this one, as each row of the try is worked out alone. */
    get running() {
        const there = {};
        return new Map(
            this.chosen.map((line, at) => {
                const row = this.dry?.rows[at];
                const id = line.to?.uuid;
                there[id] = (there[id] ?? row?.to_before ?? 0) + (Number(line.quantity) || 0);
                return [line.key, { after: there[id], capacity: row?.capacity ?? 0, before: row?.to_before ?? 0 }];
            })
        );
    }

    get problems() {
        const { running, units } = this;
        const sums = {};
        this.chosen.forEach((line) => (sums[line.to?.uuid] = (sums[line.to?.uuid] ?? 0) + (Number(line.quantity) || 0)));
        return (this.dry?.issues ?? [])
            .map((issue) => ({ ...issue, line: this.lines.find((line) => line.key === this.dry.keys[issue.line]) }))
            .filter((issue) => issue.line)
            .map((issue) => {
                const { line, kind } = issue;
                const taken = this.chosen.map((one) => one.to?.uuid);
                const needs = this.way === 'one' ? units : line.quantity;
                const other = ['full', 'mixed', 'blocked'].includes(kind) ? (this.room ?? []).find((place) => !taken.includes(place.uuid) && place.free >= needs) : null;
                const { capacity, before } = running.get(line.key) ?? {};
                const message =
                    kind === 'full' && capacity
                        ? this.intl.t('pallet.ui.locationflows.name-has-room-for-room-and', {
                              name: line.to.name,
                              room: this.f.num(Math.max(0, capacity - before)),
                              count: this.f.num(sums[line.to.uuid]),
                          })
                        : issue.message;
                return { ...issue, message, other, canSplit: kind === 'full', isStop: issue.level === 'stop', tone: issue.level === 'stop' ? 'pk-crit' : 'pk-warn' };
            });
    }

    sendTo = (problem) => (this.way === 'one' ? this.sendAll(problem.other) : this.setTo(problem.line, problem.other));
    accept = (problem) => {
        this.allow = [...new Set([...this.allow, problem.kind])];
        this.check();
    };

    /** Keeps what fits where it was going and looks for room for the rest. */
    split = async (problem) => {
        const { line } = problem;
        if (this.way === 'one') {
            this.goWay('split');
            return;
        }
        const index = this.dry.keys.indexOf(line.key);
        const row = this.dry.rows[index];
        const before = this.chosen
            .filter((one) => one.key !== line.key && one.to?.uuid === line.to.uuid && this.dry.keys.indexOf(one.key) < index)
            .reduce((sum, one) => sum + one.quantity, 0);
        const fits = Math.max(0, Math.floor((row.capacity ?? 0) - row.to_before - before));
        const rest = line.quantity - fits;
        const taken = this.chosen.map((one) => one.to?.uuid).filter(Boolean);
        const body = await this.act('split', () => this.api.get('bin-locations/room', { near: this.ref.uuid, quantity: rest, except: taken, limit: 1 }));
        const to = body?.locations[0] ?? null;
        this.lines = this.lines.flatMap((one) =>
            one.key !== line.key ? [one] : [...(fits ? [{ ...one, quantity: fits }] : []), { ...one, key: ++this.#key, quantity: rest, to, why: null }]
        );
        this.check();
    };

    get shown() {
        return this.lines.map((line) => {
            const at = this.dry?.keys.indexOf(line.key) ?? -1;
            const row = at >= 0 ? this.dry.rows[at] : null;
            const issue = this.problems.find((problem) => problem.line.key === line.key);
            return {
                ...line,
                isBad: Boolean(issue?.isStop),
                fit:
                    !line.isOn || !line.to
                        ? null
                        : issue
                          ? issue.kind === 'full'
                              ? this.intl.t('pallet.ui.locationflows.too-little-room')
                              : this.intl.t('pallet.ui.locationflows.see-below')
                          : row
                            ? row.capacity
                                ? this.intl.t('pallet.ui.locationflows.fits-count-left', { count: this.f.num(Math.max(0, row.capacity - this.running.get(line.key).after)) })
                                : this.intl.t('pallet.ui.locationflows.no-capacity-set')
                            : null,
                isOdd: Boolean(issue),
            };
        });
    }

    get targets() {
        return (this.room ?? []).map((place) => ({
            ...place,
            why: [
                place.empty ? this.intl.t('pallet.ui.locationflows.empty') : this.intl.t('pallet.ui.locationflows.has-room'),
                place.same_aisle ? this.intl.t('pallet.ui.locationflows.same-aisle') : place.same_zone ? this.intl.t('pallet.ui.locationflows.same-zone') : null,
            ]
                .filter(Boolean)
                .join(', '),
            distance:
                place.racks === null
                    ? place.same_zone
                        ? this.intl.t('pallet.ui.locationflows.same-zone-2')
                        : (place.zone ?? '—')
                    : place.racks === 0
                      ? this.intl.t('pallet.ui.locationflows.same-rack')
                      : this.intl.t('pallet.ui.locationflows.count-racks', { count: place.racks }),
        }));
    }

    flip = (key) => {
        this.options = { ...this.options, [key]: !this.options[key] };
        this.check();
    };

    get units() {
        return this.chosen.reduce((sum, line) => sum + (Number(line.quantity) || 0), 0);
    }

    get isAll() {
        return Boolean(this.body) && this.units === this.body.location.on_hand;
    }

    get isReady() {
        return Boolean(this.dry) && !this.problems.length && !this.missing;
    }

    review = () => {
        this.step = 1;
    };

    back = () => {
        this.step = 0;
        this.error = null;
    };

    /* ── The review ─────────────────────────────────────────────────────── */

    get toNames() {
        return [...new Set(this.chosen.map((line) => line.to.name))];
    }

    get retires() {
        return this.options.retire && this.isAll;
    }

    get figures() {
        const { on_hand } = this.body.location;
        const follows = this.follows;
        const names = this.toNames;
        return [
            { label: this.intl.t('pallet.ui.locationflows.moving'), value: this.f.num(this.units), note: this.intl.t('pallet.ui.locationflows.count-rows', { count: this.chosen.length }) },
            { label: this.intl.t('pallet.ui.locationflows.from'), value: this.ref.name, note: `${this.f.num(on_hand)} → ${this.f.num(on_hand - this.units)}` },
            {
                label: this.intl.t('pallet.ui.locationflows.to-2'),
                value: names.length === 1 ? names[0] : this.intl.t('pallet.ui.locationflows.count-locations-2', { count: names.length }),
                note: names.length === 1 ? '' : names.slice(0, 3).join(', '),
            },
            {
                label: this.intl.t('pallet.ui.locationflows.reservations'),
                value: follows.length,
                note: follows.length
                    ? this.options.holds
                        ? this.intl.t('pallet.ui.locationflows.move-along')
                        : this.intl.t('pallet.ui.locationflows.stay-here-2')
                    : this.intl.t('pallet.ui.locationflows.none-2'),
            },
            {
                label: this.intl.t('pallet.ui.locationflows.ledger-rows'),
                value: this.chosen.length * 2,
                note: this.intl.t('pallet.ui.locationflows.count-out-count-in', { count: this.chosen.length }),
            },
        ];
    }

    get moves() {
        let here = this.body.location.on_hand;
        const there = {};
        return this.chosen.map((line, at) => {
            const row = this.dry.rows[at];
            const from = here;
            here -= line.quantity;
            const to = there[line.to.uuid] ?? row.to_before;
            there[line.to.uuid] = to + line.quantity;
            return {
                key: line.key,
                product: line.row.product,
                variant: line.row.variant,
                lot: line.row.lot,
                from: this.ref.name,
                to: line.to.name,
                quantity: line.quantity,
                was: from,
                is: here,
                toWas: to,
                toIs: to + line.quantity,
            };
        });
    }

    get follows() {
        const chosen = this.chosen.map((line) => line.inventory);
        return (this.dry?.follows.reservations ?? []).filter((hold) => chosen.includes(hold.inventory));
    }

    placesOf(inventory) {
        return [...new Set(this.chosen.filter((line) => line.inventory === inventory).map((line) => line.to.name))].join(', ');
    }

    get after() {
        const from = this.ref.name;
        const isAllOf = (inventory) =>
            this.chosen.filter((line) => line.inventory === inventory).reduce((sum, line) => sum + line.quantity, 0) >=
            (this.body.contents.find((row) => row.uuid === inventory)?.on_hand ?? 0);
        return [
            ...this.follows.map((hold) => ({
                what: hold.order ? this.intl.t('pallet.ui.locationflows.reservation-order', { order: hold.order }) : this.intl.t('pallet.ui.locationflows.reservation'),
                before: this.intl.t('pallet.ui.locationflows.count-product-in-name', { count: hold.quantity, product: hold.product, name: from }),
                after: !this.options.holds
                    ? this.intl.t('pallet.ui.locationflows.stays-in-name', { name: from })
                    : isAllOf(hold.inventory)
                      ? this.intl.t('pallet.ui.locationflows.count-product-in-name', { count: hold.quantity, product: hold.product, name: this.placesOf(hold.inventory) })
                      : this.intl.t('pallet.ui.locationflows.moves-if-it-fits-in-what'),
            })),
            ...(this.dry.follows.picks ?? []).map((pick) => ({
                what: this.intl.t('pallet.ui.locationflows.open-pick-line-list', { list: pick.number }),
                before: this.intl.t('pallet.ui.locationflows.from-name', { name: from }),
                after: isAllOf(pick.inventory)
                    ? this.intl.t('pallet.ui.locationflows.from-name', { name: this.placesOf(pick.inventory) })
                    : this.intl.t('pallet.ui.locationflows.follows-its-reservation'),
            })),
            ...(this.dry.counts ?? []).map((count) => ({
                what: this.intl.t('pallet.ui.locationflows.open-count-number', { number: count.number }),
                before: this.intl.t('pallet.ui.locationflows.expects-this-stock-here'),
                after: this.intl.t('pallet.ui.locationflows.shows-a-difference-count-after-the'),
            })),
            {
                what: this.intl.t('pallet.ui.locationflows.warehouse-on-hand'),
                before: this.f.num(this.dry.warehouse_on_hand),
                after: this.intl.t('pallet.ui.locationflows.count-no-change', { count: this.f.num(this.dry.warehouse_on_hand) }),
            },
            ...(this.retires ? [{ what: this.ref.name, before: this.stateName(this.body.location.state), after: this.intl.t('pallet.ui.locationflows.retired-once-it-is-empty') }] : []),
        ];
    }

    get pickers() {
        return (this.dry?.follows.picks ?? []).filter((pick) => pick.picker && pick.status === 'in_progress');
    }

    post = async () => {
        const done = await this.act('post', () =>
            this.api.post(`bin-locations/${this.ref.uuid}/move`, {
                ...this.input,
                ...(this.retires
                    ? {
                          finish: {
                              action: 'retire',
                              reason: this.isMerge
                                  ? this.intl.t('pallet.ui.locationflows.merged-into-names', { names: this.toNames.join(', ') })
                                  : this.intl.t('pallet.ui.locationflows.emptied'),
                          },
                      }
                    : {}),
            })
        );
        if (!done) {
            return;
        }
        const { name } = this.ref;
        this.api.changed('reservations', 'picks');
        this.told(
            this.retires
                ? this.intl.t('pallet.ui.locationflows.count-moved-out-of-name-and', { count: this.f.num(done.moved), name })
                : this.intl.t('pallet.ui.locationflows.count-moved-out-of-name', { count: this.f.num(done.moved), name }),
            done.change_set
        );
        this.args.close({
            units: done.moved,
            isEmpty: this.isAll,
            finished: done.finished,
            from: this.ref,
            to: [...new Map(this.chosen.map((line) => [line.to.uuid, line.to])).values()],
            ledger: done.ledger,
            change_set: done.change_set,
        });
    };
}
