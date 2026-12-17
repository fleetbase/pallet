<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\CustomField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A company's own fields on products: core custom fields kept apart by `for = pallet:product`,
 * and their values on one product.
 */
class ProductFields
{
    public const FOR   = 'pallet:product';
    /** What Pallet itself keeps in a product's meta, so it is not shown or copied as someone's own key. */
    public const RESERVED_META = ['duplicated_from', 'options', 'kit_rules', 'archived_at', 'archived_by', 'status_before_archive', 'setup', 'supplier_rules'];
    public const TYPES         = ['text', 'number', 'date', 'select', 'boolean'];

    /** @return Collection<int, CustomField> */
    public static function all(): Collection
    {
        return CustomField::where('company_uuid', session('company'))->where('for', static::FOR)->orderBy('order')->orderBy('created_at')->get();
    }

    public static function rows(): Collection
    {
        return static::all()->map(fn ($field) => [
            'uuid'     => $field->uuid,
            'label'    => $field->label,
            'type'     => in_array($field->type, self::TYPES) ? $field->type : (str_starts_with((string) $field->type, 'date') ? 'date' : ($field->options ? 'select' : 'text')),
            'options'  => array_values((array) $field->options),
            'required' => (bool) $field->required,
            'help'     => $field->help_text ?: $field->description,
        ])->values();
    }

    public static function add(string $label, string $type, array $options, bool $required): CustomField
    {
        $label = trim($label);
        if ($label === '') {
            throw new \RuntimeException('The field needs a name.');
        }
        if (!in_array($type, self::TYPES)) {
            throw new \RuntimeException('Choose what the field holds.');
        }
        $options = array_values(array_unique(array_filter(array_map(fn ($option) => trim((string) $option), $options), 'strlen')));
        if ($type === 'select' && !$options) {
            throw new \RuntimeException('Add at least one choice.');
        }
        if (static::all()->contains(fn ($field) => strcasecmp((string) $field->label, $label) === 0)) {
            throw new \RuntimeException("There is already a field called {$label}.");
        }

        return CustomField::create(['company_uuid' => session('company'), 'subject_uuid' => session('company'), 'subject_type' => 'company', 'name' => Str::slug($label), 'label' => $label, 'type' => $type, 'component' => $type, 'options' => $type === 'select' ? $options : [], 'required' => $required, 'editable' => true, 'for' => static::FOR, 'order' => static::all()->count()]);
    }

    /** The values of a product, by field. */
    public static function values(Model $product): array
    {
        return $product->customFieldValues()->get()->mapWithKeys(fn ($value) => [$value->custom_field_uuid => $value->value])->all();
    }

    /** Keep the values of known fields; a blank one is removed. @param array<string, mixed> $values */
    public static function save(Model $product, array $values): void
    {
        $fields = static::all()->keyBy('uuid');
        foreach ($values as $uuid => $value) {
            $field = $fields->get($uuid);
            if (!$field) {
                continue;
            }
            if ($value === null || $value === '') {
                $product->customFieldValues()->where('custom_field_uuid', $uuid)->delete();
            } else {
                $product->setCustomFieldValue($field, $value);
            }
        }
    }
}
