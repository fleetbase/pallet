import { inject as service } from '@ember/service';
import PkComponent, { tracked } from '../utils/pk-component';

/**
 * A Pallet resource's custom fields, by the platform's custom fields framework and nothing of Pallet's own:
 * the fields and their groups come from `customFieldsRegistry.loadSubjectCustomFields` (the organization's
 * fields `for` this kind of record), a value is typed into `<CustomField::Input>` and read with
 * `<CustomField::Value>`, and the fields themselves are made in `<CustomFieldsManager>` (`pk-custom-fields-manage`).
 *
 *   <PkCustomFields @for="product" @values={{rows}} @edit={{true}} @onChange={{fn}} @onReady={{fn}} />
 *
 * @for       `product` or `warehouse`.
 * @values    The record's `custom_field_values` as the server lists them (`custom_field_uuid`, `value`).
 * @edit      Inputs when true, the values when not.
 * @onChange  `(value, customField)`, as `<CustomField::Input>` gives it: the form keeps it and sends it with the save
 *            as a `custom_field_values` row. A file or signature comes as `file:<uuid>`; nothing is `undefined` or `''`.
 * @onReady   `(fields)` once the definitions are in, and again after they were managed: `[{ uuid, label, type, required }]`.
 * @version   Change it to throw away what was typed and draw the inputs from `@values` again (discard).
 * @bad       `(uuid) => boolean`: the fields the form says are missing.
 * @manage    Shows the way in to the custom fields manager.
 */
export const CUSTOM_FIELD_KINDS = {
    product: { model: 'product', type: 'pallet:product', groups: 'product_custom_field_group' },
    warehouse: { model: 'warehouse', type: 'pallet:warehouse', groups: 'warehouse_custom_field_group' },
};

/** What a value row carries for a field: the framework's own value types. */
export const valueTypeOf = (field) => field?.valueType ?? field?.value_type ?? 'text';

/**
 * A field made by Pallet's earlier dialog names a component the framework does not have (`text`, `number`, `date`,
 * `boolean`), and `<CustomField::Input>` draws nothing for it. It is shown with the nearest one that exists; the
 * record itself is left as it is. A yes-or-no field becomes text holding its 1 or 0.
 */
const EARLIER = { text: 'input', number: 'input', boolean: 'input', date: 'date-picker' };
const drawable = (field) =>
    EARLIER[field.component]
        ? {
              id: field.id,
              name: field.name,
              label: field.label,
              required: field.required,
              editable: field.editable,
              help_text: field.help_text,
              options: field.options,
              meta: field.meta ?? {},
              category_uuid: field.category_uuid,
              valueType: field.component === 'date' ? 'date' : 'text',
              type: field.component === 'date' ? 'date-picker' : 'input',
              component: EARLIER[field.component],
          }
        : field;

const plain = (value) => (value === undefined || value === null || value === '' ? null : typeof value === 'object' ? JSON.stringify(value) : String(value).trim() || null);

/** A form's draft of the values: by field, from the record's `custom_field_values`. */
export const customMapOf = (rows) => Object.fromEntries((rows ?? []).map((row) => [row.custom_field_uuid, row.value ?? null]));

/** Whether two drafts hold the same values; an empty one is the same as none. */
export const customSame = (one = {}, other = {}) => [...new Set([...Object.keys(one ?? {}), ...Object.keys(other ?? {})])].every((uuid) => plain(one?.[uuid]) === plain(other?.[uuid]));

/** Whether a draft has nothing for a field. */
export const customBlank = (draft, uuid) => plain(draft?.[uuid]) === null;

/** What a save sends, the framework's way: one `custom_field_values` row per value that changed, null to take one away. */
export const customRowsOf = (draft = {}, base = {}, fields = []) =>
    Object.keys(draft ?? {})
        .filter((uuid) => plain(draft[uuid]) !== plain(base?.[uuid]))
        .map((uuid) => ({ custom_field_uuid: uuid, value: plain(draft[uuid]) === null ? null : draft[uuid], value_type: fields.find((field) => field.uuid === uuid)?.valueType ?? 'text' }));

export default class PkCustomFieldsComponent extends PkComponent {
    @service customFieldsRegistry;

    @tracked manager = null;
    @tracked failed = false;
    /** Counts the loads, so inputs are made again for fields that were changed in the manager. */
    @tracked round = 0;

    constructor() {
        super(...arguments);
        this.load();
    }

    get kind() {
        return CUSTOM_FIELD_KINDS[this.args.for];
    }

    load = async () => {
        const { kind } = this;
        this.failed = false;
        try {
            const company = await this.currentUser.loadCompany();
            const manager = await this.customFieldsRegistry.loadSubjectCustomFields.perform(company, { loadOptions: { groupedFor: kind.groups, fieldFor: kind.type } });
            if (this.isDestroying) {
                return;
            }
            this.manager = manager;
            this.round += 1;
            this.args.onReady?.(this.fields.map((field) => ({ uuid: field.id, label: field.label, type: field.type, valueType: valueTypeOf(field), required: field.required === true })));
        } catch {
            if (!this.isDestroying) {
                this.failed = true;
            }
        }
    };

    /** The fields a person fills in here; one that is not editable is only shown. */
    get fields() {
        const all = [...(this.manager?.fields ?? [])].map(drawable);
        return this.args.edit ? all.filter((field) => field.editable !== false) : all;
    }

    /** The groups as the manager orders them, then whatever has no group. */
    get groups() {
        const { fields, manager } = this;
        if (!manager) {
            return [];
        }
        const shown = new Set(fields.map((field) => field.id));
        const groups = [...(manager.groups ?? [])].map((group) => ({ id: group.id, name: group.name, fields: fields.filter((field) => field.category_uuid === group.id) }));
        const grouped = new Set(groups.flatMap((group) => group.fields.map((field) => field.id)));
        const loose = fields.filter((field) => shown.has(field.id) && !grouped.has(field.id));
        return [...groups, { id: 'none', name: null, fields: loose }].filter((group) => group.fields.length);
    }

    /** What the framework's components read a value from: anything that carries `custom_field_values`. */
    get subject() {
        return { custom_field_values: this.args.values ?? [] };
    }

    /** One key per drawing of the inputs: they read their value once, when they are made. */
    get drawings() {
        return [`${this.round}:${this.args.version ?? 0}`];
    }

    get currency() {
        return this.args.currency || this.f.homeCurrency();
    }

    isBad = (field) => this.args.bad?.(field.id) === true;

    changed = (value, field) => this.args.onChange?.(value === undefined || value === '' ? null : value, field);

    manage = () =>
        this.flow.dialog(
            'pk-custom-fields-manage',
            { for: this.args.for },
            { width: 1080, label: this.intl.t('pallet.ui.kit.custom-fields'), onClose: () => !this.isDestroying && this.load() }
        );
}
