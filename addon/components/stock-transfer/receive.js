import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';

/** Takes in what arrived, line by line. What differs from the shipment stays on the transfer until it is resolved. */
export default class StockTransferReceiveComponent extends DocStage {
    @tracked typed = this.start;
    @tracked condition = this.record.receipt?.condition ?? '';
    @tracked kept = this.record.receipt_photos ?? [];
    @tracked photos = [];
    @tracked places = null;
    @tracked current = null;

    constructor() {
        super(...arguments);
        this.read('places', () => this.api.get(`transfers/${this.record.public_id}/receiving`));
        registerDestructor(this, () => this.photos.forEach((photo) => URL.revokeObjectURL(photo.url)));
    }

    /** What was typed and kept last time. */
    get start() {
        return Object.fromEntries((this.record.receipt?.lines ?? []).map((line) => [line.uuid, { received: line.received ?? '', damaged: line.damaged ?? '', to: line.to_bin ?? null }]));
    }

    get lines() {
        return this.record.items
            .filter((item) => item.outstanding > 0 || item.shipped > 0)
            .map((item) => {
                const { received = '', damaged = '', to } = this.typed[item.uuid] ?? {};
                const waiting = item.outstanding;
                const isCounted = received !== '' && received !== null;
                const gap = isCounted ? Number(received) - waiting : 0;
                const broken = Number(damaged) || 0;
                const isWrong = broken > Number(received || 0);
                const parts = [
                    gap < 0 && { text: this.intl.t('pallet.ui.transfers.n-short', { n: this.f.num(-gap) }), tone: 'pk-t-crit' },
                    gap > 0 && { text: this.intl.t('pallet.ui.transfers.n-over', { n: this.f.num(gap) }), tone: 'pk-t-warn' },
                    broken > 0 && { text: this.intl.t('pallet.ui.transfers.n-damaged', { n: this.f.num(broken) }), tone: 'pk-t-crit' },
                ].filter(Boolean);
                return { ...item, waiting, received, damaged, isCounted, gap, broken, isWrong, parts, place: to === undefined ? (this.places?.lines[item.uuid] ?? null) : to };
            });
    }

    get totals() {
        const sum = (of) => this.lines.reduce((total, line) => total + of(line), 0);
        const received = sum((line) => Number(line.received) || 0);
        const damaged = sum((line) => line.broken);
        return {
            shipped: sum((line) => line.waiting),
            received,
            good: received - damaged,
            damaged,
            short: sum((line) => (line.isCounted ? Math.max(0, -line.gap) : line.waiting)),
            over: sum((line) => Math.max(0, line.gap)),
        };
    }

    get differences() {
        return this.lines.filter((line) => line.parts.length || (!line.isCounted && line.waiting > 0)).length;
    }

    get uncounted() {
        return this.lines.filter((line) => !line.isCounted && line.waiting > 0).length;
    }

    get badges() {
        return this.totals.received && this.differences ? [{ text: this.intl.t('pallet.ui.transfers.n-differences', { n: this.differences }), tone: 'pk-warn' }] : [];
    }

    get actions() {
        const isOff = Boolean(this.busy) || !this.totals.received || this.lines.some((line) => line.isWrong);
        return [
            { label: this.intl.t('pallet.ui.transfers.back'), run: this.doc.stopReceiving },
            { label: this.intl.t('pallet.ui.transfers.save-progress'), run: this.keep, disabled: Boolean(this.busy) },
            {
                label:
                    this.totals.received && this.differences
                        ? this.intl.t('pallet.ui.transfers.receive-with-n-differences', { n: this.differences })
                        : this.intl.t('pallet.ui.transfers.receive-n', { n: this.f.num(this.totals.received) }),
                icon: 'check',
                primary: true,
                run: this.receive,
                disabled: isOff || Boolean(this.places?.refusal),
            },
        ];
    }

    get facts() {
        const { totals, f } = this;
        return [
            { name: this.intl.t('pallet.ui.transfers.shipped'), value: f.num(totals.shipped) },
            { name: this.intl.t('pallet.ui.transfers.received-good'), value: f.num(totals.good) },
            { name: this.intl.t('pallet.ui.transfers.short'), value: f.num(totals.short), tone: totals.short ? 'pk-t-crit' : '' },
            { name: this.intl.t('pallet.ui.transfers.over'), value: f.num(totals.over), tone: totals.over ? 'pk-t-warn' : '' },
            { name: this.intl.t('pallet.ui.transfers.damaged'), value: f.num(totals.damaged), tone: totals.damaged ? 'pk-t-crit' : '' },
        ];
    }

