import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { withStock } from '../../utils/pk-stock';
import { canOpen } from '../../utils/pk-open';

/** One stock row: what one product, in one lot, in one location is worth, is promised to, and has been through. */
export default class InventoryDocumentComponent extends withStock(PkDocBase) {
    topic = 'stock';
    alsoOn = ['adjustments', 'reservations', 'transfers', 'counts', 'products'];
    listRoute = 'inventory.index';
    route = 'inventory.index.details';
    canOpen = canOpen;

    @tracked isLetting = null;

    async load() {
        const body = await this.read('answer', () => this.api.get(`stock/${this.id}`));
        if (body && !this.isDestroying) {
            this.record = body.stock;
        }
    }

    get row() {
        return { ...this.record, kind: 'row', item: this.record.product_row };
    }

    get isGone() {
        return Boolean(this.record?.is_gone);
    }

    get staleHolds() {
        return (this.record?.holds ?? []).filter((hold) => hold.is_stale);
    }

    get title() {
        const { record } = this;
        return record?.variant ? `${record.name} · ${record.variant}` : (record?.name ?? '');
    }

    get badges() {
        const { record } = this;
        if (!record) {
            return [];
        }
        if (this.isGone) {
            return [{ text: this.intl.t('pallet.ui.stock.no-longer-held'), tone: 'pk-neu' }];
        }
        return [
            this.stateCell(record),
            record.lot && { text: this.intl.t('pallet.ui.stock.lot-lot', { lot: record.lot }), tone: 'pk-neu' },
            this.staleHolds.length > 0 && { text: this.intl.t('pallet.ui.stock.count-stale-holds', { count: this.staleHolds.length }), tone: 'pk-warn' },
        ].filter(Boolean);
    }

    get facts() {
        const { record } = this;
        return record
            ? [record.sku && { text: record.sku, mono: true }, record.warehouse && { text: record.warehouse }, { text: record.public_id, mono: true, copy: true }].filter(Boolean)
            : [];
    }

    get actions() {
        if (!this.record || this.isGone) {
            return [];
        }
        const { row } = this;
        const adjust = { label: this.intl.t('pallet.ui.stock.adjust'), icon: 'sliders', run: () => this.adjustRow(row) };
        if (row.state === 'expired') {
            return [adjust, { label: this.intl.t('pallet.ui.stock.write-off'), icon: 'trash', primary: true, run: () => this.writeOff(row) }];
        }
        return row.location_uuid || !row.on_hand
            ? [
                  { label: this.intl.t('pallet.ui.stock.move'), icon: 'move', disabled: !row.on_hand, run: () => this.moveRow(row) },
                  { ...adjust, primary: true },
              ]
            : [adjust, { label: this.intl.t('pallet.ui.stock.put-away'), icon: 'download', primary: true, run: () => this.putAwayRow(row) }];
    }

    get menu() {
        if (!this.record || this.isGone) {
            return [];
        }
        const { row } = this;
        return [
            row.location_uuid ? null : { label: this.intl.t('pallet.ui.stock.move-or-relocate'), icon: 'move', note: 'M', disabled: !row.on_hand, run: () => this.moveRow(row) },
            { label: this.intl.t('pallet.ui.stock.transfer-to-a-warehouse'), icon: 'truck', note: 'T', disabled: !row.available, run: () => this.transferRow(row) },
            { label: this.intl.t('pallet.ui.stock.count-this-row'), icon: 'clipboard', note: 'C', run: () => this.countRow(row) },
            { label: this.intl.t('pallet.ui.stock.reserve-or-hold'), icon: 'lock', note: 'H', disabled: !row.available, run: () => this.holdRow(row) },
            { label: this.intl.t('pallet.ui.lots.put-in-quality-control'), icon: 'shield', disabled: !row.available, run: () => this.quarantineRow(row) },
            { label: this.intl.t('pallet.ui.stock.set-reorder-point'), icon: 'bell', run: () => this.thresholds(row) },
            { rule: true },
            { label: this.intl.t('pallet.ui.stock.movements'), icon: 'history', run: () => this.openMovements({ row: row.public_id }) },
            { label: this.intl.t('pallet.ui.stock.open-product'), icon: 'box', run: () => this.openProduct(row) },
            row.location_id && { label: this.intl.t('pallet.ui.stock.open-location'), icon: 'pin', run: () => this.openRoute('facilities.locations.index.details', row.location_id) },
        ].filter(Boolean);
    }

    /** The letters beside the menu's items. */
    onLetter = (event) => {
        const { key, target, metaKey, ctrlKey, altKey } = event;
        const isTyping = target.closest?.('input,textarea,select,[contenteditable]');
        if (metaKey || ctrlKey || altKey || isTyping || this.flow.entries.length || !this.record || this.isGone) {
            return;
        }
        const { row } = this;
        const run = { m: row.on_hand && this.moveRow, t: row.available && this.transferRow, c: this.countRow, h: row.available && this.holdRow }[key];
        if (run) {
            event.preventDefault();
            run(row);
        }
    };

    constructor() {
        super(...arguments);
        window.addEventListener('keydown', this.onLetter);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        window.removeEventListener('keydown', this.onLetter);
    }

