import PkDocBase from '../../utils/pk-doc';
import { tracked } from '@glimmer/tracking';
import { withStock } from '../../utils/pk-stock';
import { adjust } from '../../utils/pk-open';

const TONES = { pending: 'pk-warn', posted: 'pk-ok', rejected: 'pk-crit', reversed: 'pk-neu' };

/** One adjustment: the request and the stock as it is now for who decides; afterwards what was posted, by whom, and its way back. */
export default class InventoryAdjustmentDocumentComponent extends withStock(PkDocBase) {
    icon = 'sliders';
    topic = 'adjustments';
    alsoOn = ['stock'];

    @tracked note = '';
    /** Set while a rejection waits for its reason. */
    @tracked wantsReason = false;

    async load() {
        const body = await this.read('answer', () => this.api.get(`stock-adjustments/${this.id}/document`));
        if (body && !this.isDestroying) {
            this.record = body.adjustment;
        }
    }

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

    get isWaiting() {
        return this.record?.state === 'pending';
    }

    get badges() {
        const { record } = this;
        return record
            ? [
                  {
                      text: {
                          pending: this.intl.t('pallet.ui.adjustments.awaiting-approval'),
                          posted: this.intl.t('pallet.ui.adjustments.posted'),
                          rejected: this.intl.t('pallet.ui.adjustments.rejected-2'),
                          reversed: this.intl.t('pallet.ui.adjustments.reversed'),
                      }[record.state],
                      tone: TONES[record.state],
                      dot: true,
                  },
                  record.reason && { text: record.reason, tone: 'pk-neu' },
              ].filter(Boolean)
            : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [
                  { text: record.product ?? this.intl.t('pallet.ui.adjustments.deleted-product') },
                  record.sku && { text: record.sku, mono: true },
                  record.warehouse && { text: record.warehouse },
                  { text: record.public_id, mono: true, copy: true },
              ].filter(Boolean)
            : [];
    }

    get actions() {
        const { record } = this;
        if (!record || this.isWaiting) {
            return [];
        }
        return record.state === 'rejected'
            ? [{ label: this.intl.t('pallet.ui.adjustments.copy-as-new'), icon: 'copy', primary: true, disabled: !record.row_id, run: this.copyAsNew }]
            : [{ label: this.intl.t('pallet.ui.adjustments.reverse'), icon: 'undo', disabled: Boolean(record.cannot_reverse), note: record.cannot_reverse, run: this.reverse }];
    }

    get menu() {
        const { record } = this;
        return record
            ? [
                  { label: this.intl.t('pallet.ui.adjustments.movements-it-wrote'), icon: 'history', run: () => this.openMovements({ q: record.number }) },
                  { label: this.intl.t('pallet.ui.adjustments.open-stock-row'), icon: 'barcode', disabled: !record.row_id, run: () => this.openStock({ public_id: record.row_id }) },
                  { label: this.intl.t('pallet.ui.adjustments.open-product'), icon: 'box', disabled: !record.product_id, run: () => this.openProduct(record) },
                  { rule: true },
                  { label: this.intl.t('pallet.ui.adjustments.copy-as-new'), icon: 'copy', disabled: !record.row_id, run: this.copyAsNew },
              ]
            : [];
    }

    get figures() {
        const { record } = this;
        if (!record) {
            return [];
        }
        const change = {
            label: this.intl.t('pallet.ui.adjustments.change'),
            value: this.f.signed(record.change),
            tone: this.changeTone(record.change),
            note: this.intl.t('pallet.ui.adjustments.units'),
        };
        const value = { label: this.intl.t('pallet.ui.adjustments.value'), value: this.money(record.value, record.currency), note: this.intl.t('pallet.ui.adjustments.at-cost') };
        return this.isWaiting
            ? [
                  change,
                  value,
                  {
                      label: this.intl.t('pallet.ui.adjustments.held'),
                      value: this.f.num(record.held?.quantity ?? 0),
                      note: record.held ? this.intl.t('pallet.ui.adjustments.cannot-be-picked-until-decided') : this.intl.t('pallet.ui.adjustments.nothing-held'),
                  },
              ]
            : [
                  {
                      label: this.intl.t('pallet.ui.adjustments.on-hand'),
                      value: `${this.f.num(record.before, '—')} → ${this.f.num(record.after, '—')}`,
                      note: record.state === 'rejected' ? this.intl.t('pallet.ui.adjustments.never-posted') : this.intl.t('pallet.ui.adjustments.when-it-was-posted'),
                  },
                  change,
                  value,
                  { label: this.intl.t('pallet.ui.adjustments.movements'), value: this.f.num(record.ledger.length), note: this.intl.t('pallet.ui.adjustments.in-the-ledger') },
              ];
    }

