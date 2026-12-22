<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Many variants at once: generated from options, edited as a sheet, and given the stock
 * the product already held. Option definitions live on the product (meta.options): each
 * has a name, how a shop shows it, and its values with the code a SKU uses.
 */
class ProductVariants
{
    public const LIMIT  = 200;
    public const FIELDS = ['name', 'sku', 'barcode', 'unit_price', 'sale_price', 'unit_cost', 'weight', 'weight_unit', 'status', 'photo_uuid'];

    /** Options as defined, with whatever values its variants use that the definition does not list. */
    public static function options(Product $product): array
    {
        $options = collect((array) data_get($product->meta, 'options', []))->keyBy('name')->all();
        foreach ($product->variants as $variant) {
            foreach ((array) $variant->option_values as $name => $value) {
                if (!is_scalar($value) || $value === '') {
                    continue;
                }
                $options[$name] ??= ['name' => (string) $name, 'display' => 'select', 'values' => []];
                if (!in_array((string) $value, array_column($options[$name]['values'], 'value'), true)) {
                    $options[$name]['values'][] = ['value' => (string) $value, 'code' => static::codeIn($variant->sku, (string) $value)];
                }
            }
        }

        return array_values($options);
    }

    /** The code a SKU already uses for a value, when it is easy to tell; otherwise the usual one. */
    protected static function codeIn(?string $sku, string $value): string
    {
        $words = preg_split('/[^\pL\pN]+/u', $value, -1, PREG_SPLIT_NO_EMPTY);
        $short = strtoupper(implode('', array_map(fn ($word) => mb_substr($word, 0, 1), $words)));
        foreach (preg_split('/[^\pL\pN]+/u', strtoupper((string) $sku), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^\d+$/', $part) ? in_array($part, $words, true) : (strlen($part) > 1 && ($part === $short || str_starts_with(strtoupper($words[0] ?? ''), $part)))) {
                return $part;
            }
        }

        return static::code($value);
    }

    /**
     * Change what a product's variants vary by. `was` says which option or value a row used to
     * be: one that is gone from the list takes its variants with it, unless they hold stock
     * or are on an order. A new option gives the variants that exist its first value.
     *
     * @return array{removes: array<int, array{uuid: string, name: string}>, renames: int, blocked: ?string}
     */
    public static function saveOptions(Product $product, array $options, bool $dryRun): array
    {
        $clean = static::clean($options);
        $names = array_map(fn ($option) => mb_strtolower($option['name']), $clean);
        if (count($names) !== count(array_unique($names))) {
            throw new \RuntimeException('Two options have the same name.');
        }
        if (count($clean) > 3) {
            throw new \RuntimeException('A product varies by at most 3 options.');
        }
        foreach ($clean as $option) {
            $values = array_map(fn ($value) => mb_strtolower($value['value'] ?? ''), $option['values']);
            if (in_array('', $values, true) || count($values) !== count(array_unique($values))) {
                throw new \RuntimeException("{$option['name']} has the same value twice, or an empty one.");
            }
        }

        $variants = $product->variants()->get();
        $named    = collect($options)->filter(fn ($option) => trim((string) data_get($option, 'name')) !== '')->values();
        $by       = $named->filter(fn ($option) => data_get($option, 'was'))->keyBy('was');
        $used     = fn (string $name) => $variants->map(fn ($variant) => data_get((array) $variant->option_values, $name))->filter()->unique();
        foreach ($variants->flatMap(fn ($variant) => array_keys((array) $variant->option_values))->unique()->reject(fn ($name) => $by->has($name)) as $gone) {
            if ($used($gone)->count() > 1) {
                throw new \RuntimeException("{$gone} has {$used($gone)->count()} values in use. Remove all but one of them first.");
            }
        }

        $drop = collect();
        $next = [];
        foreach ($variants as $variant) {
            $values = [];
            foreach ((array) $variant->option_values as $name => $value) {
                if (!$option = $by->get($name)) {
                    continue;
                }
                $kept = collect(data_get($option, 'values', []))->first(fn ($row) => (string) data_get($row, 'was', data_get($row, 'value')) === (string) $value);
                if (!$kept) {
                    $drop->push($variant);
                    continue 2;
                }
                $values[trim($option['name'])] = trim((string) $kept['value']);
            }
            foreach ($clean as $option) {
                $values[$option['name']] ??= $option['values'][0]['value'] ?? null;
            }
            $next[$variant->uuid] = array_filter($values, fn ($value) => $value !== null);
        }
        if (count(array_unique(array_map([static::class, 'combination'], $next))) !== count($next)) {
            throw new \RuntimeException('That would leave two variants with the same values.');
        }

        $blocked = $drop->map(fn ($variant) => static::inUse($variant))->filter()->first();
        $summary = ['removes' => $drop->map(fn ($variant) => ['uuid' => $variant->uuid, 'name' => $variant->name])->values()->all(), 'renames' => $variants->filter(fn ($variant) => isset($next[$variant->uuid]) && static::combination($next[$variant->uuid]) !== static::combination((array) $variant->option_values))->count(), 'blocked' => $blocked];
        if ($dryRun) {
            return $summary;
        }
        if ($blocked) {
            throw new \RuntimeException($blocked);
        }
        DB::transaction(function () use ($product, $variants, $drop, $next, $clean) {
            $drop->each->delete();
            foreach ($variants as $variant) {
                if (isset($next[$variant->uuid])) {
                    static::revalue($variant, $next[$variant->uuid], $clean);
                }
            }
            $product->forceFill(['has_variants' => $product->variants()->exists(), 'meta' => array_merge((array) $product->meta, ['options' => $clean])])->save();
        });

        return $summary;
    }

