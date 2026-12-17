import PkComponent, { tracked } from '../../utils/pk-component';
import { inject as service } from '@ember/service';
import { registerDestructor } from '@ember/destroyable';
import { generateLocations, makeDefaultWarehouse, transfer } from '../../utils/pk-open';

const ADDRESS = ['street1', 'building', 'street2', 'district', 'city', 'province', 'postal_code', 'country'];
const PLACE = [...ADDRESS, 'lat', 'lng'];
const NEEDS_PLACE = ['cold-storage', 'hazmat'];
const WEEKDAYS = ['tuesday', 'wednesday', 'thursday', 'friday'];
const BLANK = {
    name: '',
    code: '',
    description: '',
    type: 'standard',
    status: 'active',
    is_default: false,
    is_3pl: false,
    capacity: null,
    capacity_from: 'locations',
    floor_area_sqm: null,
    timezone: null,
    phone: '',
    email: '',
    after_hours: '',
    manager: null,
    metadata: {},
};
const MOMENT = 350;

/**
 * Adds a warehouse, or edits one: `{ id, focus }`. What would be refused is said beside its field before saving, with
 * what can be done about it.
 */
export default class WarehouseEditComponent extends PkComponent {
    @service fetch;

    @tracked info = null;
    @tracked draft = null;
    @tracked clash = null;
    @tracked refused = {};
    @tracked hasTried = false;
    @tracked zones = [];
    @tracked countries = [];
    @tracked query = '';
    @tracked found = null;
    @tracked start = 'basic';
    @tracked showsPoint = false;
    saved = null;
    #timers = {};