    get details() {
        const { record } = this;
        return [
            { label: this.intl.t('pallet.ui.adjustments.reason'), text: record.reason },
            { label: this.intl.t('pallet.ui.adjustments.reference'), text: record.reference },
            { label: this.intl.t('pallet.ui.adjustments.disposal'), text: record.disposal },
            { label: this.intl.t('pallet.ui.adjustments.location'), text: this.placeOf(record) },
            { label: this.intl.t('pallet.ui.adjustments.lot'), text: record.lot },
            { label: this.intl.t('pallet.ui.adjustments.asked-by'), text: record.by && `${record.by} · ${this.f.when(record.at)}` },
            {
                label: record.state === 'rejected' ? this.intl.t('pallet.ui.adjustments.rejected-by') : this.intl.t('pallet.ui.adjustments.approved-by'),
                text: record.decided_by && `${record.decided_by} · ${this.f.when(record.decided_at)}`,
            },
            { label: this.intl.t('pallet.ui.adjustments.note'), text: record.note },
            { label: this.intl.t('pallet.ui.adjustments.note-to-approver'), text: record.ask_note },
        ].filter((line) => line.text);
    }

    get trail() {
        const { record } = this;
        const events = record.trail.map((event) => ({
            ...event,
            key: event.id,
            text: event.action,
            body: event.reason && event.reason !== record.reason ? event.reason : null,
            chips: this.chipsOf(event),
        }));
        const talk = record.comments.map((one) => ({ ...one, key: one.uuid, isTalk: true, text: this.intl.t('pallet.ui.adjustments.comment'), body: one.content, chips: [] }));
        return [...events, ...talk].sort((one, other) => (one.at < other.at ? 1 : -1));
    }

    chipsOf(event) {
        const [old, now] = [event.old ?? {}, event.new ?? {}];
        return [...new Set([...Object.keys(old), ...Object.keys(now)])]
            .filter((key) => old[key] !== now[key] && typeof (now[key] ?? old[key]) !== 'object')
            .slice(0, 4)
            .map((key) => ({ lead: this.f.label(key), from: this.f.text(old[key]), to: this.f.text(now[key]) }));
    }

    reverse = () => this.flow.dialog('inventory/reverse', { id: this.record.uuid, number: this.record.number }, { width: 520, label: this.intl.t('pallet.ui.adjustments.reverse') });

    copyAsNew = () => {
        const { record } = this;
        adjust(this.flow, {
            product: { uuid: record.product_uuid, public_id: record.product_id, name: record.product, sku: record.sku },
            row: { uuid: record.inventory_uuid },
            preset: { type: record.type, quantity: String(Math.abs(record.change)), reason: record.reason, note: record.note ?? '' },
        });
    };

    tell() {
        this.api.changed('adjustments', 'stock', 'products', 'reservations');
    }

    approve = async () => {
        const { record } = this;
        if (await this.act('approve', () => this.api.post(`stock-adjustments/${record.uuid}/approve`, { note: this.note || null }))) {
            this.note = '';
            this.flow.toast({ text: this.intl.t('pallet.ui.adjustments.number-approved-and-posted', { number: record.number }) });
            this.tell();
        }
    };

    reject = async () => {
        if (!this.note.trim()) {
            this.wantsReason = true;
            return;
        }
        const { record } = this;
        if (await this.act('reject', () => this.api.post(`stock-adjustments/${record.uuid}/reject`, { reason: this.note.trim() }))) {
            this.note = '';
            this.flow.toast({ text: this.intl.t('pallet.ui.adjustments.number-rejected-nothing-was-posted', { number: record.number }) });
            this.tell();
        }
    };

    write = (event) => {
        this.note = event.target.value;
        this.wantsReason = false;
    };

    ask = async () => {
        if (this.note.trim() && (await this.act('ask', () => this.api.post(`stock-adjustments/${this.record.uuid}/comments`, { content: this.note.trim() })))) {
            this.note = '';
            this.load();
        }
    };

    openLine = (line) => this.openMovements({ open: line.id, q: this.record.number });
    openOther = (one) => {
        this.args.controller.open = one.id;
    };
}