    /** Give a variant its values; a name that was made of the old ones is made again. */
    protected static function revalue(ProductVariant $variant, array $values, array $options): void
    {
        $order = fn (array $set) => collect($options)->pluck('name')->map(fn ($name) => $set[$name] ?? null)->filter()->implode(' · ');
        $old   = (array) $variant->option_values;
        if (static::combination($old) === static::combination($values)) {
            return;
        }
        $parts = preg_split('/\s*[·\/]\s*/u', (string) $variant->name);
        $made  = !$variant->name || !array_diff($parts, array_map('strval', array_values($old)));
        $variant->forceFill(['option_values' => $values] + ($made ? ['name' => $order($values)] : []))->save();
    }

    /** One text for one set of values, however the database ordered its keys. */
    public static function combination(array $values): string
    {
        ksort($values);

        return mb_strtolower((string) json_encode(array_map('strval', $values), JSON_UNESCAPED_UNICODE));
    }

    /** Why a variant cannot be taken away, or null. */
    protected static function inUse(ProductVariant $variant): ?string
    {
        $stock = (int) Inventory::where('variant_uuid', $variant->uuid)->sum('quantity');
        $lines = DB::table('pallet_sales_order_items')->where('variant_uuid', $variant->uuid)->whereNull('deleted_at')->count() + DB::table('pallet_purchase_order_items')->where('variant_uuid', $variant->uuid)->whereNull('deleted_at')->count() + InventoryReservation::where('variant_uuid', $variant->uuid)->where('status', 'active')->count();

        return $stock ? "{$variant->name} holds {$stock} units. Move its stock first." : ($lines ? "{$variant->name} is on an order, so it stays. Set it inactive instead." : null);
    }

    /** Zinc → ZIN, Powder-coated black → PCB, 300 mm → 300: what stands for a value in a SKU. */
    public static function code(string $value): string
    {
        if (preg_match('/\d+/', $value, $number)) {
            return $number[0];
        }
        $words = preg_split('/[^A-Z0-9]+/', strtoupper(Str::ascii($value)), -1, PREG_SPLIT_NO_EMPTY);

        return substr(count($words) > 1 ? implode('', array_map(fn ($word) => $word[0], $words)) : ($words[0] ?? ''), 0, 3);
    }