    constructor() {
        super(...arguments);
        this.load();
        this.read('zones', async () => (await this.api.get('warehouses/timezone')).zones.map((id) => ({ id, name: id.replaceAll('_', ' ') })));
        this.read('countries', async () =>
            (await this.fetch.get('lookup/countries', { columns: ['name', 'cca2'] }))
                .map(({ name, cca2 }) => ({ id: cca2, name: typeof name === 'string' ? name : name?.common }))
                .sort((one, other) => one.name.localeCompare(other.name))
        );
        this.args.guard?.(() =>
            this.changes.length
                ? {
                      title: this.intl.t('pallet.ui.warehouseform.leave-without-saving'),
                      body: this.intl.t('pallet.ui.warehouseform.count-changes-are-not-saved-names', { count: this.changes.length, names: this.changeNames }),
                      accept: this.intl.t('pallet.ui.warehouseform.leave'),
                      cancel: this.intl.t('pallet.ui.warehouseform.keep-editing'),
                      danger: true,
                      icon: 'warning',
                  }
                : null
        );
        registerDestructor(this, () => Object.values(this.#timers).forEach(clearTimeout));
    }

    get id() {
        return this.args.args.id ?? null;
    }

    get isNew() {
        return !this.id;
    }

    async load() {
        const info = await this.read('info', () => this.api.get(this.isNew ? 'warehouses/check' : `warehouses/${this.id}/form`));
        if (!info || this.isDestroying) {
            return;
        }
        const { warehouse } = info;
        const from = warehouse ?? BLANK;
        const place = warehouse?.place ?? {};
        const draft = {
            ...Object.fromEntries(Object.keys(BLANK).map((key) => [key, from[key] ?? BLANK[key]])),
            ...Object.fromEntries(ADDRESS.map((key) => [key, place[key] ?? ''])),
            lat: warehouse?.point?.lat ?? null,
            lng: warehouse?.point?.lng ?? null,
            hours:
                warehouse?.hours ??
                ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'].map((day) => ({
                    day,
                    open: false,
                    from: null,
                    to: null,
                    receive_from: null,
                    receive_to: null,
                })),
            custom: { ...(info.values ?? {}) },
        };
        draft.metadata = Object.entries(from.metadata ?? {}).map(([key, value]) => ({ key, value: String(value) }));
        this.saved = JSON.parse(JSON.stringify(draft));
        this.draft = draft;
    }

    /* ── What changed ───────────────────────────────────────────────────── */

    differs = (key) => JSON.stringify(this.draft[key] ?? '') !== JSON.stringify(this.saved[key] ?? '');

    get changedKeys() {
        return this.draft ? Object.keys(this.saved).filter(this.differs) : [];
    }

    get labels() {
        return {
            name: this.intl.t('pallet.ui.warehouseform.name-2'),
            code: this.intl.t('pallet.ui.warehouseform.code-2'),
            description: this.intl.t('pallet.ui.warehouseform.description-2'),
            type: this.intl.t('pallet.ui.warehouseform.type-2'),
            status: this.intl.t('pallet.ui.warehouseform.status-2'),
            is_default: this.intl.t('pallet.ui.warehouseform.default'),
            is_3pl: this.intl.t('pallet.ui.warehouseform.third-party'),
            capacity: this.intl.t('pallet.ui.warehouseform.capacity-2'),
            capacity_from: this.intl.t('pallet.ui.warehouseform.capacity-2'),
            floor_area_sqm: this.intl.t('pallet.ui.warehouseform.floor-area-2'),
            timezone: this.intl.t('pallet.ui.warehouseform.time-zone-2'),
            phone: this.intl.t('pallet.ui.warehouseform.phone-2'),
            email: this.intl.t('pallet.ui.warehouseform.email-2'),
            after_hours: this.intl.t('pallet.ui.warehouseform.after-hours-2'),
            manager: this.intl.t('pallet.ui.warehouseform.manager-2'),
            metadata: this.intl.t('pallet.ui.warehouseform.metadata'),
            hours: this.intl.t('pallet.ui.warehouseform.hours'),
            custom: this.intl.t('pallet.ui.warehouseform.custom-fields'),
        };
    }

    /** What changed, in words, an address counted once. */
    get changes() {
        return [...new Set(this.changedKeys.map((key) => (PLACE.includes(key) ? this.intl.t('pallet.ui.warehouseform.address') : this.labels[key])))];
    }

    get changeNames() {
        return this.changes.join(', ');
    }

    discard = () => {
        this.draft = JSON.parse(JSON.stringify(this.saved));
        this.refused = {};
        this.clash = null;
        this.error = null;
    };

    didPut(field, key) {
        if (field !== 'draft') {
            return;
        }
        const part = PLACE.includes(key) ? 'place' : key;
        if (this.refused[part]) {
            this.refused = { ...this.refused, [part]: null };
        }
        if (key === 'code') {
            this.later('code', this.checkCode);
        }
        if (['lat', 'lng', 'country'].includes(key)) {
            this.later('zone', this.findZone);
        }
    }

    later(name, fn) {
        clearTimeout(this.#timers[name]);
        this.#timers[name] = setTimeout(() => !this.isDestroying && fn(), MOMENT);
    }

    checkCode = () => this.read('clash', async () => (this.draft.code.trim() ? (await this.api.get('warehouses/check', { code: this.draft.code.trim(), id: this.id })).clash : null));

    /* ── What stops saving ──────────────────────────────────────────────── */

    get hasPin() {
        return this.draft.lat !== null && this.draft.lng !== null;
    }

    get point() {
        const { lat, lng } = this.draft;
        return this.hasPin ? { lat, lng } : null;
    }

    get needsPlace() {
        return NEEDS_PLACE.includes(this.draft.type);
    }

    get isClosing() {
        return this.draft.status === 'closed' && this.saved.status !== 'closed';
    }

    get hoursProblem() {
        const open = this.draft.hours.filter((day) => day.open);
        if (open.some((day) => !day.from || !day.to || day.from >= day.to)) {
            return this.intl.t('pallet.ui.warehouseform.an-open-day-needs-an-opening');
        }
        return open.some((day) => day.receive_from && day.receive_to && day.receive_from >= day.receive_to) ? this.intl.t('pallet.ui.warehouseform.receiving-has-to-start-before-it') : null;
    }

    /** Why it cannot be saved, by field. */
    get problems() {
        const { draft, info } = this;
        const why = {
            name: draft.name.trim() ? null : this.intl.t('pallet.ui.warehouseform.a-warehouse-needs-a-name'),
            code: this.clash && !this.clash.archived ? this.intl.t('pallet.ui.warehouseform.name-already-uses-this-code', { name: this.clash.name }) : null,
            status: this.isClosing ? info.closing : null,
            is_default: draft.is_default && draft.status !== 'active' ? this.intl.t('pallet.ui.warehouseform.only-an-active-warehouse-can-be') : null,
            place:
                this.needsPlace && (!draft.street1.trim() || !this.hasPin) ? this.intl.t('pallet.ui.warehouseform.type-needs-an-address-with-a', { type: this.f.label(draft.type) }) : null,
            hours: this.hoursProblem,
            ...Object.fromEntries(
                (info.fields ?? [])
                    .filter((field) => field.required && (this.isNew || this.differs('custom')) && !String(draft.custom[field.uuid] ?? '').trim())
                    .map((field) => [`custom-${field.uuid}`, this.intl.t('pallet.ui.warehouseform.name-is-needed', { name: field.label })])
            ),
        };
        Object.entries(this.refused).forEach(([key, text]) => (why[key] ??= text));
        return Object.fromEntries(Object.entries(why).filter(([, text]) => text));
    }

    get issues() {
        return Object.entries(this.problems).map(([key, text]) => ({ key, text }));
    }

    /** A blank new warehouse is not wrong yet: its name is asked for once somebody tries to save. */
    get shown() {
        return this.isNew && !this.hasTried ? Object.fromEntries(Object.entries(this.problems).filter(([key]) => key !== 'name' && !key.startsWith('custom-'))) : this.problems;
    }

    get shownIssues() {
        return Object.entries(this.shown).map(([key, text]) => ({ key, text }));
    }

    get canSave() {
        return this.isNew ? Boolean(this.draft.name.trim()) : this.changes.length > 0 && !this.issues.length;
    }

    get codeNote() {
        return this.clash?.archived ? this.intl.t('pallet.ui.warehouseform.an-archived-warehouse-name-also-uses', { name: this.clash.name }) : null;
    }

    goTo = (key) => {
        const part = this.root?.querySelector(`[data-part="${key.startsWith('custom-') ? 'custom' : key}"]`);
        part?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        part?.querySelector('input,select,button,textarea')?.focus({ preventScroll: true });
    };

    setRoot = (element) => {
        this.root = element;
        const { focus } = this.args.args;
        if (focus) {
            this.goTo({ address: 'place', contacts: 'phone' }[focus] ?? focus);
        } else if (this.isNew) {
            this.goTo('name');
        }
    };

    /* ── Choices ────────────────────────────────────────────────────────── */

    get types() {
        const ids = ['standard', 'distribution', 'fulfillment', 'cold-storage', 'hazmat', 'cross-dock', 'returns'];
        const { type } = this.saved;
        return (ids.includes(type) ? ids : [type, ...ids]).map((id) => ({ id, label: this.f.label(id) }));
    }

    get statuses() {
        return ['active', 'maintenance', 'inactive', 'closed'].map((id) => ({ id, label: this.f.label(id) }));
    }

    get isActive() {
        return this.draft.status === 'active';
    }

    toggleActive = () => this.put('draft', 'status', this.isActive ? 'inactive' : 'active');
    flip = (key) => this.put('draft', key, !this.draft[key]);
    flipCapacity = () => this.put('draft', 'capacity_from', this.draft.capacity_from === 'locations' ? 'set' : 'locations');

    get isWorkedOut() {
        return this.draft.capacity_from === 'locations';
    }

    get starts() {
        return [
            { id: 'empty', label: this.intl.t('pallet.ui.warehouseform.empty'), note: this.intl.t('pallet.ui.warehouseform.add-zones-later') },
            { id: 'basic', label: this.intl.t('pallet.ui.warehouseform.basic'), note: this.intl.t('pallet.ui.warehouseform.receiving-pick-staging-quarantine-4-zones') },
            { id: 'full', label: this.intl.t('pallet.ui.warehouseform.full'), note: this.intl.t('pallet.ui.warehouseform.basic-and-bulk-docks-returns-7') },
        ];
    }

    /* ── The place ──────────────────────────────────────────────────────── */

    search = (event) => {
        this.query = event.target.value;
        const query = this.query.trim();
        if (query.length < 3) {
            clearTimeout(this.#timers.search);
            this.found = null;
            return;
        }
        this.later('search', () =>
            this.read('found', async () => {
                const places = await this.fetch.get('geocoder/query', { query });
                return (Array.isArray(places) ? places : [])
                    .slice(0, 5)
                    .map((place) => ({ place, text: [place.street1, place.district, place.city, place.postal_code, place.country].filter(Boolean).join(', ') }));
            })
        );
    };

    /** Escape puts the list of addresses away, not the sheet. */
    searchKey = (event) => {
        if (event.key === 'Escape' && this.found) {
            event.stopPropagation();
            event.preventDefault();
            this.found = null;
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (this.found?.length) {
                this.choose(this.found[0]);
            }
        }
    };

    choose = ({ place }) => {
        this.draft = { ...this.draft, ...this.addressOf(place) };
        this.query = '';
        this.found = null;
        this.error = null;
        this.refused = { ...this.refused, place: null };
        this.findZone();
    };

    addressOf(place) {
        const [lng, lat] = place.location?.coordinates ?? [];
        return { ...Object.fromEntries(ADDRESS.map((key) => [key, place[key] ?? ''])), lat: lat ?? this.draft.lat, lng: lng ?? this.draft.lng };
    }

    movePin = ({ lat, lng }) => {
        this.draft = { ...this.draft, lat, lng };
        this.refused = { ...this.refused, place: null };
        this.later('zone', this.findZone);
    };

    /** The address where the pin is, for when it was put down by hand. */
    fillFromPin = async () => {
        const { lat, lng } = this.draft;
        const place = await this.act('reverse', () => this.fetch.get('geocoder/reverse', { coordinates: `${lat},${lng}`, single: true }));
        if (place?.street1 || place?.city) {
            this.draft = { ...this.draft, ...this.addressOf(place), lat, lng };
        } else if (!this.error) {
            this.flow.toast({ text: this.intl.t('pallet.ui.warehouseform.no-address-was-found-at-the'), tone: 'warn' });
        }
    };

    /** The zone of the place, unless somebody chose one themselves. */
    findZone = async () => {
        const { lat, lng, country } = this.draft;
        if (this.hasChosenZone || (!this.hasPin && !country)) {
            return;
        }
        const body = await this.api.get('warehouses/timezone', { lat, lng, country }).catch(() => null);
        if (body?.timezone && !this.isDestroying) {
            this.zoneFrom = body.timezone;
            this.draft = { ...this.draft, timezone: body.timezone };
        }
    };

    get zonePick() {
        const { timezone } = this.draft;
        return timezone ? { id: timezone, name: timezone.replaceAll('_', ' ') } : null;
    }

    get isZoneFromPin() {
        return Boolean(this.draft.timezone) && this.zoneFrom === this.draft.timezone && !this.hasChosenZone;
    }

    pickZone = (zone) => {
        this.hasChosenZone = Boolean(zone);
        this.put('draft', 'timezone', zone?.id ?? null);
    };

    get countryPick() {
        const { country } = this.draft;
        return country ? (this.countries.find((one) => one.id === country) ?? { id: country, name: country }) : null;
    }

    pickCountry = (country) => this.put('draft', 'country', country?.id ?? '');
    codeOf = (one) => one.id;

    /* ── Hours ──────────────────────────────────────────────────────────── */

    get hours() {
        const names = {
            monday: this.intl.t('pallet.ui.warehouseform.mon'),
            tuesday: this.intl.t('pallet.ui.warehouseform.tue'),
            wednesday: this.intl.t('pallet.ui.warehouseform.wed'),
            thursday: this.intl.t('pallet.ui.warehouseform.thu'),
            friday: this.intl.t('pallet.ui.warehouseform.fri'),
            saturday: this.intl.t('pallet.ui.warehouseform.sat'),
            sunday: this.intl.t('pallet.ui.warehouseform.sun'),
        };
        return this.draft.hours.map((day) => ({ ...day, label: names[day.day] }));
    }

    setDay(name, values) {
        this.put(
            'draft',
            'hours',
            this.draft.hours.map((day) => (day.day === name ? { ...day, ...values } : day))
        );
    }

    toggleDay = (day) => this.setDay(day.day, day.open ? { open: false } : { open: true, from: day.from ?? '08:00', to: day.to ?? '17:00' });
    setTime = (day, key, event) => this.setDay(day.day, { [key]: event.target.value || null });

    copyMonday = () => {
        const [monday] = this.draft.hours;
        this.put(
            'draft',
            'hours',
            this.draft.hours.map((day) => (WEEKDAYS.includes(day.day) ? { ...monday, day: day.day } : day))
        );
    };

    alwaysOpen = () =>
        this.put(
            'draft',
            'hours',
            this.draft.hours.map((day) => ({ ...day, open: true, from: '00:00', to: '23:59', receive_from: null, receive_to: null }))
        );

    /* ── People, fields, metadata ───────────────────────────────────────── */

    emailOf = (person) => person.email;

    get fields() {
        return (this.info.fields ?? []).map((field) => ({
            ...field,
            problem: this.shown[`custom-${field.uuid}`],
            value: this.draft.custom[field.uuid] ?? '',
            isYes: String(this.draft.custom[field.uuid] ?? '') === '1',
            input: { number: 'number', date: 'date' }[field.type] ?? 'text',
        }));
    }

    setCustom = (field, event) =>
        this.put('draft', 'custom', { ...this.draft.custom, [field.uuid]: event.target.type === 'checkbox' ? (event.target.checked ? '1' : '0') : event.target.value });
    manageFields = () =>
        this.flow.dialog(
            'warehouse/fields',
            { fields: this.info.fields, onChange: (fields) => !this.isDestroying && (this.info = { ...this.info, fields }) },
            { width: 640, label: this.intl.t('pallet.ui.warehouseform.custom-fields-2') }
        );

    addMeta = () => this.put('draft', 'metadata', [...this.draft.metadata, { key: '', value: '' }]);
    dropMeta = (index) =>
        this.put(
            'draft',
            'metadata',
            this.draft.metadata.filter((_, at) => at !== index)
        );
    setMeta = (index, key, event) =>
        this.put(
            'draft',
            'metadata',
            this.draft.metadata.map((row, at) => (at === index ? { ...row, [key]: event.target.value } : row))
        );

    /* ── The default, and what still points here ────────────────────────── */

    get defaultNote() {
        const { is_default: isDefault } = this.draft;
        const now = this.info.default;
        if (!isDefault) {
            return null;
        }
        if (!this.isNew && now?.uuid === this.info.warehouse.uuid) {
            return this.intl.t('pallet.ui.warehouseform.it-is-the-default-now');
        }
        const what = now ? this.intl.t('pallet.ui.warehouseform.it-takes-over-from-name', { name: now.name }) : this.intl.t('pallet.ui.warehouseform.no-warehouse-is-the-default-today');
        return this.isNew ? this.intl.t('pallet.ui.warehouseform.what-saving-makes-this-one-the', { what }) : this.intl.t('pallet.ui.warehouseform.what-after-saving-you-see-what', { what });
    }

    get other() {
        return this.info.others?.[0] ?? null;
    }

    makeOtherDefault = () => {
        this.put('draft', 'is_default', false);
        makeDefaultWarehouse(this.flow, { warehouse: this.other });
    };

    get showsLinks() {
        return !this.isNew && ['closed', 'inactive'].includes(this.draft.status);
    }

    get pointers() {
        const { links, warehouse } = this.info;
        const { other } = this;
        const go = (kind) => ({ fix: this.intl.t('pallet.ui.warehouseform.open-them'), run: () => this.leaveFor(kind) });
        return [
            {
                what: this.intl.t('pallet.ui.warehouseform.stock-rows'),
                count: links.stock_rows
                    ? this.intl.t('pallet.ui.warehouseform.rows-units-units-products', { rows: links.stock_rows, units: this.f.num(links.units), products: links.products.join(', ') })
                    : '0',
                ...(links.units > 0 && other
                    ? { fix: this.intl.t('pallet.ui.warehouseform.transfer-to-name', { name: other.name }), run: () => transfer(this.flow, { from: warehouse, to: other }) }
                    : {}),
            },
            { what: this.intl.t('pallet.ui.warehouseform.open-transfers-in'), count: links.transfers_in, ...(links.transfers_in ? go('flow') : {}) },
            { what: this.intl.t('pallet.ui.warehouseform.open-transfers-out'), count: links.transfers_out, ...(links.transfers_out ? go('flow') : {}) },
            { what: this.intl.t('pallet.ui.warehouseform.open-purchase-orders'), count: links.purchases, ...(links.purchases ? go('flow') : {}) },
            { what: this.intl.t('pallet.ui.warehouseform.open-sales-orders'), count: links.sales, ...(links.sales ? go('flow') : {}) },
            { what: this.intl.t('pallet.ui.warehouseform.open-pick-lists'), count: links.pick_lists, ...(links.pick_lists ? go('flow') : {}) },
            {
                what: this.intl.t('pallet.ui.warehouseform.open-counts'),
                count: links.counts,
                ...(links.counts ? { fix: this.intl.t('pallet.ui.warehouseform.open-them'), run: () => this.leave('operations.cycle-counts.index') } : {}),
            },
            {
                what: this.intl.t('pallet.ui.warehouseform.default-warehouse'),
                count: links.is_default ? this.intl.t('pallet.ui.warehouseform.yes') : this.intl.t('pallet.ui.warehouseform.no'),
                ...(links.is_default && other ? { fix: this.intl.t('pallet.ui.warehouseform.make-name-the-default', { name: other.name }), run: this.makeOtherDefault } : {}),
            },
            // lines other extensions add about this warehouse
            ...[...(links.facts ?? []), ...this.extensions.collect('warehouse', 'facts', warehouse, this.extensions.t)].map(({ name, text }) => ({ what: name, count: text })),
        ];
    }

    leaveFor(tab) {
        this.args.cancel();
        this.openRoute('facilities.warehouses.index.details', this.info.warehouse.public_id, { queryParams: { tab } });
    }

    leave(route) {
        this.args.cancel();
        this.openRoute(route);
    }

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get checklist() {
        const { draft, problems } = this;
        return [
            { key: 'name', label: this.intl.t('pallet.ui.warehouseform.name'), isDone: !problems.name },
            {
                key: 'code',
                label: draft.code.trim() ? this.intl.t('pallet.ui.warehouseform.code-is-unique') : this.intl.t('pallet.ui.warehouseform.code'),
                isDone: Boolean(draft.code.trim()) && !problems.code,
            },
            { key: 'place', label: this.intl.t('pallet.ui.warehouseform.place-with-a-pin'), isDone: this.hasPin },
            { key: 'hours', label: this.intl.t('pallet.ui.warehouseform.operating-hours'), isDone: draft.hours.some((day) => day.open) && !problems.hours },
            { key: 'manager', label: this.intl.t('pallet.ui.warehouseform.manager'), isDone: Boolean(draft.manager) },
            {
                key: 'is_default',
                label: this.intl.t('pallet.ui.warehouseform.default-warehouse'),
                isDone: draft.is_default && !problems.is_default,
                note: draft.is_default
                    ? this.info.default
                        ? this.intl.t('pallet.ui.warehouseform.replaces-name', { name: this.info.default.name })
                        : this.intl.t('pallet.ui.warehouseform.replaces-none')
                    : this.intl.t('pallet.ui.warehouseform.no-2'),
            },
        ];
    }

    /** What is sent: everything for a new warehouse, only what changed for one that exists. */
    get payload() {
        const keys = this.isNew ? Object.keys(this.saved) : this.changedKeys;
        const data = {};
        keys.forEach((key) => {
            const value = this.draft[key];
            if (key === 'manager') {
                data.manager_uuid = value?.uuid ?? null;
            } else if (key === 'metadata') {
                data.metadata = Object.fromEntries(value.filter((row) => row.key.trim()).map((row) => [row.key.trim(), row.value]));
            } else if (key === 'custom') {
                data.custom_fields = value;
            } else if (!PLACE.includes(key)) {
                data[key] = value;
            }
        });
        if (keys.some((key) => PLACE.includes(key))) {
            data.place = Object.fromEntries(PLACE.map((key) => [key, this.draft[key]]));
        }
        if (this.isNew) {
            data.start = this.start;
            if (!this.draft.hours.some((day) => day.open)) {
                delete data.hours;
            }
        }
        return data;
    }

    save = async (more) => {
        this.hasTried = true;
        if (this.issues.length) {
            this.goTo(this.issues[0].key);
            return;
        }
        const { payload } = this;
        // making an existing warehouse the default is confirmed on its own, with what it changes
        const asksDefault = !this.isNew && payload.is_default === true;
        if (asksDefault) {
            delete payload.is_default;
        }
        const body = await this.act('save', () => (this.isNew ? this.api.post('warehouses/form', payload) : this.api.put(`warehouses/${this.id}/form`, payload)));
        if (!body) {
            this.refused = this.refusal?.issues ?? {};
            if (Object.keys(this.refused).length) {
                this.error = null;
                this.goTo(Object.keys(this.refused)[0]);
            }
            return;
        }
        const { warehouse } = body;
        this.saved = JSON.parse(JSON.stringify(this.draft));
        this.args.close(warehouse);
        this.api.changed('warehouses', 'locations');
        this.flow.toast(
            this.isNew ? this.intl.t('pallet.ui.warehouseform.name-created', { name: warehouse.name }) : this.intl.t('pallet.ui.warehouseform.name-saved', { name: warehouse.name })
        );
        if (this.isNew) {
            this.openRoute('facilities.warehouses.index.details', warehouse.public_id, { queryParams: { tab: 'structure' } });
            if (more === 'locations') {
                generateLocations(this.flow, { warehouse });
            }
        } else if (asksDefault) {
            makeDefaultWarehouse(this.flow, { warehouse });
        }
    };

    saveWithLocations = () => this.save('locations');
    submit = () => this.save();

    onKey = (event) => {
        if ((event.metaKey || event.ctrlKey) && (event.key === 's' || event.key === 'Enter')) {
            event.preventDefault();
            if (this.canSave) {
                this.save();
            }
        }
    };
}
