import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';

const BLANK = { when_type: 'any', when_value: null, target_type: 'type', target_value: 'pick', choose_by: 'priority', is_on: true };
let counter = 0;

/** How a warehouse runs itself: where receipts go, what leaves first, what may share a location, where picking starts. */
export default class WarehouseTabRulesComponent extends PkComponent {
    @tracked body = null;
    @tracked rules = [];
    @tracked settings = null;
    @tracked saved = '';
    @tracked dragged = null;
    @tracked test = { product: null, quantity: 1, lot: '' };
    @tracked answer = null;

    constructor() {
        super(...arguments);
        this.load();
        window.addEventListener('keydown', this.onKey);
        registerDestructor(this, () => window.removeEventListener('keydown', this.onKey));
        this.args.doc.guard = () => this.changes > 0;
        registerDestructor(this, () => (this.args.doc.guard = null));
    }

    get doc() {
        return this.args.doc;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`warehouses/${this.doc.id}/rules`));
        if (body && !this.isDestroying) {
            this.take(body);
        }
    };

    take(body) {
        this.body = body;
        this.rules = body.rules.map((rule) => ({ ...rule, key: ++counter }));
        this.settings = body.settings;
        this.saved = this.written;
        this.error = null;
    }

    get written() {
        return JSON.stringify([this.plainRules, this.settings]);
    }

    get plainRules() {
        return this.rules.map(({ key, ...rule }) => rule); // eslint-disable-line no-unused-vars
    }

    /** How many things differ from what is saved: each rule, the order, and each setting. */
    get changes() {
        if (!this.saved || this.saved === this.written) {
            return 0;
        }
        const [rules, settings] = JSON.parse(this.saved);
        const now = this.plainRules;
        const flat = (group, at = '') => Object.entries(group ?? {}).flatMap(([key, value]) => (value && typeof value === 'object' ? flat(value, `${at}${key}.`) : [[`${at}${key}`, value]]));
        const was = Object.fromEntries(flat(settings));
        const changed = flat(this.settings).filter(([key, value]) => was[key] !== value).length;
        const moved =
            rules.length + now.length ? [...Array(Math.max(rules.length, now.length)).keys()].filter((index) => JSON.stringify(rules[index]) !== JSON.stringify(now[index])).length : 0;
        return changed + moved;
    }

    discard = () => this.take(this.body);

    save = async () => {
        if (!this.changes) {
            return;
        }
        const body = await this.act('save', () => this.api.put(`warehouses/${this.doc.id}/rules`, { rules: this.plainRules, settings: this.settings }));
        if (body) {
            this.take(body);
            this.api.changed('warehouses');
            this.flow.toast(this.intl.t('pallet.ui.warehousedoc.rules-saved'));
        }
    };

    onKey = (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 's' && !this.flow.entries.length) {
            event.preventDefault();
            this.save();
        }
    };

    /* ── Put-away rules ─────────────────────────────────────────────────── */

    get whens() {
        return [
            { id: 'quality_check', label: this.intl.t('pallet.ui.warehousedoc.product-needs-a-quality-check') },
            { id: 'same_product', label: this.intl.t('pallet.ui.warehousedoc.the-product-is-in-a-location') },
            { id: 'quantity', label: this.intl.t('pallet.ui.warehousedoc.quantity-is-at-least'), kind: 'number', unit: this.doc.info.figures.unit },
            { id: 'expires_within', label: this.intl.t('pallet.ui.warehousedoc.expires-within'), kind: 'number', unit: this.intl.t('pallet.ui.warehousedoc.days') },
            { id: 'perishable', label: this.intl.t('pallet.ui.warehousedoc.product-is-perishable') },
            { id: 'category', label: this.intl.t('pallet.ui.warehousedoc.category-is'), kind: 'category' },
            { id: 'any', label: this.intl.t('pallet.ui.warehousedoc.any-other-receipt') },
        ];
    }

    get targets() {
        return [
            { id: 'same', label: this.intl.t('pallet.ui.warehousedoc.that-location') },
            { id: 'type', label: this.intl.t('pallet.ui.warehousedoc.location-type') },
            { id: 'zone', label: this.intl.t('pallet.ui.warehousedoc.zone') },
            { id: 'location', label: this.intl.t('pallet.ui.warehousedoc.location') },
        ];
    }

    get chooses() {
        return [
            { id: 'priority', label: this.intl.t('pallet.ui.warehousedoc.lowest-priority-number') },
            { id: 'empty', label: this.intl.t('pallet.ui.warehousedoc.first-empty-one') },
            { id: 'most_room', label: this.intl.t('pallet.ui.warehousedoc.most-room') },
            { id: 'least_room', label: this.intl.t('pallet.ui.warehousedoc.least-room-that-fits') },
            { id: 'front', label: this.intl.t('pallet.ui.warehousedoc.front-shelves-first') },
        ];
    }

    get lines() {
        return this.rules.map((rule, index) => {
            const when = this.whens.find((candidate) => candidate.id === rule.when_type);
            return {
                ...rule,
                index,
                number: index + 1,
                isNumber: when?.kind === 'number',
                isCategory: when?.kind === 'category',
                unit: when?.unit,
                options: this.optionsFor(rule.target_type),
                isFixed: ['same', 'location'].includes(rule.target_type),
            };
        });
    }

    optionsFor(type) {
        const { types, zones, locations } = this.body;
        return (
            {
                type: types.map((id) => ({ id, label: this.f.label(id) })),
                zone: zones.map((zone) => ({ id: zone.uuid, label: zone.code || zone.name })),
                location: locations.map((place) => ({ id: place.uuid, label: place.name })),
            }[type] ?? []
        );
    }

    patch(index, values) {
        this.rules = this.rules.map((rule, at) => (at === index ? { ...rule, ...values } : rule));
        this.error = null;
    }

    setRule = (line, key, event) => {
        const { value } = event.target;
        if (key === 'when_type') {
            this.patch(line.index, { when_type: value, when_value: null });
        } else if (key === 'target_type') {
            this.patch(line.index, { target_type: value, target_value: this.optionsFor(value)[0]?.id ?? null });
        } else {
            this.patch(line.index, { [key]: value || null });
        }
    };

    toggleRule = (line) => this.patch(line.index, { is_on: !line.is_on });

    add = () => {
        this.rules = [...this.rules, { ...BLANK, uuid: null, key: ++counter }];
    };

    drop = (line) => {
        this.rules = this.rules.filter((_, index) => index !== line.index);
    };

    place(from, to) {
        if (from === to || to < 0 || to >= this.rules.length) {
            return;
        }
        const rules = [...this.rules];
        rules.splice(to, 0, ...rules.splice(from, 1));
        this.rules = rules;
    }

    nudge = (line, event) => {
        const by = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (by) {
            event.preventDefault();
            this.place(line.index, line.index + by);
        }
    };

    lift = (line, event) => {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', String(line.number));
        this.dragged = line.key;
    };

    over = (line, event) => {
        event.preventDefault();
        const from = this.rules.findIndex((rule) => rule.key === this.dragged);
        if (from !== -1) {
            this.place(from, line.index);
        }
    };

    land = (event) => {
        event.preventDefault();
        this.dragged = null;
    };

    /* ── Settings ───────────────────────────────────────────────────────── */

    setting = (path, value) => {
        const [group, key] = path.split('.');
        this.settings = { ...this.settings, [group]: { ...this.settings[group], [key]: value } };
        this.error = null;
    };

    settingFrom = (path, kind, event) => {
        const { value } = event.target;
        this.setting(path, kind === 'number' ? (value === '' ? null : Number(value)) : value || null);
    };

    flip = (path) => {
        const [group, key] = path.split('.');
        this.setting(path, !this.settings[group][key]);
    };

    get rotations() {
        return ['fefo', 'fifo', 'lifo', 'manual'].map((id) => ({ id, label: id === 'manual' ? this.intl.t('pallet.ui.warehousedoc.manual') : id.toUpperCase() }));
    }

    get rotationNote() {
        return {
            fefo: this.intl.t('pallet.ui.warehousedoc.first-expired-leaves-first'),
            fifo: this.intl.t('pallet.ui.warehousedoc.first-received-leaves-first'),
            lifo: this.intl.t('pallet.ui.warehousedoc.last-received-leaves-first'),
            manual: this.intl.t('pallet.ui.warehousedoc.first-received-is-suggested-the-picker'),
        }[this.settings.rotation.first_out];
    }

    get fulls() {
        return [
            { id: 'block', label: this.intl.t('pallet.ui.warehousedoc.block') },
            { id: 'warn', label: this.intl.t('pallet.ui.warehousedoc.warn') },
            { id: 'allow', label: this.intl.t('pallet.ui.warehousedoc.allow') },
        ];
    }

    get mixes() {
        return [
            { id: 'allowed', label: this.intl.t('pallet.ui.warehousedoc.allowed') },
            { id: 'not_pick', label: this.intl.t('pallet.ui.warehousedoc.not-in-pick') },
            { id: 'never', label: this.intl.t('pallet.ui.warehousedoc.never') },
        ];
    }

    get defaults() {
        const plain = this.intl.t('pallet.ui.warehousedoc.kept-as-a-note-nothing-moves');
        const zones = this.body.zones.map((zone) => ({ id: zone.uuid, label: this.intl.t('pallet.ui.warehousedoc.zone-zone', { zone: zone.code || zone.name }) }));
        const places = this.body.locations.map((place) => ({ id: place.uuid, label: place.name }));
        return [
            { id: 'receiving', label: this.intl.t('pallet.ui.warehousedoc.receiving'), note: this.intl.t('pallet.ui.warehousedoc.where-a-receipt-lands-when-the') },
            { id: 'quarantine', label: this.intl.t('pallet.ui.warehousedoc.quarantine'), note: this.intl.t('pallet.ui.warehousedoc.receipts-of-products-that-need-a') },
            { id: 'returns', label: this.intl.t('pallet.ui.warehousedoc.returns'), note: plain },
            { id: 'staging', label: this.intl.t('pallet.ui.warehousedoc.outbound-staging'), note: plain },
            { id: 'damaged', label: this.intl.t('pallet.ui.warehousedoc.damaged'), note: plain },
        ].map((row) => ({ ...row, path: `defaults.${row.id}`, value: this.settings.defaults[row.id], options: [...zones, ...places] }));
    }

    /* ── Testing them ───────────────────────────────────────────────────── */

    skuOf = (product) => product.sku;

    run = async () => {
        this.answer = null;
        const body = await this.act('test', () => this.api.post(`warehouses/${this.doc.id}/rules/test`, { ...this.test, product: this.test.product.uuid, rules: this.plainRules }));
        if (body) {
            this.answer = body;
        }
    };

    get verdict() {
        const { rule, location, skipped } = this.answer;
        const why = {
            off: this.intl.t('pallet.ui.warehousedoc.it-is-off'),
            no_room: this.intl.t('pallet.ui.warehousedoc.nothing-it-names-has-room'),
            no_quality_check: this.intl.t('pallet.ui.warehousedoc.the-product-needs-no-quality-check'),
            not_perishable: this.intl.t('pallet.ui.warehousedoc.the-product-is-not-perishable'),
            too_few: this.intl.t('pallet.ui.warehousedoc.the-quantity-is-smaller'),
            not_expiring: this.intl.t('pallet.ui.warehousedoc.it-does-not-expire-that-soon'),
            other_category: this.intl.t('pallet.ui.warehousedoc.the-product-is-in-another-category'),
            not_held: this.intl.t('pallet.ui.warehousedoc.no-location-holds-the-product'),
        };
        return {
            isFound: Boolean(location),
            title: location
                ? rule
                    ? this.intl.t('pallet.ui.warehousedoc.rule-number-puts-it-in-place', { number: rule.number, place: location.name })
                    : this.intl.t('pallet.ui.warehousedoc.no-rule-fits-the-usual-suggestion', { place: location.name })
                : this.intl.t('pallet.ui.warehousedoc.no-location-has-room-for-it'),
            detail: location
                ? location.zone
                    ? this.intl.t('pallet.ui.warehousedoc.room-for-units-in-zone', { units: this.f.num(location.free), zone: location.zone })
                    : this.intl.t('pallet.ui.warehousedoc.room-for-units', { units: this.f.num(location.free) })
                : this.intl.t('pallet.ui.warehousedoc.it-would-stay-unbinned'),
            skipped: (skipped ?? []).map((row) => this.intl.t('pallet.ui.warehousedoc.rule-number-skipped-why', { number: row.rule, why: why[row.why] ?? this.f.label(row.why) })),
        };
    }
}
