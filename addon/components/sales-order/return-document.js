import PkDocBase from '../../utils/pk-doc';
import ReturnWords from '../../utils/return-words';
import { tracked } from '@glimmer/tracking';

let lastKey = 0;
const DISPOSE = { A: 'restock', B: 'quarantine', C: 'scrap' };

/**
 * One return, at the step it has reached: count what came, grade it and decide where it goes, credit the customer, and
 * afterwards what became of it.
 */
export default class SalesOrderReturnDocumentComponent extends PkDocBase {
    icon = 'undo';
    topic = 'sales-returns';
    words = new ReturnWords(this.intl);

    @tracked answer = null;
    /** The step somebody chose over the one that is due. */
    @tracked chosen = null;

    /* receiving */
    @tracked code = '';
    @tracked scan = null;
    @tracked counts = {};
    @tracked missing = {};
    @tracked extras = [];
    @tracked dock = '';
    @tracked hasCounted = false;
    /* inspecting */
    @tracked results = [];
    @tracked note = '';
    /* crediting */
    @tracked sums = null;
    @tracked waived = {};
    @tracked settle_as = null;
    @tracked tell = false;

    #ready = null;

    async load() {
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`sales-returns/${this.id}`));
        if (record && !this.isDestroying) {
            this.prepare(record);
        }
    }

    /** Starts a step's draft when the return reaches it, and leaves a draft under way alone. */
    prepare(record) {
        const mark = `${record.status}:${record.received}:${record.credits.length}`;
        if (this.#ready === mark) {
            return;
        }
        this.#ready = mark;
        this.chosen = null;
        this.counts = {};
        this.missing = {};
        this.extras = [];
        this.scan = null;
        this.hasCounted = false;
        this.dock = record.dock ?? '';
        this.note = record.note ?? '';
        this.sums = record.figures;
        this.waived = {};
        this.settle_as = record.settle_as;
        this.tell = false;
        this.results = record.lines
            .filter((line) => line.waiting)
            .flatMap((line) => {
                const drafts = line.results.filter((result) => !result.is_posted);
                return drafts.length
                    ? drafts.map((result) => ({
                          key: (lastKey += 1),
                          line: line.uuid,
                          quantity: result.quantity,
                          grade: result.grade ?? '',
                          remark: result.remark ?? '',
                          disposition: result.disposition ?? '',
                          to: result.to,
                          files: result.files,
                      }))
                    : [this.blank(line, line.waiting)];
            });
    }

    blank = (line, quantity) => ({ key: (lastKey += 1), line: line.uuid, quantity, grade: '', remark: '', disposition: '', to: null, files: [] });

    close = () => {
        this.args.controller.open = '';
    };

    step = (by) => {
        const trail = this.api.trail[this.topic] ?? [];
        const next = trail[trail.indexOf(this.record?.public_id) + by];
        if (next) {
            this.args.controller.open = next;
        }
    };

    send = async (name, path, data) => {
        const record = await this.act(name, () => this.api.post(`sales-returns/${this.id}/${path}`, data));
        if (record && !this.isDestroying) {
            this.record = record;
            this.prepare(record);
            this.api.changed('sales-returns', 'sales-orders', 'stock');
        }
        return record;
    };

    /* ── Head ───────────────────────────────────────────────────────────── */

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        const { record, words } = this;
        if (!record) {
            return [];
        }
        const restocked = record.lines
            .flatMap((line) => line.results)
            .filter((result) => result.is_posted && result.disposition === 'restock')
            .reduce((sum, result) => sum + result.quantity, 0);
        return [
            words.state(record),
            record.status === 'expected' && !record.received ? { text: words.method(record.method), tone: 'pk-neu' } : null,
            record.received && this.mode === 'inspect' ? { text: this.intl.t('pallet.ui.fulfil.received-n', { n: record.received }), tone: 'pk-neu' } : null,
            restocked && this.mode !== 'inspect' ? { text: this.intl.t('pallet.ui.fulfil.n-restocked', { n: restocked }), tone: 'pk-ok' } : null,
        ].filter(Boolean);
    }

    get facts() {
        const { record, f } = this;
        const at = record?.order_window.delivered_at;
        return record
            ? [
                  { text: record.order.number, mono: true },
                  { text: record.customer ?? this.intl.t('pallet.ui.fulfil.no-customer') },
                  ...(at
                      ? [
                            {
                                text: record.order_window.is_delivered
                                    ? this.intl.t('pallet.ui.fulfil.delivered-date', { date: f.date(at) })
                                    : this.intl.t('pallet.ui.fulfil.shipped-date', { date: f.date(at) }),
                            },
                        ]
                      : []),
              ]
            : [];
    }

    get actions() {
        const { modes, mode } = this;
        const names = { receive: this.intl.t('pallet.ui.fulfil.receive-the-rest'), inspect: this.intl.t('pallet.ui.fulfil.inspect'), credit: this.intl.t('pallet.ui.fulfil.credit') };
        return modes.filter((one) => one !== mode).map((one) => ({ label: names[one], run: () => (this.chosen = one) }));
    }

    get menu() {
        const { record } = this;
        return record
            ? [
                  { label: this.intl.t('pallet.ui.fulfil.open-the-order'), icon: 'arrow-up', run: () => this.openRoute('orders.sales-orders.details', record.order.id) },
                  { label: this.intl.t('pallet.ui.fulfil.return-paper-pdf'), icon: 'printer', run: () => this.pdf(null) },
                  ...record.credits.filter((credit) => credit.number).map((credit) => ({ label: credit.number, icon: 'printer', run: () => this.pdf(credit.number) })),
                  ...(record.pickup
                      ? [
                            {
                                label: this.intl.t('pallet.ui.fulfil.pickup-in-fleet-ops'),
                                icon: 'truck',
                                run: () => this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', record.pickup.id),
                            },
                        ]
                      : []),
                  ...(!record.received && record.status === 'expected'
                      ? [{ rule: true }, { label: this.intl.t('pallet.ui.fulfil.cancel-return'), icon: 'ban', danger: true, disabled: Boolean(record.refusal), run: this.cancel }]
                      : []),
              ]
            : [];
    }

    pdf = (number) => this.act('pdf', () => this.api.download(`sales-returns/${this.id}/pdf`, number ? { number } : {}, { fileName: `${number ?? this.record.number}.pdf` }));

    cancel = async () => {
        const { record } = this;
        const yes = await this.flow.confirm({
            title: this.intl.t('pallet.ui.fulfil.cancel-number', { number: record.number }),
            body: record.pickup ? this.intl.t('pallet.ui.fulfil.nothing-has-come-back-yet-so') : this.intl.t('pallet.ui.fulfil.nothing-has-come-back-yet-so-2'),
            accept: this.intl.t('pallet.ui.fulfil.cancel-return'),
            cancel: this.intl.t('pallet.ui.fulfil.keep-it'),
            danger: true,
        });
        if (yes && (await this.send('cancel', 'cancel'))) {
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-cancelled', { number: record.number }) });
            this.close();
        }
    };

    get modes() {
        const { record } = this;
        if (!record || ['cancelled', 'closed'].includes(record.status)) {
            return [];
        }
        return [
            record.lines.some((line) => line.waiting) ? 'inspect' : null,
            record.status === 'to_credit' ? 'credit' : null,
            record.lines.some((line) => line.open) ? 'receive' : null,
        ].filter(Boolean);
    }

    get mode() {
        const { modes, chosen } = this;
        return modes.includes(chosen) ? chosen : (modes[0] ?? null);
    }

    get hasPast() {
        return !this.mode || this.record.credits.length > 0;
    }

    /* ── Receive (RM2) ──────────────────────────────────────────────────── */

    get lines() {
        return this.record.lines
            .filter((line) => line.open && !line.is_extra)
            .map((line) => {
                const got = this.counts[line.uuid] ?? 0;
                const left = line.open - got;
                return {
                    ...line,
                    got,
                    left,
                    row: this.hasCounted && left > 0 ? 'pk-warnrow' : '',
                    field: !this.hasCounted ? '' : left > 0 ? 'pk-dirty' : '',
                    state:
                        left < 0
                            ? { text: this.intl.t('pallet.ui.fulfil.n-too-many', { n: -left }), tone: 'pk-crit' }
                            : !left
                              ? { text: this.intl.t('pallet.ui.fulfil.matches'), tone: 'pk-ok' }
                              : this.hasCounted
                                ? { text: this.intl.t('pallet.ui.fulfil.n-missing', { n: left }), tone: 'pk-warn' }
                                : { text: this.intl.t('pallet.ui.fulfil.not-counted'), tone: 'pk-neu' },
                };
            });
    }

    setCount = (line, event) => {
        this.hasCounted = true;
        this.counts = { ...this.counts, [line.uuid]: Math.max(0, parseInt(event.target.value, 10) || 0) };
        this.error = null;
    };

    countAll = () => {
        this.hasCounted = true;
        this.counts = Object.fromEntries(this.lines.map((line) => [line.uuid, line.open]));
    };

    enter = async (event) => {
        event.preventDefault();
        const code = this.code.trim();
        if (!code) {
            return;
        }
        const found = await this.act('scan', () => this.api.post(`sales-returns/${this.id}/scan`, { code }));
        this.code = '';
        if (!found || this.isDestroying) {
            return;
        }
        if (found.result === 'return') {
            this.scan = found.id === this.record.public_id ? { tone: 'pk-ok', text: this.intl.t('pallet.ui.fulfil.this-is-the-return-on-the') } : null;
            if (found.id !== this.record.public_id) {
                this.args.controller.open = found.id;
            }
            return;
        }
        this.scan = found.result === 'unknown' ? { tone: 'pk-crit', text: this.intl.t('pallet.ui.fulfil.code-is-not-known-nothing-was', { code }) } : null;
        if (found.result === 'line') {
            this.hasCounted = true;
            const line = this.lines.find((one) => one.uuid === found.line);
            const room = line ? Math.max(0, line.left) : 0;
            const take = Math.min(room, found.units);
            if (take) {
                this.counts = { ...this.counts, [line.uuid]: line.got + take };
            }
            if (found.units > take) {
                const from = this.record.lines.find((one) => one.uuid === found.line);
                this.addExtra({ product: from.product, lot: from.lot, units: found.units - take, sold_on: this.record.order.number });
            }
        } else if (found.result === 'extra') {
            this.hasCounted = true;
            this.addExtra(found);
        }
    };

    addExtra({ product, lot, units, sold_on: soldOn }) {
        const key = [product.uuid, product.variant_uuid, lot].join('|');
        const there = this.extras.find((one) => one.key === key);
        this.extras = there
            ? this.extras.map((one) => (one === there ? { ...one, quantity: one.quantity + units } : one))
            : [...this.extras, { key, product, lot: lot ?? null, quantity: units, sold_on: soldOn ?? null, then: soldOn ? 'add' : 'quarantine' }];
    }

    setExtra = (extra, data) =>
        (this.extras = data.quantity === 0 ? this.extras.filter((one) => one.key !== extra.key) : this.extras.map((one) => (one.key === extra.key ? { ...one, ...data } : one)));
    setExtraUnits = (extra, event) => this.setExtra(extra, { quantity: Math.max(0, parseInt(event.target.value, 10) || 0) });

    get gaps() {
        return this.hasCounted
            ? this.lines
                  .filter((line) => line.left > 0)
                  .map((line) => ({
                      ...line,
                      isShort: this.missing[line.uuid] === 'short',
                      title: this.intl.t('pallet.ui.fulfil.n-missing-name', { n: line.left, name: line.product.name }),
                  }))
            : [];
    }

    setGap = (line, then) => (this.missing = { ...this.missing, [line.uuid]: then });

    get strange() {
        return this.extras.map((one) => ({ ...one, isAdded: one.then === 'add', title: this.intl.t('pallet.ui.fulfil.n-extra-name', { n: one.quantity, name: one.product.name }) }));
    }

    get receiving() {
        return this.lines.reduce((sum, line) => sum + line.got, 0) + this.extras.reduce((sum, one) => sum + one.quantity, 0);
    }

    get differences() {
        return this.gaps.length + this.extras.length;
    }

    get canReceive() {
        return !this.record.refusal && !this.busy && !this.lines.some((line) => line.left < 0) && (this.receiving > 0 || this.gaps.some((line) => line.isShort));
    }

    get receiveWrites() {
        const { record, f } = this;
        const aside = this.extras.filter((one) => one.then !== 'add').reduce((sum, one) => sum + one.quantity, 0);
        const bay = this.receiving - aside;
        return [
            ...(bay
                ? [
                      {
                          name: this.intl.t('pallet.ui.fulfil.received'),
                          text: record.bay
                              ? this.intl.t('pallet.ui.fulfil.n-units-into-place-not-yet', { n: bay, place: record.bay.name })
                              : this.intl.t('pallet.ui.fulfil.n-units-without-a-location-not', { n: bay }),
                      },
                  ]
                : []),
            ...(aside
                ? [
                      {
                          name: this.intl.t('pallet.ui.fulfil.quarantined'),
                          text: this.intl.t('pallet.ui.fulfil.n-units-into-place-until-identified', { n: aside, place: record.quarantine?.name ?? record.bay?.name ?? f.text(null) }),
                      },
                  ]
                : []),
            {
                name: this.intl.t('pallet.ui.fulfil.return'),
                text: this.gaps.some((line) => !line.isShort)
                    ? this.intl.t('pallet.ui.fulfil.received-stays-open-for-the-n', { n: this.gaps.filter((line) => !line.isShort).reduce((sum, line) => sum + line.left, 0) })
                    : this.intl.t('pallet.ui.fulfil.received-ready-to-inspect'),
            },
        ];
    }

    receive = async () => {
        const units = this.receiving;
        const record = await this.send('receive', 'receive', {
            lines: Object.fromEntries(this.lines.map((line) => [line.uuid, line.got])),
            missing: Object.fromEntries(this.gaps.map((line) => [line.uuid, line.isShort ? 'short' : 'open'])),
            extras: this.extras.map((one) => ({
                product_uuid: one.product.uuid,
                variant_uuid: one.product.variant_uuid,
                lot: one.lot,
                quantity: one.quantity,
                then: one.then,
                sold_on: one.sold_on,
            })),
            dock: this.dock,
        });
        if (record) {
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.n-units-received-on-number', { n: units, number: record.number }) });
        }
    };

    /* ── Inspect (RM3) ──────────────────────────────────────────────────── */

    get checks() {
        const { words, record } = this;
        return this.results.map((result) => {
            const line = record.lines.find((one) => one.uuid === result.line);
            const mine = this.results.filter((one) => one.line === result.line);
            return {
                ...result,
                product: line.product,
                lot: line.lot,
                waiting: line.waiting,
                isFirst: mine[0].key === result.key,
                isSplit: mine.length > 1,
                canSplit: result.quantity > 1,
                hasPlace: ['restock', 'quarantine'].includes(result.disposition),
                gradeTone: { A: 'pk-t-ok', B: 'pk-t-warn', C: 'pk-t-crit' }[result.grade] ?? '',
                doTone: { scrap: 'pk-t-crit', quarantine: 'pk-t-warn' }[result.disposition] ?? '',
                photos: result.files.length ? this.intl.t('pallet.ui.fulfil.n-photos', { n: result.files.length }) : this.intl.t('pallet.ui.fulfil.add'),
                unit_cost: line.unit_cost,
                name: words.dispositions.find((one) => one.id === result.disposition)?.name,
            };
        });
    }

    setResult = (check, data) => {
        this.results = this.results.map((one) => (one.key === check.key ? { ...one, ...data } : one));
        this.error = null;
    };

    target = (check, disposition) => {
        const { targets, quarantine } = this.record;
        return { restock: targets?.[check.line]?.restock, quarantine: targets?.[check.line]?.quarantine ?? quarantine }[disposition] ?? null;
    };

    /** A grade suggests what to do with it, until somebody has decided. */
    setGrade = (check, event) => {
        const grade = event.target.value;
        const disposition = check.disposition || DISPOSE[grade] || '';
        this.setResult(check, { grade, ...(check.disposition ? {} : { disposition, to: this.target(check, disposition) }) });
    };

    setRemark = (check, event) => this.setResult(check, { remark: event.target.value });
    setDisposition = (check, event) => this.setResult(check, { disposition: event.target.value, to: this.target(check, event.target.value) });
    setTo = (check, to) => this.setResult(check, { to: to ? { uuid: to.uuid, name: this.binName(to) } : null });
    setUnits = (check, event) => this.setResult(check, { quantity: Math.max(0, parseInt(event.target.value, 10) || 0) });
    binName = (bin) => bin?.name ?? bin?.bin_number ?? bin?.code ?? '—';

    split = (check) => {
        const line = this.record.lines.find((one) => one.uuid === check.line);
        const at = this.results.findIndex((one) => one.key === check.key);
        const rest = this.results.map((one) => (one.key === check.key ? { ...one, quantity: one.quantity - 1 } : one));
        rest.splice(at + 1, 0, this.blank(line, 1));
        this.results = rest;
    };

    join = (check) => {
        const first = this.results.find((one) => one.line === check.line && one.key !== check.key);
        this.results = this.results.filter((one) => one.key !== check.key).map((one) => (one.key === first.key ? { ...one, quantity: one.quantity + check.quantity } : one));
    };

    addPhotos = async (check, event) => {
        const files = [...event.target.files];
        event.target.value = '';
        const added = await this.act('photos', async () => {
            const made = [];
            for (const file of files.slice(0, 10)) {
                const { uuid, url } = await this.api.attach(file, { subject: { uuid: this.record.order.uuid, type: 'pallet:sales-order' }, type: 'return_photo', path: 'pallet/returns' });
                made.push({ uuid, url, name: file.name });
            }
            return made;
        });
        if (added) {
            this.setResult(check, { files: [...check.files, ...added] });
        }
    };

    dropPhoto = (check, photo) => this.setResult(check, { files: check.files.filter((one) => one.uuid !== photo.uuid) });

    get evidence() {
        return this.checks.filter((check) => check.files.length);
    }

    get inspectNeeds() {
        const { record, checks } = this;
        for (const line of record.lines.filter((one) => one.waiting)) {
            const mine = checks.filter((check) => check.line === line.uuid);
            if (mine.reduce((sum, check) => sum + check.quantity, 0) !== line.waiting) {
                return this.intl.t('pallet.ui.fulfil.name-n-came-back-so-decide', { name: line.product.name, n: line.waiting });
            }
            if (mine.some((check) => check.quantity && (!check.grade || !check.disposition))) {
                return this.intl.t('pallet.ui.fulfil.name-needs-a-grade-and-a', { name: line.product.name });
            }
            if (mine.some((check) => check.quantity && check.hasPlace && !check.to)) {
                return this.intl.t('pallet.ui.fulfil.say-where-name-goes', { name: line.product.name });
            }
        }
        return record.refusal;
    }

    get decided() {
        const { f } = this;
        const names = {
            restock: this.intl.t('pallet.ui.fulfil.restock-2'),
            quarantine: this.intl.t('pallet.ui.fulfil.quarantine-2'),
            scrap: this.intl.t('pallet.ui.fulfil.scrap-2'),
            supplier: this.intl.t('pallet.ui.fulfil.to-the-supplier'),
        };
        return Object.entries(names)
            .map(([id, name]) => [this.results.filter((one) => one.disposition === id).reduce((sum, one) => sum + one.quantity, 0), name])
            .filter(([n]) => n)
            .map(([n, name]) => `${f.num(n)} ${name}`)
            .join(' · ');
    }

    get inspectWrites() {
        const { f, record } = this;
        const home = f.homeCurrency();
        const lines = this.checks
            .filter((check) => check.disposition && check.quantity)
            .map((check) => {
                const thing = [check.product.sku ?? check.product.name, check.lot].filter(Boolean).join(' · ');
                const place = check.to?.name ?? this.intl.t('pallet.ui.fulfil.no-location');
                const n = f.num(check.quantity);
                return {
                    restock: {
                        name: this.intl.t('pallet.ui.fulfil.restocked'),
                        tone: 'pk-ok',
                        lead: `+${n}`,
                        text: this.intl.t('pallet.ui.fulfil.thing-place-available-again', { thing, place }),
                    },
                    quarantine: {
                        name: this.intl.t('pallet.ui.fulfil.quarantined'),
                        tone: 'pk-warn',
                        lead: `+${n}`,
                        text: this.intl.t('pallet.ui.fulfil.thing-place-not-available', { thing, place }),
                    },
                    scrap: {
                        name: this.intl.t('pallet.ui.fulfil.scrapped'),
                        tone: 'pk-crit',
                        text:
                            check.unit_cost === null
                                ? this.intl.t('pallet.ui.fulfil.n-thing-written-off', { n, thing })
                                : this.intl.t('pallet.ui.fulfil.n-thing-written-off-at-cost', { n, thing, amount: f.money(check.unit_cost * check.quantity, home) }),
                    },
                    supplier: {
                        name: this.intl.t('pallet.ui.fulfil.to-supplier'),
                        tone: 'pk-neu',
                        lead: `−${n}`,
                        text: this.intl.t('pallet.ui.fulfil.thing-leaves-the-returns-bay', { thing }),
                    },
                }[check.disposition];
            });
        return [...lines, { name: this.intl.t('pallet.ui.fulfil.return'), tone: 'pk-neu', text: this.intl.t('pallet.ui.fulfil.to-credit-2') }].map((line, id) => ({
            ...line,
            id,
            isLast: record.number,
        }));
    }

    inspect = async (isPosted) => {
        const lines = {};
        this.results
            .filter((one) => one.quantity)
            .forEach(
                ({ line, quantity, grade, remark, disposition, to, files }) =>
                    (lines[line] = [...(lines[line] ?? []), { quantity, grade, remark, disposition, location_uuid: to?.uuid ?? null, files: files.map((file) => file.uuid) }])
            );
        const record = await this.send('inspect', 'inspect', { lines, note: this.note, post: isPosted });
        if (record) {
            this.flow.toast({
                text: isPosted ? this.intl.t('pallet.ui.fulfil.number-inspected', { number: record.number }) : this.intl.t('pallet.ui.fulfil.inspection-saved-nothing-is-posted-yet'),
            });
        }
    };

    post = () => this.inspect(true);
    save = () => this.inspect(false);

    /* ── Credit (RM4) ───────────────────────────────────────────────────── */

    get credits() {
        const money = (amount) => this.f.money(amount, this.record.currency);
        return (this.sums?.lines ?? []).map((line) => ({
            ...line,
            unit: line.unit_price === null ? '—' : money(line.unit_price),
            sum: line.value === null ? '—' : money(line.value),
            feeText: line.value === null ? '—' : line.fee ? `−${money(line.fee)}` : line.can_charge ? this.intl.t('pallet.ui.fulfil.waived') : '—',
            creditText: line.credit === null ? this.intl.t('pallet.ui.fulfil.not-on-order') : money(line.credit),
        }));
    }

    get totals() {
        const { sums, record, f } = this;
        const money = (amount) => f.money(amount, record.currency);
        return {
            units: f.num(sums.units),
            value: money(sums.value),
            fee: sums.fee ? `−${money(sums.fee)}` : '—',
            net: money(sums.net),
            taxName: sums.taxes.map((tax) => tax.name).join(', ') || this.intl.t('pallet.ui.fulfil.tax'),
            tax: money(sums.tax),
            total: this.settle_as === 'replace' ? '—' : money(sums.total),
        };
    }

    waive = async (line) => {
        this.waived = { ...this.waived, [line.uuid]: !line.is_waived };
        await this.read('sums', () => this.api.post(`sales-returns/${this.id}/figures`, { waived: this.waived }));
    };

    get ways() {
        return ['credit_note', 'refund', 'replace'].map((id) => ({
            id,
            name: this.words.settle(id),
            isOn: this.settle_as === id,
            note: id === 'refund' ? this.record.refund_refusal : null,
        }));
    }

    get about() {
        return {
            credit_note: this.intl.t('pallet.ui.fulfil.a-credit-note-goes-against-what'),
            refund: this.intl.t('pallet.ui.fulfil.a-refund-is-written-down-here'),
            replace: this.intl.t('pallet.ui.fulfil.a-new-sales-order-sends-the'),
        }[this.settle_as];
    }

    get creditWrites() {
        const { record, sums, totals, settle_as: how } = this;
        const left = record.lines.reduce((sum, line) => sum + line.open, 0);
        return [
            ...(how === 'replace'
                ? [{ name: this.intl.t('pallet.ui.fulfil.sales-order'), text: this.intl.t('pallet.ui.fulfil.a-new-order-for-n-units', { n: sums.units }) }]
                : [{ name: this.words.settle(how), text: this.intl.t('pallet.ui.fulfil.number-for-total', { number: sums.number, total: totals.total }) }, ...record.books]),
            {
                name: this.intl.t('pallet.ui.fulfil.return'),
                text: left
                    ? this.intl.t('pallet.ui.fulfil.number-credited-stays-open-for-the', { number: record.number, n: left })
                    : this.intl.t('pallet.ui.fulfil.number-closed', { number: record.number }),
            },
            {
                name: this.intl.t('pallet.ui.fulfil.order'),
                text: this.intl.t('pallet.ui.fulfil.number-returns-tab-n-returned-total', {
                    number: record.order.number,
                    n: record.received,
                    total: how === 'replace' ? this.f.money(record.credit_total, record.currency) : this.f.money(record.credit_total + sums.total, record.currency),
                }),
            },
            ...(this.tell ? [{ name: this.intl.t('pallet.ui.fulfil.email'), text: this.intl.t('pallet.ui.fulfil.the-paper-to-to', { to: record.contact?.email }) }] : []),
        ];
    }

    get creditRefusal() {
        return this.record.refusal ?? (this.settle_as === 'refund' ? this.record.refund_refusal : null);
    }

    get yes() {
        return {
            credit_note: this.intl.t('pallet.ui.fulfil.issue-credit-note-total', { total: this.totals.total }),
            refund: this.intl.t('pallet.ui.fulfil.refund-total', { total: this.totals.total }),
            replace: this.intl.t('pallet.ui.fulfil.make-the-replacement-order'),
        }[this.settle_as];
    }

    credit = async () => {
        const { settle_as, waived, tell } = this;
        const record = await this.send('credit', 'credit', { settle_as, waived, tell });
        if (record) {
            const last = record.credits[record.credits.length - 1];
            this.flow.toast({
                text:
                    last.how === 'replace'
                        ? this.intl.t('pallet.ui.fulfil.order-replaces-what-came-back-on', { order: last.order?.number ?? '', number: record.number })
                        : this.intl.t('pallet.ui.fulfil.credit-issued-number-credited', { credit: last.number, number: record.number }),
            });
        }
    };
}
