<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\CustomField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A company's own fields on products. They are Fleetbase custom fields and nothing else: made, grouped
 * and changed with the platform's custom fields manager and its endpoints (`custom-fields`,
 * `categories`), kept apart by `for = pallet:product`, and their values are `custom_field_values` of
 * the product, saved with the product as the platform saves them (`syncCustomFieldValues`).
 *
 * What is here is what Pallet's own screens need on top: the values of one record as the console's
 * custom field components read them, a required field that is missing, and values by field for an
 * import, its undo and a copy.
 */
class ProductFields
{
    /** What the fields are for, as the custom fields manager writes it. */
    public const FOR   = 'pallet:product';
    /** What Pallet itself keeps in a product's meta, so it is not shown or copied as someone's own key. */
    public const RESERVED_META = ['duplicated_from', 'options', 'kit_rules', 'archived_at', 'archived_by', 'status_before_archive', 'setup', 'supplier_rules'];
    /** Field types that hold a file, which a spreadsheet cannot bring. */
    private const FILES = ['file-upload', 'signature-pad'];

    /** @return Collection<int, CustomField> */
    public static function all(): Collection
    {
        $company = session('company');

        // the manager makes a field with the organization as its subject; a field made otherwise names the company
        return CustomField::where('for', static::FOR)->where(fn ($query) => $query->where('company_uuid', $company)->orWhere('subject_uuid', $company))->orderBy('order')->orderBy('created_at')->get();
    }

    /** The fields as an import maps a column to them: what a cell has to be, and its choices. */
    public static function rows(): Collection
    {
        return static::all()->reject(fn ($field) => in_array($field->type, self::FILES, true))->map(fn ($field) => [
            'uuid'     => $field->uuid,
            'label'    => $field->label,
            'type'     => static::kind($field),
            'options'  => array_values((array) $field->options),
            'required' => (bool) $field->required,
            'help'     => $field->help_text ?: $field->description,
        ])->values();
    }

    /** text, number, money, date, select or boolean: how a typed value of this field is read. */
    private static function kind(CustomField $field): string
    {
        $type = (string) $field->type;

        return match (true) {
            in_array($type, ['select', 'radio-button'], true) && $field->options  => 'select',
            str_starts_with($type, 'date')                                        => 'date',
            $type === 'money-input'                                               => 'money',
            $type === 'number'                                                    => 'number',
            $type === 'boolean'                                                   => 'boolean',
            default                                                               => 'text',
        };
    }

    /** A record's values as the console's custom field components read them. */
    public static function listed(?Model $record): array
    {
        if (!$record) {
            return [];
        }
        $known = static::all()->pluck('uuid');

        return $record->customFieldValues()->whereIn('custom_field_uuid', $known)->get()->map(fn ($value) => [
            'uuid'              => $value->uuid,
            'custom_field_uuid' => $value->custom_field_uuid,
            'value'             => $value->value,
            'value_type'        => $value->value_type,
        ])->values()->all();
    }

    /**
     * Saves values sent as the platform sends them: rows of `custom_field_uuid`, `value`, `value_type`.
     * Only this resource's fields are taken, and an emptied one is removed.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public static function sync(Model $record, array $rows): void
    {
        $known = static::all()->pluck('uuid');
        $rows  = collect($rows)->filter(fn ($row) => is_array($row) && $known->contains(data_get($row, 'custom_field_uuid')))->map(fn ($row) => [
            'custom_field_uuid' => $row['custom_field_uuid'],
            'value'             => is_string($row['value'] ?? null) && trim($row['value']) === '' ? null : ($row['value'] ?? null),
            'value_type'        => $row['value_type'] ?? null,
        ])->values()->all();
        if ($rows) {
            $record->syncCustomFieldValues($rows, ['treat_null_as_delete' => true]);
        }
    }

    /**
     * The required fields that would be left without a value: what the rows empty, and for a new
     * record what they do not name. @param array<int, array<string, mixed>> $rows.
     *
     * @return Collection<int, CustomField>
     */
    public static function missing(?Model $record, array $rows): Collection
    {
        $sent = collect($rows)->filter(fn ($row) => is_array($row))->keyBy('custom_field_uuid');
        $had  = $record && $record->exists ? $record->customFieldValues()->pluck('custom_field_uuid') : collect();

        return static::all()->where('required', true)->where('editable', '!==', false)->filter(function ($field) use ($sent, $had) {
            if ($sent->has($field->uuid)) {
                $value = data_get($sent->get($field->uuid), 'value');

                return $value === null || (is_string($value) && trim($value) === '');
            }

            return !$had->contains($field->uuid) && ((string) $field->default_value) === '';
        })->values();
    }

    /** The values of a record by field, as they are stored (a file stays its `file:` reference). */
    public static function values(Model $record): array
    {
        return $record->customFieldValues()->get()->mapWithKeys(fn ($value) => [$value->custom_field_uuid => $value->getRawOriginal('value')])->all();
    }

    /** Keep the values of known fields; a blank one is removed. @param array<string, mixed> $values */
    public static function save(Model $record, array $values): void
    {
        $fields = static::all()->keyBy('uuid');
        foreach ($values as $uuid => $value) {
            $field = $fields->get($uuid);
            if (!$field) {
                continue;
            }
            if ($value === null || $value === '') {
                $record->customFieldValues()->where('custom_field_uuid', $uuid)->delete();
            } else {
                $record->setCustomFieldValue($field, $value);
            }
        }
    }
}
