import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';
import { fromField, toField } from '../../utils/local-time';

const NAMED = { zone: 'zones', class: 'classes', locations: 'locations', products: 'products' };

/** Plans a count: what is counted and by which rules, with the lines it would have. `@args`: `product`, `warehouse`, `locations` or `zone`. */
export default class CycleCountPlanComponent extends PkComponent {
    @tracked draft = { warehouse: null, scheduled: toField(new Date(Date.now() + 3600000)), due: '', repeat: '', notes: '' };
    @tracked kind = 'zone';
    /** What is picked for each kind of scope: zones, classes, locations and products as records. */
    @tracked chosen = { zones: [], classes: [], locations: [], products: [] };
    @tracked days = 30;
    @tracked rules = { blind: true, freeze: true, units: 2, percent: 2, include_empty: true, lots: true };
    @tracked scopes = null;
    @tracked preview = null;
    @tracked isChanged = false;
    #timer = null;

    constructor() {
        super(...arguments);
        this.start();
        this.args.guard?.(() =>
            this.isChanged && this.preview
                ? {
                      title: this.intl.t('pallet.ui.counts.leave-without-planning-it'),
                      body: this.intl.t('pallet.ui.counts.what-you-chose-is-not-kept'),
                      accept: this.intl.t('pallet.ui.counts.leave'),
                      cancel: this.intl.t('pallet.ui.counts.keep-editing'),
                      icon: 'warning',
                  }
                : null
        );
        registerDestructor(this, () => clearTimeout(this.#timer));
    }

    async start() {
        await Promise.resolve();
        const { warehouse, product, locations = [], zone, row } = this.args.args;
        this.chosen = { ...this.chosen, products: product ? [product] : [], locations: locations ?? [], zones: zone ? [zone] : [] };
        this.kind = product ? 'products' : locations?.length ? 'locations' : 'zone';
        const place = warehouse ?? row?.warehouse ?? locations?.[0]?.warehouse;
        if (place) {
            this.setWarehouse(place);
        }
    }

    didPut(field) {
        this.isChanged = true;
        if (field === 'rules') {
            this.look();
        }
    }

    setWarehouse = async (warehouse) => {
        const isOther = this.draft.warehouse && this.draft.warehouse.uuid !== warehouse?.uuid;
        this.draft = { ...this.draft, warehouse };
        if (isOther) {
            this.chosen = { ...this.chosen, zones: [], locations: [] };
        }
        const scopes = warehouse && (await this.read('scopes', () => this.api.get('counts/scopes', { warehouse: warehouse.uuid })));
        if (scopes && !this.isDestroying) {
            this.rules = { ...this.rules, ...scopes.rules };
            this.look();
        }
    };

    /* ── What to count ──────────────────────────────────────────────────── */

    get kinds() {
        return [
            { id: 'zone', name: this.intl.t('pallet.ui.counts.zone') },
            { id: 'class', name: this.intl.t('pallet.ui.counts.abc-class') },
            { id: 'locations', name: this.intl.t('pallet.ui.counts.locations') },
            { id: 'products', name: this.intl.t('pallet.ui.counts.products') },
            { id: 'variance', name: this.intl.t('pallet.ui.counts.off-last-time') },
            { id: 'stale', name: this.intl.t('pallet.ui.counts.not-counted-lately') },
            { id: 'all', name: this.intl.t('pallet.ui.counts.everything') },
        ];
    }

    setKind = (kind) => {
        this.kind = kind;
        this.isChanged = true;
        this.look();
    };

    get zones() {
        return (this.scopes?.zones ?? []).map((zone) => ({ ...zone, isOn: this.chosen.zones.some((one) => one.uuid === zone.uuid) }));
    }

    get classes() {
        return (this.scopes?.classes ?? []).map((row) => ({ ...row, isOn: this.chosen.classes.includes(row.class) }));
    }

    flip = (key, value) => {
        const same = (one) => (one.uuid ?? one) === (value.uuid ?? value);
        const list = this.chosen[key];
        this.chosen = { ...this.chosen, [key]: list.some(same) ? list.filter((one) => !same(one)) : [...list, value] };
        this.isChanged = true;
        this.look();
    };

    add = (key, value) => value && !this.chosen[key].some((one) => one.uuid === value.uuid) && this.flip(key, value);

    nameOf = (one) => one.bin_number ?? one.name;

    skuOf = (one) => one.sku;

    setDays = (event) => {
        this.days = Math.max(1, parseInt(event.target.value, 10) || 1);
        this.look();
    };

    get scope() {
        const key = NAMED[this.kind];
        return { kind: this.kind, ...(key ? { [key]: this.chosen[key].map((one) => one.uuid ?? one) } : {}), ...(this.kind === 'stale' ? { days: this.days } : {}) };
    }

    get hasScope() {
        const key = NAMED[this.kind];
        return Boolean(this.draft.warehouse) && (!key || this.chosen[key].length > 0);
    }

    get sub() {
        const name = this.kinds.find((kind) => kind.id === this.kind).name;
        return [name, this.draft.warehouse?.name].filter(Boolean).join(' · ');
    }

    /* ── Rules ──────────────────────────────────────────────────────────── */

    get toggles() {
        return [
            { key: 'blind', name: this.intl.t('pallet.ui.counts.blind-count'), note: this.intl.t('pallet.ui.counts.counters-never-see-the-expected-quantity') },
            { key: 'freeze', name: this.intl.t('pallet.ui.counts.freeze-locations-while-counting'), note: this.intl.t('pallet.ui.counts.picks-and-put-away-there-wait') },
            { key: 'include_empty', name: this.intl.t('pallet.ui.counts.include-empty-locations'), note: this.intl.t('pallet.ui.counts.catches-stock-nobody-recorded') },
            { key: 'lots', name: this.intl.t('pallet.ui.counts.count-lots-separately'), note: this.intl.t('pallet.ui.counts.one-line-for-each-lot-in') },
        ].map((rule) => ({ ...rule, isOn: Boolean(this.rules[rule.key]) }));
    }

    flipRule = (key) => this.put('rules', key, !this.rules[key]);

    /* ── The lines it would have ────────────────────────────────────────── */

    look() {
        clearTimeout(this.#timer);
        if (!this.hasScope) {
            this.preview = null;
            return;
        }
        this.#timer = setTimeout(() => {
            this.loadError = null;
            this.read('preview', () => this.api.post('counts/preview', { warehouse: this.draft.warehouse.uuid, scope: this.scope, rules: this.rules }));
        }, 220);
    }

    get total() {
        const { preview, f } = this;
        return preview
            ? [
                  this.intl.t('pallet.ui.counts.n-locations', { n: preview.locations }),
                  this.intl.t('pallet.ui.counts.n-products', { n: preview.products }),
                  preview.units === null ? null : this.intl.t('pallet.ui.counts.n-units', { n: f.num(preview.units) }),
              ]
                  .filter(Boolean)
                  .join(' · ')
            : '';
    }

    get picking() {
        return (this.preview?.picking ?? []).map((list) => list.number).join(', ');
    }

    save = async () => {
        const { warehouse, scheduled, due, repeat, notes } = this.draft;
        const made = await this.act('save', () =>
            this.api.post('counts', { warehouse: warehouse.uuid, scope: this.scope, rules: this.rules, scheduled_at: fromField(scheduled), due_at: fromField(due), repeat, notes })
        );
        if (made) {
            this.isChanged = false;
            this.api.changed('counts');
            this.flow.toast({ text: this.intl.t('pallet.ui.counts.number-planned', { number: made.count.number }) });
            this.args.close(made.count);
        }
    };
}