    /**
     * Create the given rows. Every problem is found before anything is written, and the
     * units already on the product stay unassigned, go to one variant or are split.
     *
     * @return array{problems: array<int, array{index: int, field: string, message: string}>, created: array<int, string>, moved: int}
     */
    public static function generate(Product $product, array $options, array $rows, array $stock, bool $dryRun): array
    {
        $problems = static::problems($product, $rows);
        $units    = Inventory::where('product_uuid', $product->uuid)->whereNull('variant_uuid')->where('quantity', '>', 0)->get();
        $held     = (int) $units->sum('reserved_quantity');
        $summary  = ['problems' => $problems, 'unassigned' => (int) $units->sum('quantity'), 'held' => $held, 'created' => [], 'moved' => 0];
        if ($dryRun || $problems) {
            return $summary;
        }

        return DB::transaction(function () use ($product, $options, $rows, $stock, $summary) {
            $created = [];
            $defined = static::clean($options);
            foreach ($product->variants()->get() as $existing) {
                static::revalue($existing, (array) $existing->option_values + collect($defined)->filter(fn ($option) => isset($option['values'][0]))->mapWithKeys(fn ($option) => [$option['name'] => $option['values'][0]['value']])->all(), $defined);
            }
            foreach ($rows as $row) {
                $variant = ProductVariant::create(array_merge(array_intersect_key($row, array_flip(self::FIELDS)), [
                    'uuid'            => (string) Str::uuid(),
                    'company_uuid'    => $product->company_uuid,
                    'created_by_uuid' => session('user'),
                    'product_uuid'    => $product->uuid,
                    'currency'        => $product->currency,
                    'option_values'   => (array) data_get($row, 'option_values', []),
                    'status'          => data_get($row, 'status') ?: 'active',
                ]));
                $created[] = $variant->uuid;
            }
            $product->forceFill(['has_variants' => true, 'meta' => array_merge((array) $product->meta, ['options' => $defined])])->save();

            $moved = 0;
            $mode  = data_get($stock, 'mode', 'unassigned');
            if ($mode === 'one') {
                $moved = static::reassign($product, [$created[(int) data_get($stock, 'index', 0)] => null]);
            } elseif ($mode === 'split') {
                $moves = [];
                foreach ((array) data_get($stock, 'split', []) as $index => $quantity) {
                    if ((int) $quantity > 0 && isset($created[(int) $index])) {
                        $moves[$created[(int) $index]] = (int) $quantity;
                    }
                }
                $moved = $moves ? static::reassign($product, $moves) : 0;
            }

            return array_merge($summary, ['created' => $created, 'moved' => $moved]);
        });
    }

