import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';
import { releaseWave } from '../../utils/pk-open';
import { registerDestructor } from '@ember/destroyable';

let lastKey = 0;
const asRule = (field, value = [], op = 'is') => ({ key: (lastKey += 1), field, op, value });

/** Builds a wave from rules: what matches, what was left out and why, and the pick lists it would make. */
export default class WaveCreateComponent extends PkComponent {
    words = new FulfilWords(this.intl);

    @tracked house = this.args.args?.warehouse ?? null;
    @tracked draft = { name: '', scheduled_at: '', cut_off_at: '', cut_off_note: '', max_orders: this.args.args?.orders ? 100 : 20, max_units: 150 };
    @tracked grouping = 'zone';
    @tracked pickers = [];
    @tracked rules = this.args.args?.orders ? [asRule('status', ['ready', 'part'])] : [asRule('status', ['ready']), asRule('ship_by', ['tomorrow'], 'by')];
    @tracked about = null;
    @tracked found = null;
    /** Orders unticked by hand. */
    @tracked off = [];
    @tracked isLooking = false;
    @tracked template = null;
    @tracked naming = null;

    #timer = null;
    #isTouched = false;
    /** Orders somebody chose for this wave (`@args.orders`): the first answer ticks these and no others. */
    #only = this.args.args?.orders ?? null;

