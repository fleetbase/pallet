import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import { notifyRecall, openDocument, traceLot } from '../../utils/pk-open';
import LotWords from '../../utils/lot-words';

/** Where a lot went: who it came from, where it is, what was counted off, which transfers took it and who received it. */
export default class BatchTraceComponent extends PkDocBase {
    icon = 'chart';
    topic = 'lot-trace';
    alsoOn = ['lots', 'stock'];
    words = new LotWords(this.intl);

    @tracked view = 'tree';
    @tracked hasUntagged = true;
    @tracked hasEmail = false;

    async load() {
        await this.read('record', () => this.api.get(`lots/${this.id}/trace`));
    }

    close = () => {
        this.args.controller.show = '';
    };

    get trace() {
        return this.record.trace;
    }

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        const { record } = this;
        return record ? [{ text: this.intl.t('pallet.ui.lots.recall-trace'), tone: 'pk-crit' }, this.words.state(record.status)] : [];
    }

    get facts() {
        const { record } = this;
        return record ? [{ text: record.product?.name ?? '—' }, ...(record.product?.sku ? [{ text: record.product.sku, mono: true, copy: true }] : [])] : [];
    }

    get actions() {
        return [
            { label: this.intl.t('pallet.ui.lots.print-report'), icon: 'printer', run: this.print },
            ...(this.record && this.record.status !== 'recalled' ? [{ label: this.intl.t('pallet.ui.lots.start-recall'), icon: 'warning', primary: true, run: this.recall }] : []),
        ];
    }

    /* ── What it says in a sentence ─────────────────────────────────────── */

    get looseUnits() {
        return this.trace.untagged.reduce((sum, row) => sum + row.units, 0);
    }

    get looseAt() {
        return [...new Set(this.trace.untagged.map((row) => row.warehouse))].join(', ');
    }

    get sentence() {
        const { figures, places, unknown, orders, counted } = this.trace;
        const { f } = this;
        const sum = (rows) => rows.reduce((total, row) => total + row.units, 0);
        const at = [...new Set(places.map((place) => place.warehouse))].join(', ');
        return [
            this.intl.t('pallet.ui.lots.n-received', { n: f.num(figures.received.units) }),
            figures.on_hand ? this.intl.t('pallet.ui.lots.n-in-stock-at-places', { n: f.num(figures.on_hand), places: at }) : this.intl.t('pallet.ui.lots.none-in-stock'),
            this.looseUnits ? this.intl.t('pallet.ui.lots.n-likely-at-places-which-arrived', { n: f.num(this.looseUnits), places: this.looseAt }) : null,
            figures.fulfilled.units
                ? unknown.units
                    ? this.intl.t('pallet.ui.lots.n-fulfilled-only-known-of-them', { n: f.num(figures.fulfilled.units), known: sum(orders) })
                    : this.intl.t('pallet.ui.lots.n-fulfilled-all-against-an-order', { n: f.num(figures.fulfilled.units) })
                : this.intl.t('pallet.ui.lots.none-fulfilled'),
            counted.length ? this.intl.t('pallet.ui.lots.n-counted-or-written-off', { n: f.num(sum(counted)) }) : null,
        ]
            .filter(Boolean)
            .join(' · ');
    }

    /* ── The tree ───────────────────────────────────────────────────────── */

    /** Lots that share units with this one through a split. A recall of one says nothing about the other. */
    get relatives() {
        return (this.trace?.relatives ?? []).map((lot) => ({
            ...lot,
            text: lot.is_parent
                ? this.intl.t('pallet.ui.lots.split-off-from-number', { number: lot.number })
                : this.intl.t('pallet.ui.lots.number-was-split-off-from-it', { number: lot.number }),
            state: this.words.state(lot.status),
        }));
    }

    openRelative = (lot) => traceLot(this, lot.id);

    get columns() {
        const { trace, f } = this;
        const receipts = trace.receipts.reduce((sum, row) => sum + row.units, 0);
        const many = (rows) => rows.map((row) => row.reference).filter(Boolean);
        return [
            {
                id: 'in',
                cards: [
                    {
                        id: 'supplier',
                        icon: 'store',
                        name: trace.supplier ?? this.intl.t('pallet.ui.lots.supplier-not-on-record'),
                        note: this.record.supplier_lot
                            ? this.intl.t('pallet.ui.lots.supplier-lot-lot', { lot: this.record.supplier_lot })
                            : this.intl.t('pallet.ui.lots.supplier-lot-not-captured'),
                    },
                    {
                        id: 'receipts',
                        icon: 'download',
                        name: this.intl.t('pallet.ui.lots.n-receipts', { n: trace.figures.received.movements }),
                        units: f.num(receipts),
                        note: many(trace.receipts).join(', ') || this.intl.t('pallet.ui.lots.no-document-on-record'),
                        link: trace.receipts.length === 1 ? trace.receipts[0].link : null,
                    },
                ],
            },
            {
                id: 'here',
                cards: [
                    ...trace.places.map((place, index) => ({
                        id: `place-${index}`,
                        icon: 'warehouse',
                        name: place.warehouse,
                        units: f.num(place.units),
                        note: `${place.location ?? this.intl.t('pallet.ui.lots.unbinned')} · ${place.status === 'quarantined' ? this.intl.t('pallet.ui.lots.held') : this.intl.t('pallet.ui.lots.on-hand-2')}`,
                        isReach: true,
                    })),
                    ...trace.counted.map((row, index) => ({
                        id: `off-${index}`,
                        icon: 'clipboard',
                        name: this.intl.t('pallet.ui.lots.counted-or-written-off'),
                        units: f.num(row.units),
                        note: [row.reference ?? this.intl.t('pallet.ui.lots.no-document-on-record'), f.date(row.at)].join(' · '),
                        link: row.link,
                    })),
                    ...trace.transfers.map((row, index) => ({
                        id: `move-${index}`,
                        icon: 'truck',
                        name: row.reference ?? this.intl.t('pallet.ui.lots.transfer'),
                        units: f.num(row.units),
                        note: row.to ? this.intl.t('pallet.ui.lots.to-name-at', { name: row.to, at: f.date(row.at) }) : f.date(row.at),
                        link: row.link,
                    })),
                ],
            },
            {
                id: 'out',
                cards: [
                    ...trace.orders.map((row) => ({
                        id: row.reference,
                        icon: 'send',
                        name: row.reference,
                        units: f.num(row.units),
                        note: this.intl.t('pallet.ui.lots.shipped-at-name', { at: f.date(row.at), name: row.customer ?? this.intl.t('pallet.ui.lots.no-customer') }),
                        link: row.link,
                        isReach: true,
                    })),
                    ...(trace.unknown.units
                        ? [
                              {
                                  id: 'unknown',
                                  icon: 'send',
                                  name: this.intl.t('pallet.ui.lots.n-fulfilments', { n: trace.unknown.movements }),
                                  units: f.num(trace.unknown.units),
                                  note: this.intl.t('pallet.ui.lots.no-order-on-record'),
                                  isReach: true,
                              },
                          ]
                        : []),
                    ...trace.untagged.map((row) => ({
                        id: row.uuid,
                        icon: 'warehouse',
                        name: row.warehouse,
                        units: f.num(row.units),
                        note: `${row.location ?? this.intl.t('pallet.ui.lots.unbinned')} · ${this.intl.t('pallet.ui.lots.without-the-lot-likely-this-one')}`,
                        isReach: true,
                    })),
                ],
            },
        ];
    }

    get table() {
        const kinds = { in: this.intl.t('pallet.ui.lots.received'), here: this.intl.t('pallet.ui.lots.in-the-warehouse'), out: this.intl.t('pallet.ui.lots.went-out') };
        return this.columns.flatMap((column) => column.cards.filter((card) => card.units).map((card) => ({ ...card, kind: kinds[column.id], key: `${column.id}-${card.id}` })));
    }

    /** Warehouses on the map, with the transfers between them. */
    get pins() {
        return this.trace.warehouses.map((warehouse) => {
            const here = this.trace.places.filter((place) => place.warehouse_uuid === warehouse.uuid).reduce((sum, place) => sum + place.units, 0);
            const loose = this.trace.untagged.filter((row) => row.warehouse_uuid === warehouse.uuid).reduce((sum, row) => sum + row.units, 0);
            return {
                id: warehouse.uuid,
                name: warehouse.name,
                point: warehouse.point,
                tone: loose ? 'pk-ctl-in' : 'pk-ctl-out',
                note:
                    [here && this.intl.t('pallet.ui.lots.n-on-hand', { n: this.f.num(here) }), loose && this.intl.t('pallet.ui.lots.n-without-the-lot', { n: this.f.num(loose) })]
                        .filter(Boolean)
                        .join(' · ') || this.intl.t('pallet.ui.lots.none-left'),
            };
        });
    }

    openCard = (card) => card.link && openDocument(this, card.link);

    /* ── Who received it ────────────────────────────────────────────────── */

    export = () => this.act('export', () => this.api.download(`lots/${this.id}/trace/export`, {}, { fileName: `recall-${this.record.number}.csv` }));

    /** The customers of the trace with an email address, one for each address, and whether they were told. */
    get reachable() {
        return this.record.recall?.recipients ?? [];
    }

    get untold() {
        return this.reachable.filter((to) => !to.told_at);
    }

    /** Who was written to about the recall that is on, newest first. */
    get notices() {
        return (this.record.recall?.notices ?? []).map((notice) => ({
            ...notice,
            key: `${notice.email}-${notice.at}`,
            who: notice.name ?? notice.email,
            state:
                notice.status === 'sent'
                    ? { text: this.intl.t('pallet.ui.lots.sent'), tone: 'pk-ok' }
                    : { text: this.intl.t('pallet.ui.lots.did-not-go-out'), tone: 'pk-crit', note: notice.error },
        }));
    }

    /** The emails are written, checked and sent in a sheet of their own; the lot keeps who was told. */
    notify = () => notifyRecall(this.flow, { id: this.id }, { label: this.intl.t('pallet.ui.lots.write-to-the-customers'), onClose: (isSent) => isSent && this.load() });

    get leaving() {
        return this.trace.places.filter((place) => place.status !== 'quarantined').reduce((sum, place) => sum + place.units, 0);
    }

    get leavingAll() {
        return this.leaving + this.looseUnits;
    }

    recall = () =>
        this.flow.sheet(
            'batch/status',
            { record: this.record, status: 'recalled', untagged: this.hasUntagged ? this.trace.untagged.map((row) => row.uuid) : [] },
            {
                width: 560,
                label: this.intl.t('pallet.ui.lots.start-recall'),
                onClose: (record) => {
                    if (record) {
                        this.api.changed('lots', 'stock', 'locations');
                        if (this.hasEmail && this.reachable.length) {
                            this.notify();
                        }
                    }
                },
            }
        );

    print = () => this.flow.sheet('batch/report', { record: this.record, sentence: this.sentence, rows: this.table }, { width: 720, label: this.intl.t('pallet.ui.lots.recall-report') });
}