    get figures() {
        const { record } = this;
        if (!record || this.isGone) {
            return [];
        }
        const num = (label, value, tone, note) => ({ label, value: this.f.num(value), tone, note: note ?? '' });
        return [
            num(
                this.intl.t('pallet.ui.stock.on-hand'),
                record.on_hand,
                '',
                record.damaged ? this.intl.t('pallet.ui.stock.count-damaged', { count: this.f.num(record.damaged) }) : this.intl.t('pallet.ui.stock.units-2')
            ),
            num(
                this.intl.t('pallet.ui.stock.reserved'),
                record.reserved,
                '',
                record.picking ? this.intl.t('pallet.ui.stock.count-on-pick-lists', { count: this.f.num(record.picking) }) : this.intl.t('pallet.ui.stock.for-orders')
            ),
            num(this.intl.t('pallet.ui.stock.available'), record.available, record.available ? 'pk-t-ok' : '', this.intl.t('pallet.ui.stock.to-promise')),
            num(this.intl.t('pallet.ui.stock.quarantined'), record.quarantined, record.quarantined ? 'pk-t-warn' : '', this.intl.t('pallet.ui.stock.not-for-sale')),
            num(this.intl.t('pallet.ui.stock.in-transit'), record.in_transit, '', this.intl.t('pallet.ui.stock.to-this-warehouse')),
            num(this.intl.t('pallet.ui.stock.on-order'), record.on_order, '', this.intl.t('pallet.ui.stock.to-this-warehouse')),
        ];
    }

    get where() {
        const { record } = this;
        return [
            { label: this.intl.t('pallet.ui.stock.warehouse'), text: record.warehouse },
            { label: this.intl.t('pallet.ui.stock.zone'), text: record.zone ?? '—' },
            { label: this.intl.t('pallet.ui.stock.location'), text: this.placeOf(record), isMono: Boolean(record.location) },
            record.suggested && { label: this.intl.t('pallet.ui.stock.suggested'), text: record.suggested.name, isMono: true, note: record.suggested.why },
        ].filter(Boolean);
    }

    get tracking() {
        const { record } = this;
        return [
            { label: this.intl.t('pallet.ui.stock.lot'), text: record.lot ?? '—', isMono: Boolean(record.lot) },
            { label: this.intl.t('pallet.ui.stock.expiry'), text: record.expires ? this.f.fullDate(record.expires) : this.intl.t('pallet.ui.stock.none') },
            record.serial && { label: this.intl.t('pallet.ui.stock.serial'), text: record.serial, isMono: true },
            { label: this.intl.t('pallet.ui.stock.received'), text: this.f.date(record.received_at) },
            {
                label: this.intl.t('pallet.ui.stock.last-counted'),
                text: record.counted ? this.f.date(record.counted.at) : this.intl.t('pallet.ui.stock.never'),
                link: record.counted?.count_id && { kind: 'count', id: record.counted.count_id },
                note: record.counted?.count,
            },
        ].filter(Boolean);
    }

    get limits() {
        const { record } = this;
        const from = {
            warehouse: this.intl.t('pallet.ui.stock.set-for-this-warehouse'),
            row: this.intl.t('pallet.ui.stock.set-on-this-row'),
            product: this.intl.t('pallet.ui.stock.from-the-product'),
        }[record.reorder_from];
        return [
            { label: this.intl.t('pallet.ui.stock.minimum'), text: this.f.num(record.min, '—') },
            { label: this.intl.t('pallet.ui.stock.reorder-point'), text: this.f.num(record.reorder_point, '—'), note: from ?? this.intl.t('pallet.ui.stock.none-set') },
            { label: this.intl.t('pallet.ui.stock.maximum'), text: this.f.num(record.max, '—') },
            { label: this.intl.t('pallet.ui.stock.unit-cost'), text: this.money(record.cost, record.currency) },
            { label: this.intl.t('pallet.ui.stock.value'), text: this.money(record.value, record.currency) },
            record.supplier && { label: this.intl.t('pallet.ui.stock.supplier'), text: record.supplier },
        ].filter(Boolean);
    }

    get checks() {
        const { record } = this;
        const [count] = record.open_counts;
        return [
            {
                label: this.intl.t('pallet.ui.stock.reservations'),
                text: record.holds.length ? this.intl.t('pallet.ui.stock.count-active', { count: record.holds.length }) : this.intl.t('pallet.ui.stock.none'),
            },
            {
                label: this.intl.t('pallet.ui.stock.quality'),
                text:
                    record.state === 'quarantined'
                        ? this.intl.t('pallet.ui.stock.quarantined')
                        : record.state === 'expired'
                          ? this.intl.t('pallet.ui.stock.expired')
                          : this.intl.t('pallet.ui.stock.released'),
            },
            {
                label: this.intl.t('pallet.ui.stock.cycle-count'),
                text: count ? count.number : this.intl.t('pallet.ui.stock.not-in-an-open-count'),
                link: count && { kind: 'count', id: count.id },
            },
            { label: this.intl.t('pallet.ui.stock.on-pick-lists'), text: this.f.num(record.picking) },
        ];
    }

    get isDue() {
        return Boolean(this.record.count_every && (!this.record.counted || this.record.overdue > 0));
    }

    letGo = async (hold) => {
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.stock.release-number', { number: hold.number }),
            body: this.intl.t('pallet.ui.stock.count-units-go-back-to-available', { count: hold.quantity }),
            accept: this.intl.t('pallet.ui.stock.release'),
            icon: 'undo',
        });
        if (sure && (await this.act('release', () => this.api.post(`inventory-reservations/${hold.id}/release`)))) {
            this.api.changed('reservations', 'stock');
            this.flow.toast({ text: this.intl.t('pallet.ui.stock.released-count-units-of-name', { count: hold.quantity, name: this.title }) });
        }
    };

    openRow = (line) => this.openRoute('inventory.movements', { queryParams: { open: line.id, row: this.record.public_id, view: 'all', q: '', product: '', pair: '', page: 1 } });
}