    constructor() {
        super(...arguments);
        this.args.guard?.(() =>
            this.#isTouched
                ? {
                      title: this.intl.t('pallet.ui.fulfil.leave-this-wave'),
                      body: this.intl.t('pallet.ui.fulfil.the-rules-you-set-are-not'),
                      accept: this.intl.t('pallet.ui.fulfil.leave'),
                      danger: true,
                  }
                : null
        );
        registerDestructor(this, () => clearTimeout(this.#timer));
        this.begin();
    }

    async begin() {
        await Promise.resolve();
        if (!this.house) {
            await this.read('house', async () => {
                const { data = [] } = await this.api.get('warehouses/table', { limit: 200 });
                return data.find((row) => row.is_default) ?? data[0] ?? null;
            });
        }
        this.readForm();
        this.look();
    }

    readForm = () => this.house && this.read('about', () => this.api.get('picking/waves/form', { warehouse: this.house.uuid }));

    /* ── The rules ──────────────────────────────────────────────────────── */

    get fields() {
        return [
            { id: 'status', label: this.intl.t('pallet.ui.fulfil.status') },
            { id: 'ship_by', label: this.intl.t('pallet.ui.fulfil.ship-by') },
            { id: 'delivery', label: this.intl.t('pallet.ui.fulfil.delivery') },
            { id: 'channel', label: this.intl.t('pallet.ui.fulfil.channel') },
            { id: 'zones', label: this.intl.t('pallet.ui.fulfil.zones') },
            { id: 'customer', label: this.intl.t('pallet.ui.fulfil.customer') },
            { id: 'priority', label: this.intl.t('pallet.ui.fulfil.priority') },
        ];
    }

    get choices() {
        const { about } = this;
        return {
            status: [
                { id: 'ready', label: this.intl.t('pallet.ui.fulfil.ready-to-pick') },
                { id: 'part', label: this.intl.t('pallet.ui.fulfil.only-part-can-be-picked') },
            ],
            delivery: ['own_fleet', 'carrier', 'pickup'].map((id) => ({ id, label: this.words.delivery(id) })),
            channel: (about?.channels ?? []).map((one) => ({ id: one.key, label: one.label })),
            zones: (about?.zones ?? []).map((one) => ({ id: one.uuid, label: one.name })),
            customer: about?.customers?.map((one) => ({ id: one.id, label: one.name })) ?? [],
            priority: [
                { id: 'high', label: this.intl.t('pallet.ui.fulfil.high') },
                { id: 'normal', label: this.intl.t('pallet.ui.fulfil.normal') },
                { id: 'low', label: this.intl.t('pallet.ui.fulfil.low') },
            ],
        };
    }

    get lines() {
        const { fields, choices } = this;
        const days = [
            { id: 'today', label: this.intl.t('pallet.ui.fulfil.today') },
            { id: 'tomorrow', label: this.intl.t('pallet.ui.fulfil.tomorrow') },
            { id: 'date', label: this.intl.t('pallet.ui.fulfil.a-date') },
        ];
        return this.rules.map((rule, index) => {
            const isDate = rule.field === 'ship_by';
            const all = choices[rule.field] ?? [];
            const named = all.filter((one) => rule.value.includes(one.id)).map((one) => one.label);
            const day = rule.value[0] ?? 'today';
            return {
                ...rule,
                index,
                isDate,
                word: index ? this.intl.t('pallet.ui.fulfil.and') : this.intl.t('pallet.ui.fulfil.where'),
                fields: fields.filter((field) => field.id === rule.field || !this.rules.some((other) => other.field === field.id)),
                ops: isDate
                    ? [
                          { id: 'by', label: this.intl.t('pallet.ui.fulfil.is-by') },
                          { id: 'is', label: this.intl.t('pallet.ui.fulfil.is') },
                          { id: 'after', label: this.intl.t('pallet.ui.fulfil.is-after') },
                      ]
                    : [
                          { id: 'is', label: this.intl.t('pallet.ui.fulfil.is') },
                          { id: 'is_not', label: this.intl.t('pallet.ui.fulfil.is-not') },
                      ],
                days,
                day: ['today', 'tomorrow'].includes(day) ? day : 'date',
                date: ['today', 'tomorrow'].includes(day) ? '' : day,
                all: all.map((one) => ({ ...one, isOn: rule.value.includes(one.id) })),
                text: named.length ? named.join(', ') : this.intl.t('pallet.ui.fulfil.any'),
            };
        });
    }

    get canAdd() {
        return this.rules.length < this.fields.length;
    }

    change = (key, patch) => {
        this.rules = this.rules.map((rule) => (rule.key === key ? { ...rule, ...patch } : rule));
        this.touch();
    };

    setField = (key, event) => this.change(key, event.target.value === 'ship_by' ? { field: 'ship_by', op: 'by', value: ['tomorrow'] } : { field: event.target.value, op: 'is', value: [] });
    setOp = (key, event) => this.change(key, { op: event.target.value });
    setDay = (key, event) => this.change(key, { value: [event.target.value === 'date' ? new Date().toLocaleDateString('en-CA') : event.target.value] });
    setDate = (key, event) => event.target.value && this.change(key, { value: [event.target.value] });

    toggle = (rule, id) => this.change(rule.key, { value: rule.value.includes(id) ? rule.value.filter((one) => one !== id) : [...rule.value, id] });

    add = () => {
        const next = this.fields.find((field) => !this.rules.some((rule) => rule.field === field.id));
        this.rules = [...this.rules, next.id === 'ship_by' ? asRule('ship_by', ['tomorrow'], 'by') : asRule(next.id)];
        this.touch();
    };

    drop = (key) => {
        this.rules = this.rules.filter((rule) => rule.key !== key);
        this.touch();
    };

    /* ── Templates ──────────────────────────────────────────────────────── */

    apply = (template, close) => {
        close();
        this.template = template;
        this.rules = (template.rules ?? []).map((rule) => asRule(rule.field, [rule.value].flat().filter(Boolean), rule.op));
        this.grouping = template.options?.grouping ?? 'zone';
        this.pickers = template.options?.pickers ?? [];
        this.draft = { ...this.draft, max_orders: template.options?.max_orders ?? null, max_units: template.options?.max_units ?? null };
        this.touch();
    };

    startNaming = () => (this.naming = this.template?.name ?? '');
    stopNaming = () => (this.naming = null);

    keep = async (event) => {
        event.preventDefault();
        const name = this.naming.trim();
        const made = name && (await this.act('template', () => this.api.post('picking/waves/templates', { ...this.body, name })));
        if (made) {
            this.template = made;
            this.naming = null;
            this.readForm();
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.saved-as-name', { name }) });
        }
    };

    forget = async (template, event) => {
        event.stopPropagation();
        if (await this.act('template', () => this.api.delete(`picking/waves/templates/${template.uuid}`))) {
            this.readForm();
        }
    };

    /* ── What matches ───────────────────────────────────────────────────── */

    get body() {
        const { draft } = this;
        return {
            warehouse_uuid: this.house?.uuid,
            rules: this.rules.map(({ field, op, value }) => ({ field, op, value })),
            grouping: this.grouping,
            max_orders: draft.max_orders,
            max_units: draft.max_units,
            pickers: this.pickers,
            // what today is, for a warehouse without a time zone or an address
            zone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        };
    }

    touch() {
        this.#isTouched = true;
        this.error = null;
        this.isLooking = true;
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.look(), 350);
    }

    async look() {
        if (!this.house) {
            return;
        }
        this.isLooking = true;
        await this.read('found', () => this.api.post('picking/waves/preview', this.body));
        if (!this.isDestroying) {
            if (this.#only && this.found) {
                this.off = this.found.orders.filter((order) => !this.#only.includes(order.uuid)).map((order) => order.uuid);
                this.#only = null;
            }
            this.isLooking = false;
        }
    }

    row = (order) => ({
        ...order,
        isOn: !this.off.includes(order.uuid),
        zoneNames: order.zones.map((zone) => zone.code).join(', ') || '—',
        method: this.words.delivery(order.delivery),
        share: this.intl.t('pallet.ui.fulfil.n-of-all', { n: this.f.num(order.units), all: this.f.num(Math.max(order.needs, order.units)) }),
        isWhole: order.units >= order.needs,
        reason: order.why ? this.words.why(order.why) : null,
    });

    get orders() {
        return (this.found?.orders ?? []).map(this.row);
    }

    get left() {
        return (this.found?.left ?? []).map(this.row);
    }

    get taken() {
        return this.orders.filter((order) => order.isOn);
    }

    get total() {
        const { taken } = this;
        // with orders unticked the lists are not known until release, so only count them while all are in
        const isAll = taken.length === this.orders.length;
        const lists = this.found?.lists ?? [];
        const zones = lists.map((list) => list.zone?.code).filter(Boolean);
        return {
            orders: taken.length,
            units: taken.reduce((sum, order) => sum + order.units, 0),
            lists: isAll ? lists.length : null,
            zones:
                isAll && this.grouping === 'zone' && zones.length
                    ? this.intl.t('pallet.ui.fulfil.zones-2', { zones: [...new Set(zones)].map((zone) => this.intl.t('pallet.ui.fulfil.zone-zone', { zone })).join(', ') })
                    : '',
        };
    }

    tick = (order) => {
        this.off = order.isOn ? [...this.off, order.uuid] : this.off.filter((uuid) => uuid !== order.uuid);
        this.#isTouched = true;
    };

    /* ── The rest ───────────────────────────────────────────────────────── */

    get groupings() {
        return ['zone', 'order', 'batch'].map((id) => ({ id, label: this.words.grouping(id), isOn: id === this.grouping }));
    }

    group = (id) => {
        this.grouping = id;
        this.touch();
    };

    setHouse = (house) => {
        this.house = house;
        this.rules = this.rules.map((rule) => (rule.field === 'zones' ? { ...rule, value: [] } : rule));
        this.readForm();
        this.touch();
    };

    didPut(field, key) {
        if (key === 'max_orders' || key === 'max_units') {
            this.touch();
        }
        this.#isTouched = true;
    }

    get staff() {
        return (this.about?.staff ?? []).map((person) => ({ ...person, isOn: this.pickers.includes(person.uuid) }));
    }

    get pickerNames() {
        const names = this.staff.filter((person) => person.isOn).map((person) => person.name);
        return names.length ? names.join(', ') : this.intl.t('pallet.ui.fulfil.give-out-later');
    }

    togglePicker = (person) => {
        this.pickers = person.isOn ? this.pickers.filter((uuid) => uuid !== person.uuid) : [...this.pickers, person.uuid];
        this.touch();
    };

    get isReady() {
        return this.taken.length > 0 && !this.isLooking && !this.about?.refusal;
    }

    save = async () => {
        const { draft } = this;
        const wave = await this.act('save', () =>
            this.api.post('picking/waves', {
                ...this.body,
                name: draft.name.trim(),
                scheduled_at: draft.scheduled_at ? new Date(draft.scheduled_at).toISOString() : null,
                cut_off_at: draft.cut_off_at ? new Date(draft.cut_off_at).toISOString() : null,
                cut_off_note: draft.cut_off_note.trim(),
                orders: this.taken.map((order) => order.uuid),
                left_out: this.left.length + this.orders.length - this.taken.length,
            })
        );
        if (wave) {
            this.#isTouched = false;
            this.api.changed('waves');
        }
        return wave;
    };

    savePending = async () => {
        const wave = await this.save();
        if (wave) {
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-saved-as-pending', { number: wave.number }) });
            this.args.close(wave);
        }
    };

    /** The release is looked at on the saved wave, so leaving that dialog keeps the wave as pending. */
    preview = async () => {
        const wave = await this.save();
        if (wave) {
            this.args.close(wave);
            releaseWave(this.flow, { wave });
        }
    };
}