    /**
     * Move stock held on the product itself to its variants, row by row and lot by lot,
     * writing one ledger entry out and one in. A null quantity takes everything free.
     *
     * @param array<string, ?int> $moves variant uuid → units
     */
    public static function reassign(Product $product, array $moves, ?string $warehouse = null): int
    {
        return DB::transaction(function () use ($product, $moves, $warehouse) {
            $rows  = Inventory::where('product_uuid', $product->uuid)->whereNull('variant_uuid')->where('quantity', '>', 0)->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))->orderBy('expiry_date_at')->orderBy('created_at')->lockForUpdate()->get();
            $free  = (int) $rows->sum('available_quantity');
            $asked = array_sum(array_filter($moves));
            if ($asked > $free) {
                throw new \RuntimeException("Only {$free} units are free to assign; the rest are reserved.");
            }
            $moved = 0;
            foreach ($moves as $variantUuid => $quantity) {
                $variant = ProductVariant::where('product_uuid', $product->uuid)->where('uuid', $variantUuid)->firstOrFail();
                $left    = $quantity ?? $free - $moved;
                foreach ($rows as $row) {
                    $take = min($left, (int) $row->available_quantity);
                    if ($take <= 0) {
                        continue;
                    }
                    $meta   = ['reason' => "Assigned to {$variant->name}", 'variant_uuid' => $variant->uuid];
                    $target = Inventory::where('product_uuid', $product->uuid)->where('variant_uuid', $variant->uuid)->where('warehouse_uuid', $row->warehouse_uuid)
                        ->where(fn ($query) => $row->bin_location_uuid ? $query->where('bin_location_uuid', $row->bin_location_uuid) : $query->whereNull('bin_location_uuid'))
                        ->where(fn ($query) => $row->batch_uuid ? $query->where('batch_uuid', $row->batch_uuid) : $query->whereNull('batch_uuid'))
                        ->where(fn ($query) => $row->lot_number ? $query->where('lot_number', $row->lot_number) : $query->whereNull('lot_number'))
                        ->lockForUpdate()->first();
                    $target = $target ?? Inventory::create(array_merge($row->only(['company_uuid', 'product_uuid', 'warehouse_uuid', 'bin_location_uuid', 'zone_uuid', 'supplier_uuid', 'batch_uuid', 'lot_number', 'uom', 'unit_cost', 'status', 'expiry_date_at', 'received_at']), ['variant_uuid' => $variant->uuid, 'created_by_uuid' => session('user'), 'quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0]));
                    $row->deduct($take, 'reassigned', $meta);
                    $target->add($take, 'reassigned', $meta);
                    $left -= $take;
                    $moved += $take;
                }
            }

            return $moved;
        });
    }

    /**
     * Save a sheet of edits. Rows with a problem are refused by themselves; with
     * `skip_invalid` the others save, otherwise nothing does.
     */
    public static function edit(Product $product, array $rows, bool $dryRun, bool $skipInvalid): array
    {
        $variants = $product->variants()->get()->keyBy('uuid');
        $changes  = [];
        $checked  = [];
        foreach ($rows as $index => $row) {
            $variant = $variants->get(data_get($row, 'uuid'));
            if (!$variant) {
                continue;
            }
            $checked[$index] = array_merge(['uuid' => $variant->uuid], $row);
            foreach (array_intersect_key($row, array_flip(self::FIELDS)) as $field => $value) {
                $value = $value === '' ? null : $value;
                $plain = fn ($given) => in_array($field, ['unit_price', 'sale_price', 'unit_cost', 'weight']) && is_numeric($given) ? (float) $given : ($given === '' ? null : $given);
                if ($plain($variant->{$field}) !== $plain($value)) {
                    $changes[] = ['index' => $index, 'uuid' => $variant->uuid, 'variant' => $variant->name, 'field' => $field, 'from' => $variant->{$field}, 'to' => $value];
                }
            }
        }
        $problems = static::problems($product, $checked);
        if ($dryRun || ($problems && !$skipInvalid)) {
            return ['changes' => $changes, 'problems' => $problems, 'saved' => 0];
        }
        $bad   = collect($problems)->map(fn ($problem) => $problem['index'] . ':' . $problem['field'])->flip();
        $saved = DB::transaction(function () use ($product, $changes, $variants, $bad) {
            $saved = 0;
            foreach (collect($changes)->reject(fn ($change) => $bad->has($change['index'] . ':' . $change['field']))->groupBy('uuid') as $uuid => $edits) {
                $variants->get($uuid)->fill($edits->pluck('to', 'field')->all())->save();
                $saved += $edits->count();
                $made = $edits->map(fn ($change) => ['field' => $change['field'], 'variant' => $change['variant'], 'from' => $change['from'], 'to' => $change['to']])->merge($made ?? []);
            }
            if ($saved) {
                Audit::create(['company_uuid' => $product->company_uuid, 'created_by_uuid' => session('user'), 'performed_by_uuid' => session('user'), 'auditable_uuid' => $product->uuid, 'auditable_type' => Product::class, 'event_type' => 'manual', 'action' => 'Changed ' . ($saved === 1 ? '1 value' : "{$saved} values") . ' on its variants', 'type' => 'variants', 'meta' => ['changes' => $made->values()->all()]]);
            }

            return $saved;
        });

        return ['changes' => $changes, 'problems' => $problems, 'saved' => $saved];
    }

    /** @return array<int, array{index: int, field: string, message: string}> */
    protected static function problems(Product $product, array $rows): array
    {
        $problems = [];
        $seen     = ['sku' => [], 'barcode' => []];
        $combos   = $product->variants()->get()->keyBy(fn ($variant) => static::combination((array) $variant->option_values));
        if (count($rows) > self::LIMIT) {
            $problems[] = ['index' => 0, 'field' => 'name', 'message' => 'At most ' . self::LIMIT . ' variants at a time.'];
        }
        foreach ($rows as $index => $row) {
            $add    = function (string $field, string $message, array $more = []) use (&$problems, $index) { $problems[] = ['index' => $index, 'field' => $field, 'message' => $message] + $more; };
            $except = data_get($row, 'uuid');
            foreach (['sku', 'barcode'] as $field) {
                $value = trim((string) data_get($row, $field));
                if ($value === '') {
                    continue;
                }
                $label = $field === 'sku' ? 'SKU' : 'barcode';
                if (isset($seen[$field][strtolower($value)])) {
                    $add($field, "The {$label} {$value} is used twice here.");
                } elseif ($owner = Barcode::owner($field, $value, $except)) {
                    $add($field, "The {$label} {$value} is used by {$owner->name}.", $field === 'sku' ? ['suggestion' => Barcode::nextSku($value, array_column($rows, 'sku'))] : []);
                }
                $seen[$field][strtolower($value)] = true;
            }
            if ($wrong = Barcode::problem((string) data_get($row, 'barcode'))) {
                $add('barcode', $wrong['message'], ['suggestion' => $wrong['suggestion']]);
            }
            if (($photo = data_get($row, 'photo_uuid')) && !DB::table('files')->where('uuid', $photo)->where('company_uuid', $product->company_uuid)->whereNull('deleted_at')->exists()) {
                $add('photo_uuid', 'That image no longer exists.');
            }
            foreach (['unit_price', 'sale_price', 'unit_cost', 'weight'] as $field) {
                $value = data_get($row, $field);
                if ($value !== null && $value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                    $add($field, 'Enter a number of zero or more.');
                }
            }
            if (!$except && data_get($row, 'option_values') && $combos->has(static::combination((array) $row['option_values']))) {
                $add('option_values', 'This combination already exists.');
            }
        }

        return $problems;
    }

    protected static function clean(array $options): array
    {
        return collect($options)->filter(fn ($option) => trim((string) data_get($option, 'name')) !== '')->map(fn ($option) => [
            'name'    => trim($option['name']),
            'display' => in_array(data_get($option, 'display'), ['swatch', 'select', 'pills']) ? $option['display'] : 'select',
            'values'  => collect(data_get($option, 'values', []))->map(fn ($value) => array_filter(['value' => trim((string) data_get($value, 'value')), 'code' => data_get($value, 'code') ?: static::code((string) data_get($value, 'value')), 'color' => data_get($value, 'color'), 'price_change' => data_get($value, 'price_change')], fn ($part) => $part !== null && $part !== ''))->values()->all(),
        ])->values()->all();
    }

    /** Take back variants that were just made, while nothing has used them. */
    public static function remove(Product $product, array $uuids): array
    {
        $removed = 0;
        $kept    = [];
        foreach ($product->variants()->whereIn('uuid', $uuids)->get() as $variant) {
            $stock = (int) Inventory::where('variant_uuid', $variant->uuid)->sum('quantity');
            $lines = DB::table('pallet_sales_order_items')->where('variant_uuid', $variant->uuid)->whereNull('deleted_at')->count() + DB::table('pallet_purchase_order_items')->where('variant_uuid', $variant->uuid)->whereNull('deleted_at')->count() + InventoryReservation::where('variant_uuid', $variant->uuid)->where('status', 'active')->count();
            if ($stock || $lines) {
                $kept[] = ['uuid' => $variant->uuid, 'name' => $variant->name, 'reason' => $stock ? "it holds {$stock} units" : 'an order uses it'];
                continue;
            }
            $variant->delete();
            $removed++;
        }
        if (!$product->variants()->exists()) {
            $product->forceFill(['has_variants' => false])->save();
        }

        return ['removed' => $removed, 'kept' => $kept];
    }
}
