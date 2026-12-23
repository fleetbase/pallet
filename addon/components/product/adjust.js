import { registerDestructor } from '@ember/destroyable';
import PkComponent, { tracked } from '../../utils/pk-component';

const TAKES = ['remove', 'damage', 'expiry', 'loss'];
const SETS = ['correction'];
/** The reason that goes with a type, when the company keeps one by that name. */
const REASONS = { damage: 'Damaged', loss: 'Lost', found: 'Found', expiry: 'Expired', correction: 'Correction', remove: 'Write-off' };

const now = () => {
    const at = new Date();
    return new Date(at.getTime() - at.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};

/**
 * Changes what one stock row holds, with everything the post would write shown first. `@args`: `product`, `row` (the
 * row it starts on), `preset` ({ type, quantity, reason, note }).
 */
export default class ProductAdjustComponent extends PkComponent {
    @tracked stock = null;
    @tracked reasons = [];
    @tracked rules = [];
    @tracked pickedRow = this.args.args.row?.uuid ?? null;
    @tracked place = { warehouse: null, location: null, lot: '', expires: '', variant: null };
    @tracked draft = { type: 'add', quantity: '', reason: '', effective: now(), note: '', reference: '', ...this.args.args.preset };
    @tracked photos = [];
    @tracked preview = null;
    @tracked approval = { person: null, note: '' };

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.draft.quantity !== '' && !this.args.args.preset
                ? {
                      title: this.intl.t('pallet.ui.productflows.leave-without-posting'),
                      body: this.intl.t('pallet.ui.productflows.what-you-typed-is-not-kept'),
                      accept: this.intl.t('pallet.ui.productflows.leave'),
                      cancel: this.intl.t('pallet.ui.productflows.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
        registerDestructor(this, () => this.photos.forEach((photo) => URL.revokeObjectURL(photo.url)));
    }

    /** What the change means to other extensions. */
    get facts() {
        return this.extensions.collect('product', 'facts', this.product, this.extensions.t, 'adjust');
    }

    get product() {
        return this.args.args.product;
    }

    async load() {
        const [stock, settings] = await Promise.all([this.read('stock', () => this.api.get(`products/${this.product.uuid}/stock`)), this.api.get('settings').catch(() => null)]);
        if (this.isDestroying || !stock) {
            return;
        }
        this.reasons = (settings?.settings ?? settings)?.adjustments?.reason_codes ?? [];
        this.rules = (settings?.settings ?? settings)?.adjustments?.reason_rules ?? [];
        if (!this.draft.reason) {
            this.draft = { ...this.draft, reason: this.reasonFor(this.draft.type) };
        }
        if (!this.pickedRow) {
            this.pickedRow = stock.rows[0]?.uuid ?? 'new';
        }
    }

    /* ── Row and type ───────────────────────────────────────────────────── */

    get rows() {
        return this.stock?.rows ?? [];
    }

    get row() {
        return this.rows.find((row) => row.uuid === this.pickedRow);
    }

    get isNew() {
        return this.pickedRow === 'new';
    }

    pickRow = (uuid) => {
        this.pickedRow = uuid;
        this.error = null;
        if (uuid === 'new' && TAKES.includes(this.draft.type)) {
            this.setType('add');
        }
    };

    get types() {
        return [
            { id: 'add', name: this.intl.t('pallet.ui.productflows.add') },
            { id: 'remove', name: this.intl.t('pallet.ui.productflows.remove') },
            { id: 'correction', name: this.intl.t('pallet.ui.productflows.set-to-count') },
            { id: 'damage', name: this.intl.t('pallet.ui.productflows.damage') },
            { id: 'expiry', name: this.intl.t('pallet.ui.productflows.expiry') },
            { id: 'loss', name: this.intl.t('pallet.ui.productflows.loss') },
            { id: 'found', name: this.intl.t('pallet.ui.productflows.found') },
        ].map((type) => ({ ...type, isOff: this.isNew && TAKES.includes(type.id) }));
    }

    get typeName() {
        return this.types.find((type) => type.id === this.draft.type)?.name;
    }

    get typeNote() {
        return {
            add: this.intl.t('pallet.ui.productflows.add-puts-units-on-this-row'),
            remove: this.intl.t('pallet.ui.productflows.remove-takes-units-off-this-row'),
            correction: this.intl.t('pallet.ui.productflows.set-to-count-replaces-the-quantity'),
            damage: this.intl.t('pallet.ui.productflows.damage-removes-stock-and-books-it'),
            expiry: this.intl.t('pallet.ui.productflows.expiry-removes-stock-that-is-past'),
            loss: this.intl.t('pallet.ui.productflows.loss-removes-stock-that-cannot-be'),
            found: this.intl.t('pallet.ui.productflows.found-adds-stock-that-turned-up'),
        }[this.draft.type];
    }

    reasonFor(type) {
        return this.reasons.includes(REASONS[type]) ? REASONS[type] : '';
    }

    setType = (type) => {
        const isDefault = !this.draft.reason || this.draft.reason === this.reasonFor(this.draft.type);
        this.draft = { ...this.draft, type, reason: isDefault ? this.reasonFor(type) : this.draft.reason };
        this.error = null;
    };

    get reasonPicks() {
        const { reason } = this.draft;
        return [...new Set([...this.reasons, reason].filter(Boolean))];
    }

    /** What the reason asks for before it can be posted, when the company set that. */
    get asks() {
        const { evidence } = this.rules.find((rule) => rule.code === this.draft.reason) ?? {};
        const isMissing = { note: !this.draft.note.trim(), reference: !this.draft.reference.trim(), photo: !this.photos.length }[evidence];
        return isMissing
            ? {
                  note: this.intl.t('pallet.ui.productflows.reason-needs-a-note', { reason: this.draft.reason }),
                  reference: this.intl.t('pallet.ui.productflows.reason-needs-a-reference', { reason: this.draft.reason }),
                  photo: this.intl.t('pallet.ui.productflows.reason-needs-a-photo', { reason: this.draft.reason }),
              }[evidence]
            : null;
    }

    get needsVariant() {
        return this.isNew && this.product.has_variants;
    }

    get variants() {
        return (this.product.variants ?? []).map((variant) => ({ ...variant, name: variant.name ?? variant.sku }));
    }

    setPlace = (key, value) => {
        this.place = { ...this.place, [key]: value?.target ? value.target.value : value, ...(key === 'warehouse' ? { location: null } : {}) };
        this.error = null;
    };

    binName = (bin) => bin.bin_number ?? bin.name ?? bin.public_id;

    /* ── Quantity ───────────────────────────────────────────────────────── */

    get quantity() {
        return this.draft.quantity === '' || this.draft.quantity === null ? null : Number(this.draft.quantity);
    }

    get before() {
        return this.row?.on_hand ?? 0;
    }

    get after() {
        const { quantity, before } = this;
        if (quantity === null) {
            return null;
        }
        return SETS.includes(this.draft.type) ? quantity : TAKES.includes(this.draft.type) ? before - quantity : before + quantity;
    }

    get isOver() {
        return this.after !== null && this.after < 0;
    }

    /** Set to count with the number that is really there, when the system has it wrong. */
    setToCount = () => {
        this.draft = { ...this.draft, type: 'correction', quantity: '', reason: this.reasonFor('correction') };
    };

    get hasPlace() {
        const { warehouse, lot, expires, variant } = this.place;
        return Boolean(warehouse && (!this.product.is_lot_tracked || lot.trim()) && (!this.product.is_perishable || expires) && (!this.needsVariant || variant));
    }

    get canPreview() {
        const { quantity } = this;
        const isEnough = quantity !== null && Number.isInteger(quantity) && (SETS.includes(this.draft.type) ? quantity >= 0 : quantity > 0);
        return Boolean(isEnough && !this.isOver && !this.asks && (this.row || (this.isNew && this.hasPlace)));
    }

    get steps() {
        return [
            this.intl.t('pallet.ui.productflows.row-and-type'),
            this.intl.t('pallet.ui.productflows.quantity-and-reason'),
            this.intl.t('pallet.ui.productflows.preview'),
            this.intl.t('pallet.ui.productflows.posted'),
        ];
    }

    get at() {
        return this.preview ? 2 : this.pickedRow ? 1 : 0;
    }

    go = () => {
        this.preview = null;
        this.error = null;
    };

    /* ── Photos ─────────────────────────────────────────────────────────── */

    addPhotos = (event) => {
        const files = [...event.target.files].filter((file) => file.size <= 10 * 1024 * 1024);
        this.photos = [...this.photos, ...files.map((file) => ({ file, name: file.name, url: URL.createObjectURL(file) }))].slice(0, 10);
        event.target.value = '';
    };

    removePhoto = (photo) => {
        URL.revokeObjectURL(photo.url);
        this.photos = this.photos.filter((one) => one !== photo);
    };

    /* ── Preview and post ───────────────────────────────────────────────── */

    get payload() {
        const { draft, place, row } = this;
        const where = row
            ? { inventory_uuid: row.uuid }
            : {
                  warehouse_uuid: place.warehouse.uuid,
                  variant_uuid: place.variant?.uuid ?? null,
                  new_row: { bin_location_uuid: place.location?.uuid ?? null, lot_number: place.lot.trim() || null, expires_at: place.expires || null },
              };
        return {
            product_uuid: this.product.uuid,
            ...where,
            type: draft.type,
            quantity: this.quantity,
            reason: draft.reason || this.typeName,
            reason_code: draft.reason || null,
            note: draft.note || null,
            reference: draft.reference || null,
            effective_at: draft.effective ? new Date(draft.effective).toISOString() : null,
        };
    }

    get rowName() {
        const { row, place } = this;
        return row
            ? [row.warehouse?.name, row.location?.name ?? this.intl.t('pallet.ui.productflows.unbinned'), row.lot].filter(Boolean).join(' · ')
            : [place.warehouse?.name, place.location ? this.binName(place.location) : this.intl.t('pallet.ui.productflows.unbinned'), place.lot].filter(Boolean).join(' · ');
    }

    get warehouseName() {
        return this.row?.warehouse?.name ?? this.place.warehouse?.name;
    }

    get sub() {
        return this.preview
            ? [
                  this.intl.t('pallet.ui.productflows.type-change-at-warehouse', { type: this.typeName, change: this.f.signed(this.preview.change), warehouse: this.warehouseName }),
                  this.draft.reason,
              ]
                  .filter(Boolean)
                  .join(' · ')
            : this.intl.t('pallet.ui.productflows.name-writes-the-ledger', { name: this.product.name });
    }

    look = async () => {
        const preview = await this.act('preview', () => this.api.post('stock-adjustments', { stock_adjustment: this.payload, dry_run: true }));
        if (preview) {
            this.preview = preview;
        }
    };

    get lines() {
        const { on_hand: hand, available, reserved, damaged } = this.preview;
        const line = (label, { before, after }) => ({
            label,
            before: this.f.num(before),
            after: this.f.num(after),
            change: this.f.signed(after - before),
            tone: after < before ? 'pk-t-crit' : after > before ? 'pk-t-ok' : 'pk-muted',
            isSame: after === before,
        });
        return [
            line(this.intl.t('pallet.ui.productflows.on-hand'), hand),
            line(this.intl.t('pallet.ui.productflows.reserved'), { before: reserved, after: reserved }),
            line(this.intl.t('pallet.ui.productflows.available'), available),
            line(this.intl.t('pallet.ui.productflows.damaged'), damaged),
        ];
    }

    get value() {
        const { value, value_known: isKnown, currency } = this.preview;
        return isKnown ? `${value < 0 ? '−' : ''}${this.f.money(Math.abs(value), currency)}` : null;
    }

    get limits() {
        const { units, value } = this.preview.limits ?? {};
        const parts = [
            Number(units) > 0 && this.intl.t('pallet.ui.productflows.count-units', { count: this.f.num(units) }),
            Number(value) > 0 && this.f.money(value, this.preview.currency),
        ].filter(Boolean);
        return parts.length
            ? this.intl.t('pallet.ui.productflows.under-limits', { limits: parts.join(` ${this.intl.t('pallet.ui.productflows.and')} `) })
            : this.intl.t('pallet.ui.productflows.no-limit-is-set');
    }

    get needsApproval() {
        return !this.preview.refusal && this.preview.approval?.required;
    }

    get isReserved() {
        return this.preview?.refusal_kind === 'reserved';
    }

    /** What the row can go down to while its reservations stand. */
    get most() {
        const { reserved, on_hand: hand } = this.preview;
        return SETS.includes(this.draft.type) ? reserved : hand.before - reserved;
    }

    get holdOrders() {
        return [...new Set(this.preview.holds.map((hold) => hold.order).filter(Boolean))].join(', ');
    }

    reduce = () => {
        this.draft = { ...this.draft, quantity: String(this.most) };
        this.look();
    };

    release = async (hold) => {
        if (await this.act('release', () => this.api.post(`inventory-reservations/${hold.id}/release`))) {
            this.api.changed('reservations', 'stock');
            await this.look();
        }
    };

    releaseAndPost = async () => {
        for (const hold of this.preview.holds) {
            if (!(await this.act('release', () => this.api.post(`inventory-reservations/${hold.id}/release`)))) {
                return;
            }
        }
        this.api.changed('reservations');
        await this.look();
        if (this.preview && !this.preview.refusal && !this.needsApproval) {
            await this.post();
        }
    };

    setPerson = (person) => {
        this.approval = { ...this.approval, person };
    };

    post = async () => {
        const { payload, preview, warehouseName, typeName } = this;
        const answer = await this.act('post', async () => {
            const files = [];
            for (const { file } of this.photos) {
                const stored = await this.api.attach(file, {
                    subject: { uuid: this.product.uuid, type: 'pallet:stock-adjustment' },
                    type: 'pallet_stock_adjustment',
                    path: 'pallet-adjustments',
                });
                files.push(stored.uuid);
            }
            return this.api.post('stock-adjustments', {
                stock_adjustment: {
                    ...payload,
                    files,
                    expected_before: payload.inventory_uuid ? preview.on_hand.before : null,
                    assignee_uuid: this.approval.person?.uuid ?? null,
                    approval_note: this.approval.note || null,
                },
            });
        });
        if (!answer) {
            return;
        }

        const adjustment = answer.stock_adjustment ?? answer;
        const { api, flow } = this;
        const change = this.f.signed(preview.change);
        const fail = (error) => flow.toast({ text: api.message(error), tone: 'crit' });
        const reversed = this.intl.t('pallet.ui.productflows.reversed-the-row-holds-what-it');
        api.changed('adjustments', 'stock', 'products');
        flow.toast(
            preview.approval?.required
                ? { text: this.intl.t('pallet.ui.productflows.sent-for-approval-type-change-at', { type: typeName, change, warehouse: warehouseName }) }
                : {
                      text: this.intl.t('pallet.ui.productflows.posted-type-change-at-warehouse-id', {
                          type: typeName.toLowerCase(),
                          change,
                          warehouse: warehouseName,
                          id: adjustment.number ?? adjustment.public_id,
                          name: this.product.name,
                          count: this.f.num(preview.product.after),
                      }),
                      action: {
                          label: this.intl.t('pallet.ui.productflows.reverse'),
                          fn: () =>
                              api
                                  .post(`stock-adjustments/${adjustment.uuid}/reverse`)
                                  .then(() => {
                                      api.changed('adjustments', 'stock', 'products');
                                      flow.toast({ text: reversed });
                                  })
                                  .catch(fail),
                      },
                  }
        );
        this.args.close(adjustment);
    };
}
