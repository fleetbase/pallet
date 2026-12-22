import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import { withStock } from '../../utils/pk-stock';
import { openDocument } from '../../utils/pk-open';
import LotWords from '../../utils/lot-words';

/** One lot: where it is, what came in and went out, what it is, and whether it may be picked. */
export default class BatchDocumentComponent extends withStock(PkDocBase) {
    icon = 'layers';
    topic = 'lots';
    alsoOn = ['stock'];
    words = new LotWords(this.intl);

    @tracked moves = null;
    @tracked limit = 7;

    async load() {
        await Promise.all([this.read('record', () => this.api.get(`lots/${this.id}`)), this.read('moves', () => this.api.get(`lots/${this.id}/movements`, { limit: this.limit ?? 7 }))]);
    }

    take = (record) => {
        this.record = record;
        this.api.changed('lots', 'stock', 'locations');
    };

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

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        const { record } = this;
        return record ? [this.words.state(record.status), this.words.shelf(record.shelf)] : [];
    }

    get facts() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        return [
            { text: record.product?.name ?? '—' },
            ...(record.product?.sku ? [{ text: record.product.sku, mono: true, copy: true }] : []),
            ...(record.supplier ? [{ text: record.supplier }] : []),
            ...(record.first_receipt ? [{ text: this.intl.t('pallet.ui.lots.n-received-at', { n: f.num(record.first_receipt.quantity), at: f.date(record.first_receipt.at) }) }] : []),
            ...(record.status_reason ? [{ text: record.status_reason }] : []),
        ];
    }

    get actions() {
        const { record } = this;
        if (!record) {
            return [];
        }
        return [
            record.status === 'released'
                ? { label: this.intl.t('pallet.ui.lots.put-on-hold'), icon: 'lock', run: () => this.setStatus('hold') }
                : { label: this.intl.t('pallet.ui.lots.release'), icon: 'check', run: () => this.setStatus('released') },
            { label: this.intl.t('pallet.ui.lots.recall-trace'), icon: 'chart', primary: true, run: this.trace },
        ];
    }

    get menu() {
        return [
            { label: this.intl.t('pallet.ui.lots.edit-details'), icon: 'pencil', run: this.edit },
            { label: this.intl.t('pallet.ui.lots.expiry-and-pick-order'), icon: 'calendar', disabled: !this.record?.product, run: this.expiry },
            { label: this.intl.t('pallet.ui.lots.print-lot-labels'), icon: 'tag', run: this.printLabels },
            { label: this.intl.t('pallet.ui.lots.split-lot'), icon: 'fork', disabled: !this.canSplit, run: this.split },
            { label: this.intl.t('pallet.ui.lots.copy-number'), icon: 'copy', run: () => this.copy(this.record.number) },
        ];
    }

    get figures() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        const { received, fulfilled, adjusted, transferred, on_hand: onHand } = record.figures;
        const moves = (row) => this.intl.t('pallet.ui.lots.n-movements', { n: row.movements });
        return [
            { label: this.intl.t('pallet.ui.lots.received'), value: f.num(received.units), note: this.intl.t('pallet.ui.lots.n-receipts', { n: received.movements }) },
            { label: this.intl.t('pallet.ui.lots.fulfilled'), value: f.num(fulfilled.units), note: moves(fulfilled) },
            { label: this.intl.t('pallet.ui.lots.adjusted'), value: f.signed(adjusted.units), note: moves(adjusted) },
            {
                label: this.intl.t('pallet.ui.lots.transferred-away'),
                value: transferred.units ? f.signed(-transferred.units) : f.num(0),
                note: this.loose ? this.intl.t('pallet.ui.lots.n-arrived-without-the-lot', { n: f.num(this.loose) }) : moves(transferred),
                tone: this.loose ? 'pk-t-warn' : '',
            },
            { label: this.intl.t('pallet.ui.lots.on-hand'), value: f.num(onHand), note: [...new Set(record.places.map((place) => place.warehouse))].join(', ') },
        ];
    }

    /* ── Where it is ────────────────────────────────────────────────────── */

    get loose() {
        return (this.record?.untagged ?? []).reduce((sum, row) => sum + row.on_hand, 0);
    }

    get loosePlaces() {
        return [...new Set(this.record.untagged.map((row) => row.warehouse))].join(', ');
    }

    get places() {
        const { record } = this;
        return [
            ...record.places.map((row) => ({
                ...row,
                state:
                    row.status === 'quarantined'
                        ? { text: row.held_by_lot ? this.intl.t('pallet.ui.lots.held-with-the-lot') : this.intl.t('pallet.ui.lots.in-quality-control'), tone: 'pk-vio', dot: true }
                        : { text: this.intl.t('pallet.ui.lots.released'), tone: 'pk-ok', dot: true },
            })),
            ...record.untagged.map((row) => ({ ...row, state: { text: this.intl.t('pallet.ui.lots.without-the-lot'), tone: 'pk-warn', dot: true } })),
        ];
    }

    retag = async () => {
        const { untagged, number } = this.record;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.lots.give-n-units-lot-lot', { n: this.f.num(this.loose), lot: number }),
            body: this.intl.t('pallet.ui.lots.they-came-from-this-lot-by'),
            accept: this.intl.t('pallet.ui.lots.give-them-the-lot'),
            cancel: this.intl.t('pallet.ui.lots.leave-them'),
        });
        const record = isSure && (await this.act('retag', () => this.api.post(`lots/${this.id}/retag`, { rows: untagged.map((row) => row.uuid) })));
        if (record) {
            this.take(record);
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.they-carry-the-lot-now') });
        }
    };

    /* ── What it is ─────────────────────────────────────────────────────── */

    get attributes() {
        const { record, f } = this;
        const first = record.first_receipt;
        return [
            { name: this.intl.t('pallet.ui.lots.product'), value: record.product?.name ?? '—' },
            { name: this.intl.t('pallet.ui.lots.sku'), value: record.product?.sku ?? '—', mono: true },
            { name: this.intl.t('pallet.ui.lots.supplier'), value: record.supplier ?? '—' },
            { name: this.intl.t('pallet.ui.lots.supplier-lot'), value: record.supplier_lot || this.intl.t('pallet.ui.lots.not-captured'), muted: !record.supplier_lot },
            { name: this.intl.t('pallet.ui.lots.made'), value: record.made ? f.fullDate(record.made) : this.intl.t('pallet.ui.lots.not-captured'), muted: !record.made },
            { name: this.intl.t('pallet.ui.lots.expires'), value: record.expires ? f.fullDate(record.expires) : this.intl.t('pallet.ui.lots.none'), muted: !record.expires },
            { name: this.intl.t('pallet.ui.lots.first-receipt'), value: first?.reference ?? (first ? f.fullDate(first.at) : '—'), mono: Boolean(first?.reference), link: first?.link },
            ...(record.split_from ? [{ name: this.intl.t('pallet.ui.lots.split-from'), value: record.split_from.batch_number, mono: true }] : []),
        ];
    }

    addCertificate = async (event) => {
        const [file] = event.target.files;
        event.target.value = '';
        const record =
            file &&
            (await this.act('certificate', async () => {
                const stored = await this.api.attach(file, { subject: { uuid: this.record.uuid, type: 'pallet:batch' }, type: 'pallet_lot_certificate', path: 'pallet-lots' });
                return this.api.post(`lots/${this.id}/certificate`, { file: stored.uuid });
            }));
        if (record) {
            this.take(record);
            this.flow.toast({ text: this.intl.t('pallet.ui.lots.certificate-added') });
        }
    };

    /* ── Movements ──────────────────────────────────────────────────────── */

    get lines() {
        return (this.moves?.rows ?? []).map((row) => {
            const isHold = row.group === 'holds';
            return {
                ...row,
                name: this.typeName(row),
                tone: this.typeTone(row),
                change: isHold ? this.intl.t('pallet.ui.lots.n-held', { n: this.f.num(Math.abs(row.quantity)) }) : this.f.signed(row.quantity),
                changeTone: isHold ? 'pk-muted' : this.changeTone(row.quantity),
                about: row.reference ?? row.reason ?? this.intl.t('pallet.ui.lots.no-document-on-record'),
            };
        });
    }

    showAll = () => {
        this.limit = 500;
        this.read('moves', () => this.api.get(`lots/${this.id}/movements`, { limit: 500 }));
    };

    openLink = (link) => openDocument(this, link);

    /* ── Doing something with it ────────────────────────────────────────── */

    get canSplit() {
        return (this.record?.places ?? []).some((place) => place.free > 0);
    }

    setStatus = (status) =>
        this.flow.sheet(
            'batch/status',
            { record: this.record, status },
            { width: 560, label: this.intl.t('pallet.ui.lots.change-the-lots-status'), onClose: (record) => record && this.take(record) }
        );

    trace = () => {
        this.args.controller.show = 'trace';
    };

    expiry = () => {
        const { controller } = this.args;
        controller.show = 'expiry';
        controller.open = this.record.product.public_id;
    };

    edit = () => this.flow.sheet('batch/edit', { record: this.record }, { width: 560, label: this.intl.t('pallet.ui.lots.edit-details'), onClose: (record) => record && this.take(record) });

    split = () =>
        this.flow.sheet(
            'batch/split',
            { record: this.record },
            {
                width: 560,
                label: this.intl.t('pallet.ui.lots.split-lot'),
                onClose: (record) => {
                    if (record) {
                        this.api.changed('lots', 'stock');
                        this.args.controller.open = record.public_id;
                    }
                },
            }
        );

    printLabels = () => this.flow.sheet('batch/labels', { record: this.record }, { width: 720, label: this.intl.t('pallet.ui.lots.print-lot-labels') });
}
