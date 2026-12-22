import PkDocBase from '../../utils/pk-doc';
import { withStock } from '../../utils/pk-stock';
import { transfer } from '../../utils/pk-open';

/** One kit build: what it needs and allows while it is a draft; what it used, made and cost once it is built. */
export default class InventoryKitDocumentComponent extends withStock(PkDocBase) {
    icon = 'kit';
    topic = 'kits';
    alsoOn = ['stock'];

    async load() {
        const body = await this.read('answer', () => this.api.get(`kit-builds/${this.id}`));
        if (body && !this.isDestroying) {
            this.record = body.build;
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

    get isDone() {
        return this.record?.status === 'built';
    }

    get isBreak() {
        return this.record?.kind === 'break';
    }

    get badges() {
        const { record } = this;
        return record
            ? [
                  {
                      text: {
                          draft: this.intl.t('pallet.ui.kits.draft'),
                          picked: this.intl.t('pallet.ui.kits.picked'),
                          built: this.intl.t('pallet.ui.kits.built'),
                          broken: this.intl.t('pallet.ui.kits.broken'),
                      }[record.state],
                      tone: { picked: 'pk-info', built: 'pk-ok', broken: 'pk-warn' }[record.state] ?? 'pk-neu',
                      dot: true,
                  },
                  { text: this.isBreak ? this.intl.t('pallet.ui.kits.kit-break') : this.intl.t('pallet.ui.kits.kit-build'), tone: 'pk-neu' },
              ]
            : [];
    }

    get facts() {
        const { record } = this;
        return record
            ? [{ text: record.kit }, record.sku && { text: record.sku, mono: true }, { text: record.warehouse }, record.by && { text: `${record.by} · ${this.f.when(record.at)}` }].filter(
                  Boolean
              )
            : [];
    }

    get plan() {
        return this.record?.plan;
    }

    get canPost() {
        return this.isBreak || this.plan?.buildable >= this.record.quantity;
    }

    get actions() {
        const { record } = this;
        if (!record || this.isDone) {
            return record && !this.isBreak ? [{ label: this.intl.t('pallet.ui.kits.break-kits'), icon: 'split', run: this.breakIt }] : [];
        }
        return [
            { label: this.intl.t('pallet.ui.kits.edit'), icon: 'pencil', run: this.edit },
            record.status === 'draft' && !this.isBreak && { label: this.intl.t('pallet.ui.kits.components-picked'), icon: 'check', disabled: Boolean(this.busy), run: this.pick },
            {
                label: this.isBreak ? this.intl.t('pallet.ui.kits.break-count', { count: record.quantity }) : this.intl.t('pallet.ui.kits.build-count', { count: record.quantity }),
                icon: 'kit',
                primary: true,
                disabled: Boolean(this.busy) || !this.canPost,
                note: this.canPost ? null : this.intl.t('pallet.ui.kits.there-are-components-for-count', { count: this.plan?.buildable ?? 0 }),
                run: this.post,
            },
        ].filter(Boolean);
    }

    get menu() {
        const { record } = this;
        return record
            ? [
                  { label: this.intl.t('pallet.ui.kits.open-the-kit'), icon: 'box', run: () => this.openProduct(record) },
                  this.isDone && { label: this.intl.t('pallet.ui.kits.movements-it-wrote'), icon: 'history', run: () => this.openMovements({ q: record.number }) },
                  !this.isDone && { rule: true },
                  !this.isDone && { label: this.intl.t('pallet.ui.kits.delete-draft'), icon: 'trash', danger: true, run: this.remove },
              ].filter(Boolean)
            : [];
    }

    get figures() {
        const { record } = this;
        if (!record) {
            return [];
        }
        const cost = {
            label: this.intl.t('pallet.ui.kits.unit-cost'),
            value: this.f.money(this.isDone ? record.unit_cost : this.costNow, record.currency),
            note: record.labour_cost
                ? this.intl.t('pallet.ui.kits.with-amount-labour', { amount: this.f.money(record.labour_cost, record.currency) })
                : this.intl.t('pallet.ui.kits.of-one-kit'),
        };
        if (this.isDone) {
            const used = record.ledger.filter((line) => line.type !== 'kit_assembled' && line.type !== 'kit_disassembled').reduce((sum, line) => sum + Math.abs(line.change), 0);
            return [
                {
                    label: this.isBreak ? this.intl.t('pallet.ui.kits.broken') : this.intl.t('pallet.ui.kits.built'),
                    value: this.f.num(record.quantity),
                    note: this.intl.t('pallet.ui.kits.kits-2'),
                },
                {
                    label: this.isBreak ? this.intl.t('pallet.ui.kits.components-back') : this.intl.t('pallet.ui.kits.components-used'),
                    value: this.f.num(used),
                    note: this.intl.t('pallet.ui.kits.units'),
                },
                record.on_hand && { label: this.intl.t('pallet.ui.kits.kits-on-hand'), value: `${this.f.num(record.on_hand[0])} → ${this.f.num(record.on_hand[1])}`, note: record.warehouse },
                cost,
            ].filter(Boolean);
        }
        return [
            { label: this.intl.t('pallet.ui.kits.to-make'), value: this.f.num(record.quantity), note: this.intl.t('pallet.ui.kits.kits-2') },
            !this.isBreak && {
                label: this.intl.t('pallet.ui.kits.can-be-built-now'),
                value: this.f.num(this.plan.buildable),
                tone: this.plan.buildable < record.quantity ? 'pk-t-crit' : 'pk-t-ok',
                note: this.plan.limited_by ? this.intl.t('pallet.ui.kits.limited-by-name', { name: this.plan.limited_by.name }) : '',
            },
            { label: this.intl.t('pallet.ui.kits.goes-to'), value: record.location ?? this.intl.t('pallet.ui.kits.unbinned'), note: record.warehouse },
            cost,
        ].filter(Boolean);
    }

    get costNow() {
        return this.plan?.parts_cost === null || !this.plan ? null : this.plan.parts_cost + (this.record.labour_cost ?? 0);
    }

    edit = () => this.flow.sheet('inventory/kit-editor', { build: this.record, kind: this.record.kind }, { width: 780, label: this.record.number });
    breakIt = () =>
        this.flow.sheet(
            'inventory/kit-editor',
            { kind: 'break', kit: this.record.kit_row, warehouse: this.record.site },
            { width: 780, label: this.intl.t('pallet.ui.kits.break-kits'), onClose: (build) => build && (this.args.controller.open = build.public_id) }
        );
    bring = () =>
        transfer(this.flow, {
            product: { uuid: this.plan.limited_by.product_uuid, public_id: this.plan.limited_by.product_id, name: this.plan.limited_by.name, sku: this.plan.limited_by.sku },
            quantity: this.plan.limited_by.short,
            from: this.plan.elsewhere,
            to: this.record.site,
        });

    pick = async () => {
        if (await this.act('pick', () => this.api.post(`kit-builds/${this.record.uuid}/pick`))) {
            this.api.changed('kits');
        }
    };

    post = async () => {
        const { record } = this;
        if (await this.act('post', () => this.api.post(`kit-builds/${record.uuid}/build`))) {
            this.api.changed('kits', 'stock', 'products');
            this.flow.toast({
                text: this.isBreak ? this.intl.t('pallet.ui.kits.count-kits-broken', { count: record.quantity }) : this.intl.t('pallet.ui.kits.count-kits-built', { count: record.quantity }),
            });
        }
    };

    remove = async () => {
        const { record } = this;
        const sure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.kits.delete-number', { number: record.number }),
            body: this.intl.t('pallet.ui.kits.nothing-was-built-so-no-stock'),
            accept: this.intl.t('pallet.ui.kits.delete-draft'),
            danger: true,
            icon: 'trash',
        });
        if (sure && (await this.act('remove', () => this.api.delete(`kit-builds/${record.uuid}`)))) {
            this.close();
            this.api.changed('kits');
        }
    };
}
