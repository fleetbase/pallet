import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { withStock } from '../../utils/pk-stock';
import { canOpen } from '../../utils/pk-open';

/** One movement: before, change and after, the document behind it, the movement it pairs with, and the same document's events. */
export default class InventoryMovementComponent extends withStock(PkDocBase) {
    icon = 'history';
    topic = 'movements';
    alsoOn = ['stock'];
    canOpen = canOpen;

    @tracked isRaw = false;

    async load() {
        const body = await this.read('answer', () => this.api.get(`stock-ledger/${this.id}`));
        if (body && !this.isDestroying) {
            this.record = body.movement;
        }
    }

    close = () => {
        this.args.controller.open = '';
    };

    step = (by) => {
        const trail = this.api.trail[this.topic] ?? [];
        const next = trail[trail.indexOf(this.id) + by];
        if (next) {
            this.args.controller.open = next;
        }
    };

    get title() {
        return this.record ? `${this.typeName(this.record)} · ${this.f.signed(this.record.quantity)}` : '';
    }

    get badges() {
        const { record } = this;
        return record
            ? [
                  { text: this.f.label(record.group ?? record.type), tone: this.typeTone(record) },
                  record.pair?.gap && { text: this.intl.t('pallet.ui.ledger.no-matching-movement'), tone: 'pk-warn' },
              ].filter(Boolean)
            : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [{ text: `${this.f.fullDate(record.at)}, ${this.f.time(record.at)}` }, record.by && { text: record.by }, { text: record.public_id, mono: true, copy: true }].filter(Boolean)
            : [];
    }

    get actions() {
        const { record } = this;
        return record && canOpen(record.link)
            ? [{ label: this.intl.t('pallet.ui.ledger.open-name', { name: record.reference }), icon: 'external', primary: true, run: () => this.openLink(record.link) }]
            : [];
    }

    get menu() {
        const { record } = this;
        return record
            ? [
                  {
                      label: this.intl.t('pallet.ui.ledger.open-stock-row'),
                      icon: 'barcode',
                      disabled: !record.stock || record.stock.is_gone,
                      run: () => this.openStock({ public_id: record.stock.id }),
                  },
                  { label: this.intl.t('pallet.ui.ledger.open-product'), icon: 'box', disabled: !record.product_id, run: () => this.openProduct(record) },
                  {
                      label: this.intl.t('pallet.ui.ledger.every-movement-of-this-row'),
                      icon: 'history',
                      disabled: !record.inventory_uuid,
                      run: () => this.openMovements({ row: record.row_id ?? record.inventory_uuid }),
                  },
              ]
            : [];
    }

    get figures() {
        const { record } = this;
        if (!record) {
            return [];
        }
        return record.is_hold
            ? [{ label: this.intl.t('pallet.ui.ledger.units'), value: this.f.num(Math.abs(record.quantity)), note: this.intl.t('pallet.ui.ledger.on-hand-did-not-change') }]
            : [
                  {
                      label: this.intl.t('pallet.ui.ledger.before'),
                      value: this.f.num(record.before, '—'),
                      note: record.before === null ? this.intl.t('pallet.ui.ledger.not-kept') : this.intl.t('pallet.ui.ledger.on-this-stock-row'),
                  },
                  {
                      label: this.intl.t('pallet.ui.ledger.change'),
                      value: this.f.signed(record.quantity),
                      tone: this.changeTone(record.quantity),
                      note: this.intl.t('pallet.ui.ledger.units-2'),
                  },
                  {
                      label: this.intl.t('pallet.ui.ledger.after'),
                      value: this.f.num(record.balance, '—'),
                      note: record.balance === null ? this.intl.t('pallet.ui.ledger.not-kept') : this.intl.t('pallet.ui.ledger.on-this-stock-row'),
                  },
              ];
    }

    get details() {
        const { record } = this;
        return [
            { label: this.intl.t('pallet.ui.ledger.product'), text: record.product ?? this.intl.t('pallet.ui.ledger.deleted-product') },
            { label: this.intl.t('pallet.ui.ledger.sku'), text: record.sku, isMono: true },
            { label: this.intl.t('pallet.ui.ledger.warehouse'), text: record.warehouse },
            { label: this.intl.t('pallet.ui.ledger.location'), text: record.location, isMono: true },
            {
                label: this.intl.t('pallet.ui.ledger.from-and-to'),
                text: record.route && `${record.route[0] ?? this.intl.t('pallet.ui.ledger.unbinned')} → ${record.route[1] ?? this.intl.t('pallet.ui.ledger.unbinned')}`,
            },
            { label: this.intl.t('pallet.ui.ledger.lot'), text: record.lot, isMono: true },
            { label: this.intl.t('pallet.ui.ledger.stock-row'), text: record.stock?.id, isMono: true, note: record.stock?.is_gone ? this.intl.t('pallet.ui.ledger.no-longer-held') : null },
            { label: this.intl.t('pallet.ui.ledger.document'), text: record.reference, isMono: true, note: record.is_inferred ? this.intl.t('pallet.ui.ledger.matched-by-time') : null },
            { label: this.intl.t('pallet.ui.ledger.reason'), text: record.reason },
        ].filter((line) => line.text);
    }

    get gapText() {
        const { pair } = this.record;
        if (pair.kind === 'transfer') {
            const { transfer } = pair;
            return pair.is_out
                ? this.intl.t('pallet.ui.ledger.no-units-arrived-at-place-for', {
                      place: transfer?.to ?? this.intl.t('pallet.ui.ledger.the-other-warehouse'),
                      state: transfer?.received_at ? this.intl.t('pallet.ui.ledger.the-transfer-was-completed-without-them') : this.intl.t('pallet.ui.ledger.the-transfer-is-still-on-its'),
                  })
                : this.intl.t('pallet.ui.ledger.nothing-left-place-for-this-arrival', { place: transfer?.from ?? this.intl.t('pallet.ui.ledger.the-other-warehouse') });
        }
        return this.intl.t('pallet.ui.ledger.a-move-writes-a-minus-and');
    }

    get raw() {
        return JSON.stringify(this.record.raw, null, 2);
    }

    toggleRaw = () => {
        this.isRaw = !this.isRaw;
    };

    openPair = (one) => {
        this.args.controller.open = one.id;
    };
}