    type = (line, key, event) => {
        const { value } = event.target;
        this.current = line.uuid;
        this.setLine(line.uuid, { [key]: value === '' ? '' : Math.max(0, parseInt(value, 10) || 0) });
    };

    setLine(uuid, patch) {
        this.typed = { ...this.typed, [uuid]: { ...this.typed[uuid], ...patch } };
    }

    place = (line, to) => this.setLine(line.uuid, { to });

    binName = (bin) => bin.bin_number ?? bin.name;

    asShipped = () => {
        this.typed = Object.fromEntries(this.lines.map((line) => [line.uuid, { ...this.typed[line.uuid], received: line.waiting, damaged: this.typed[line.uuid]?.damaged ?? '' }]));
    };

    found = ({ kind, record }) => {
        if (kind === 'location' && this.current) {
            if (record.other_warehouse) {
                return { text: this.intl.t('pallet.ui.transfers.that-is-in-warehouse', { warehouse: record.warehouse }), tone: 'pk-crit' };
            }
            this.setLine(this.current, { to: { uuid: record.uuid, name: record.name } });
            return { text: this.intl.t('pallet.ui.transfers.put-to-place', { place: record.name }), tone: 'pk-ok' };
        }
        const product = kind === 'product' ? record.uuid : record.product?.uuid;
        const fits = this.lines.filter((line) => line.product?.uuid === product && (kind !== 'lot' || !line.lot || line.lot.split(', ').includes(record.name)));
        const line = fits.find((one) => (Number(one.received) || 0) < one.waiting) ?? fits[0];
        if (!line) {
            return { text: this.intl.t('pallet.ui.transfers.not-on-this-transfer'), tone: 'pk-crit' };
        }
        const now = (Number(line.received) || 0) + 1;
        this.current = line.uuid;
        this.setLine(line.uuid, { received: now });
        return { text: this.intl.t('pallet.ui.transfers.line-line-now-of-all', { line: line.line, now, all: line.waiting }), tone: now > line.waiting ? 'pk-warn' : 'pk-ok' };
    };

    addPhotos = (event) => {
        this.photos = [...this.photos, ...[...event.target.files].map((file) => ({ file, name: file.name, url: URL.createObjectURL(file) }))].slice(0, 10);
        event.target.value = '';
    };

    removePhoto = (photo) => {
        URL.revokeObjectURL(photo.url);
        this.photos = this.photos.filter((one) => one !== photo);
    };

    async payload() {
        const { uuid } = this.record;
        const stored = [];
        for (const photo of this.photos) {
            const file = await this.api.attach(photo.file, { subject: { uuid, type: 'pallet:stock-transfer' }, type: 'pallet_stock_transfer', path: 'pallet-transfers' });
            stored.push({ uuid: file.uuid, name: photo.name, url: photo.url });
        }
        this.kept = [...this.kept, ...stored];
        this.photos = [];
        return {
            condition: this.condition,
            photos: this.kept.map((file) => file.uuid),
            lines: this.lines
                .filter((line) => line.isCounted)
                .map((line) => ({ uuid: line.uuid, received: Number(line.received), damaged: line.broken, to: line.place?.uuid ?? null, to_bin: line.place ?? null })),
        };
    }

    send(name, extra) {
        return this.act(name, async () => this.api.post(`transfers/${this.record.public_id}/receive`, { ...(await this.payload()), ...extra }));
    }

    keep = async () => {
        const record = await this.send('keep', { keep: true });
        if (record) {
            this.doc.record = record;
            this.flow.toast({ text: this.intl.t('pallet.ui.transfers.saved-nothing-has-been-received-yet') });
        }
    };

    receive = async () => {
        const { totals, record, f, uncounted } = this;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.transfers.receive-n-units-at-to', { n: f.num(totals.received), to: record.to?.name }),
            body: uncounted
                ? this.intl.t('pallet.ui.transfers.n-lines-have-no-count-and', { n: uncounted })
                : this.differences
                  ? this.intl.t('pallet.ui.transfers.the-differences-stay-on-the-transfer')
                  : this.intl.t('pallet.ui.transfers.everything-that-was-shipped-is-accounted'),
            accept: this.intl.t('pallet.ui.transfers.receive-n', { n: f.num(totals.received) }),
            cancel: this.intl.t('pallet.ui.transfers.not-yet'),
            icon: 'inbox',
        });
        if (!isSure) {
            return;
        }
        const done = await this.send('receive');
        if (done) {
            this.doc.stopReceiving();
            this.doc.take(done);
            this.flow.toast({
                text: done.open.length
                    ? this.intl.t('pallet.ui.transfers.received-n-to-resolve', { n: done.open.length })
                    : this.intl.t('pallet.ui.transfers.number-received-and-closed', { number: done.number }),
            });
        }
    };
}
