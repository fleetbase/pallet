import PkDocBase from '../../utils/pk-doc';
import FulfilWords from '../../utils/fulfil-words';
import { tracked } from '@glimmer/tracking';
import { shortPick, handOverPicks } from '../../utils/pk-open';

/** How long a lone S or K waits before it counts as a shortcut: a scanner sends its next letter much sooner. */
const LONE = 350;

/**
 * The screen a list is walked from: scan the location, scan the product, confirm the quantity. A wrong scan stops its
 * step, says where the thing belongs and records nothing.
 */
export default class PickListPickComponent extends PkDocBase {
    icon = 'scan';
    topic = 'pick-screen';
    listRoute = 'operations.pick-lists';
    words = new FulfilWords(this.intl);

    @tracked at = null;
    @tracked code = '';
    /** What the last scan came to when it was not the right one. */
    @tracked wrong = null;
    @tracked quantity = null;
    @tracked scanned = 0;
    /** What completing the list came to. */
    @tracked summary = null;

    #lone = null;

    async load() {
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`picking/lists/${this.id}`));
        if (!record || this.isDestroying) {
            return;
        }
        if (['done', 'short'].includes(record.state) && record.completed_at) {
            this.read('summary', () => this.api.get(`picking/lists/${this.id}/summary`));
        } else if (!this.at) {
            this.goNext(record);
        }
    }

    take(record) {
        this.record = record;
        this.api.changed('picks', 'waves');
        this.goNext(record);
    }

    get isOver() {
        return Boolean(this.summary);
    }

    get isWaiting() {
        return ['to_pick', 'paused'].includes(this.record?.state);
    }

    get isEmpty() {
        return ['empty', 'cancelled'].includes(this.record?.state);
    }

    get title() {
        return this.record ? this.intl.t('pallet.ui.fulfil.pick-number', { number: this.record.number }) : '';
    }

    get badges() {
        return this.record ? [this.words.list(this.record)] : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: this.intl.t('pallet.ui.fulfil.focused') },
                  { text: this.f.text(record.warehouse?.name) },
                  ...(record.zone ? [{ text: this.intl.t('pallet.ui.fulfil.zone-zone', { zone: record.zone.code }) }] : []),
                  ...(record.picker ? [{ text: record.picker.name }] : []),
              ]
            : [];
    }

    close = () => this.openRoute('operations.pick-lists.details', this.id);

    begin = async () => {
        const record = await this.act('start', () => this.api.post(`picking/lists/${this.id}/start`));
        if (record) {
            this.take(record);
        }
    };

    /* ── Where in the route ─────────────────────────────────────────────── */

    get stops() {
        return (this.record?.route ?? []).map((stop) => ({ ...stop, isOn: stop.uuid === this.at, isAsked: stop.state === 'asked' }));
    }

    get here() {
        return this.stops.find((stop) => stop.isOn);
    }

    get left() {
        return this.stops.filter((stop) => !stop.is_done && !stop.isAsked);
    }

    get waiting() {
        return this.stops.filter((stop) => stop.isAsked);
    }

    get canFinish() {
        return this.stops.length > 0 && this.stops.every((stop) => stop.is_done);
    }

    get share() {
        return this.record?.units ? (this.record.picked / this.record.units) * 100 : 0;
    }

    goNext(record) {
        const open = record.route.filter((stop) => !stop.is_done && stop.state !== 'asked');
        // a skipped stop comes round again once the others are done
        const next = open.find((stop) => !stop.is_skipped) ?? open[0];
        this.go(next?.uuid ?? null);
    }

    go = (uuid) => {
        this.at = uuid;
        this.wrong = null;
        this.quantity = null;
        this.scanned = 0;
        this.code = '';
        this.error = null;
    };

    goStop = (stop) => !stop.is_done && !stop.isAsked && this.go(stop.uuid);

    /* ── This stop ──────────────────────────────────────────────────────── */

    get isLocated() {
        return !this.here?.location || Boolean(this.here.located_at);
    }

    get isScanned() {
        return Boolean(this.here?.scanned_at);
    }

    get units() {
        return this.quantity ?? this.here?.quantity ?? 0;
    }

    get steps() {
        const { here: stop, wrong, isLocated, isScanned } = this;
        const isAtPlace = wrong && ['wrong_location', 'location_first'].includes(wrong.result);
        return {
            location: { isDone: isLocated && !isAtPlace, isOn: !isLocated && !wrong, isWrong: Boolean(isAtPlace) },
            product: { isDone: isScanned && !wrong, isOn: isLocated && !isScanned && !wrong, isWrong: Boolean(wrong) && !isAtPlace },
            quantity: { isOn: isLocated && isScanned && !wrong, isBlank: Boolean(wrong) },
            locationText: !stop?.location
                ? this.intl.t('pallet.ui.fulfil.no-location-these-units-are-unbinned')
                : stop.located_at
                  ? this.intl.t('pallet.ui.fulfil.place-scanned-at', { place: stop.location.name, at: this.f.time(stop.located_at) })
                  : this.intl.t('pallet.ui.fulfil.waiting-for-a-scan'),
        };
    }

    get canPick() {
        return Boolean(this.here) && this.isLocated && this.isScanned && !this.wrong && this.units > 0 && this.units <= this.here.quantity && !this.busy;
    }

    get isLess() {
        return this.units < (this.here?.quantity ?? 0);
    }

    get hint() {
        return this.isLocated ? this.intl.t('pallet.ui.fulfil.scan-product-or-lot-barcode') : this.intl.t('pallet.ui.fulfil.scan-the-location');
    }

    /** What the wrong scan was, and what this stop wants, for the step it stopped. */
    get told() {
        const { wrong } = this;
        if (!wrong) {
            return null;
        }
        const { scanned = {}, wants } = wrong;
        const thing = [scanned.sku ?? scanned.name, scanned.lot && this.intl.t('pallet.ui.fulfil.lot-lot', { lot: scanned.lot })].filter(Boolean).join(' ');
        return {
            wrong_location: {
                lead: this.intl.t('pallet.ui.fulfil.wrong-location-scanned-name', { name: wrong.name }),
                rest: this.intl.t('pallet.ui.fulfil.this-stop-is-at-wants', { wants }),
            },
            location_first: { lead: this.intl.t('pallet.ui.fulfil.scan-the-location-first'), rest: this.intl.t('pallet.ui.fulfil.this-stop-is-at-wants', { wants }) },
            wrong_product: {
                lead: this.intl.t('pallet.ui.fulfil.wrong-product-scanned-thing', { thing }),
                rest: this.intl.t('pallet.ui.fulfil.this-stop-wants-sku', { sku: wants?.sku ?? wants?.name }),
            },
            wrong_lot: { lead: this.intl.t('pallet.ui.fulfil.wrong-lot-scanned-thing', { thing }), rest: this.intl.t('pallet.ui.fulfil.this-stop-wants-lot-lot', { lot: wants?.lot }) },
            unknown: { lead: this.intl.t('pallet.ui.fulfil.code-is-not-known-2', { code: wrong.code }), rest: this.intl.t('pallet.ui.fulfil.no-product-lot-or-location-has') },
        }[wrong.result];
    }

    /** Where a wrong thing has to go back to. */
    get back() {
        const { wrong } = this;
        const nothing = this.intl.t('pallet.ui.fulfil.nothing-was-recorded');
        if (!wrong) {
            return null;
        }
        if (wrong.result === 'wrong_location') {
            return wrong.stop ? `${this.intl.t('pallet.ui.fulfil.name-is-another-stop-of-this', { name: wrong.name })} ${nothing}` : nothing;
        }
        const { belongs, scanned } = wrong;
        if (!belongs) {
            return nothing;
        }
        const thing = scanned?.sku ?? scanned?.name;
        const who = [belongs.picker, belongs.zone && this.intl.t('pallet.ui.fulfil.zone-zone', { zone: belongs.zone })].filter(Boolean).join(', ');
        const lead = !belongs.stop
            ? null
            : belongs.is_here
              ? this.intl.t('pallet.ui.fulfil.thing-belongs-to-stop-n-of', { thing, n: belongs.stop })
              : this.intl.t('pallet.ui.fulfil.thing-belongs-to-stop-n-of-2', { thing, n: belongs.stop, list: belongs.list, who: who ? ` (${who})` : '' });
        return [lead, belongs.location && this.intl.t('pallet.ui.fulfil.put-it-back-on-place', { place: belongs.location }), nothing].filter(Boolean).join(' ');
    }

    get hasOtherStop() {
        return this.wrong?.result === 'wrong_location' && this.wrong.stop;
    }

    goOther = () => {
        const { name, stop } = this.wrong;
        this.go(stop);
        this.send(name);
    };

    type = (event) => {
        this.code = event.target.value;
        clearTimeout(this.#lone);
        const key = this.code.toLowerCase();
        if (key === 's' || key === 'k') {
            this.#lone = setTimeout(() => {
                if (!this.isDestroying && this.code.toLowerCase() === key && !this.flow.entries.length) {
                    this.code = '';
                    key === 's' ? this.short() : this.skip();
                }
            }, LONE);
        }
    };

    enter = (event) => {
        event.preventDefault();
        clearTimeout(this.#lone);
        const code = this.code.trim();
        if (code) {
            this.send(code);
        } else if (this.canPick) {
            this.confirm();
        }
    };

    async send(code) {
        this.code = '';
        const { at } = this;
        const answer = at && (await this.act('scan', () => this.api.post(`picking/lists/${this.id}/scan`, { stop: at, code })));
        if (!answer || this.isDestroying || at !== this.at) {
            return;
        }
        if (!['location', 'product'].includes(answer.result)) {
            this.wrong = { ...answer, code };
            this.code = code;
            return;
        }
        this.wrong = null;
        const now = new Date().toISOString();
        const isPlace = answer.result === 'location';
        this.record = {
            ...this.record,
            route: this.record.route.map((stop) => (stop.uuid === at ? { ...stop, ...(isPlace ? { located_at: now } : { scanned_at: stop.scanned_at ?? now }) } : stop)),
        };
        if (!isPlace) {
            // the first scan says it is the right thing; from the second on each one counts
            this.scanned += answer.units;
            if (this.scanned > 1) {
                this.quantity = Math.min(this.scanned, this.here.quantity);
            }
        }
    }

    setQuantity = (event) => (this.quantity = event.target.value === '' ? 0 : Math.max(0, parseInt(event.target.value, 10) || 0));

    confirm = async () => {
        if (!this.canPick) {
            return;
        }
        if (this.isLess) {
            this.short();
            return;
        }
        const record = await this.act('pick', () => this.api.post(`picking/lists/${this.id}/pick`, { stop: this.at, units: this.units }));
        if (record) {
            this.take(record);
        }
    };

    short = () => this.here && this.decide(this.here, this.isScanned && this.isLess ? this.units : null);

    /** The same dialog answers a stop somebody asked about. */
    decide = (stop, found = null) => shortPick(this.flow, { list: this.record, stop, found }, { onClose: (record) => record?.route && this.take(record) });

    skip = async () => {
        if (this.left.length < 2) {
            return;
        }
        const record = await this.act('skip', () => this.api.post(`picking/lists/${this.id}/skip`, { stop: this.at }));
        if (record) {
            this.take(record);
        }
    };

    pause = async () => {
        if (await this.act('pause', () => this.api.post(`picking/lists/${this.id}/pause`))) {
            this.api.changed('picks', 'waves');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-paused', { number: this.record.number }) });
            this.close();
        }
    };

    handOver = () =>
        handOverPicks(
            this.flow,
            { list: this.record },
            {
                onClose: (done) => {
                    if (done) {
                        this.api.changed('picks', 'waves');
                        this.close();
                    }
                },
            }
        );

    finish = async () => {
        const summary = await this.act('complete', () => this.api.post(`picking/lists/${this.id}/complete`));
        if (summary) {
            this.summary = summary;
            this.record = summary;
            this.api.changed('picks', 'waves', 'sales-orders', 'counts');
        }
    };

    onKey = (event) => {
        const { key, target, metaKey, ctrlKey, altKey } = event;
        if (metaKey || ctrlKey || altKey || event.defaultPrevented || this.flow.entries.length || target.closest?.('input,textarea,select,button,[contenteditable]') || !this.here) {
            return;
        }
        const run = { s: this.short, k: this.skip, Enter: this.confirm }[key];
        if (run) {
            event.preventDefault();
            run();
        }
    };

    /* ── Done ───────────────────────────────────────────────────────────── */

    get doneFacts() {
        const { summary } = this;
        const handled = summary.route.filter((stop) => stop.short).length;
        return [
            this.intl.t('pallet.ui.fulfil.n-stops', { n: summary.stops }),
            this.intl.t('pallet.ui.fulfil.n-units', { n: summary.picked }),
            summary.minutes && this.intl.t('pallet.ui.fulfil.n-min', { n: this.f.num(summary.minutes) }),
            handled && this.intl.t('pallet.ui.fulfil.n-shorts-handled', { n: handled }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    get doneFigures() {
        const { summary, f } = this;
        const found = summary.route.filter((stop) => stop.is_added);
        const short = Math.max(0, summary.short - summary.replaced);
        return [
            { label: this.intl.t('pallet.ui.fulfil.picked'), value: f.num(summary.picked), note: this.intl.t('pallet.ui.fulfil.of-n', { n: f.num(summary.units) }) },
            { label: this.intl.t('pallet.ui.fulfil.stops'), value: f.num(summary.stops), note: summary.added ? this.intl.t('pallet.ui.fulfil.n-added', { n: summary.added }) : '' },
            {
                label: this.intl.t('pallet.ui.fulfil.short'),
                value: f.num(short),
                tone: short ? 'pk-t-warn' : '',
                note: found.length
                    ? this.intl.t('pallet.ui.fulfil.n-found-at-place', { n: f.num(summary.replaced), place: found[0].location?.name ?? this.intl.t('pallet.ui.fulfil.no-location') })
                    : '',
            },
            {
                label: this.intl.t('pallet.ui.fulfil.count-tasks'),
                value: f.num(summary.counts.length),
                tone: summary.counts.length ? 'pk-t-warn' : '',
                note: summary.counts.map((count) => count.number).join(', '),
            },
            { label: this.intl.t('pallet.ui.fulfil.tote'), value: f.text(summary.tote) },
        ];
    }

    get ready() {
        return this.summary.ready.map((order) => ({ ...order, status: this.words.stage(order.stage) }));
    }

    get readyCount() {
        return this.summary.ready.filter((order) => order.stage === 'to_pack').length;
    }

    get station() {
        return this.summary.station ?? (this.summary.stations.length === 1 ? this.summary.stations[0] : null);
    }

    get toPack() {
        return this.summary.ready.find((order) => order.stage === 'to_pack');
    }

    openOrder = (order) => this.openRoute('orders.sales-orders.details', order.id);

    goPack = () => this.openRoute('operations.pack', this.toPack.id);

    nextList = () => this.openRoute('operations.pick-lists.pick', this.summary.next.id);
}
