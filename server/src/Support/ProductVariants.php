<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Many variants at once: generated from options, edited as a sheet, and given the stock
 * the product already held. Option definitions live on the product (meta.options): each
 * has a name, how Storefront shows it, and its values with the code a SKU uses.
 */
class ProductVariants
{
    public const LIMIT  = 200;
    public const FIELDS = ['name', 'sku', 'barcode', 'unit_price', 'sale_price', 'unit_cost', 'weight', 'weight_unit', 'status'];

    /** Options as defined, or read back from the variants a product already has. */
    public static function options(Product $product): array
    {
        $defined = (array) data_get($product->meta, 'options', []);
        if ($defined) {
            return $defined;
        }
        $options = [];
        foreach ($product->variants as $variant) {
            foreach ((array) $variant->option_values as $name => $value) {
                if (is_scalar($value) && $value !== '') {
                    $options[$name][(string) $value] = ['value' => (string) $value, 'code' => static::code((string) $value)];
                }
            }
        }

        return collect($options)->map(fn ($values, $name) => ['name' => (string) $name, 'display' => 'select', 'values' => array_values($values)])->values()->all();
    }

    /** BLACK → BLK, 300 mm → 300: what stands for a value in a SKU. */
    public static function code(string $value): string
    {
        if (preg_match('/\d+/', $value, $number)) {
            return $number[0];
        }
        $word = strtoupper(Str::ascii(preg_replace('/[^\pL\pN]+/u', '', $value)));

        return strlen($word) <= 3 ? $word : substr($word[0] . preg_replace('/[AEIOU]/', '', substr($word, 1)) . substr($word, 1), 0, 3);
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
            $product->forceFill(['has_variants' => true, 'meta' => array_merge((array) $product->meta, ['options' => static::clean($options)])])->save();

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
                if (json_encode(\Fleetbase\Pallet\Models\ChangeSet::plain($variant->{$field})) !== json_encode(\Fleetbase\Pallet\Models\ChangeSet::plain($value))) {
                    $changes[] = ['index' => $index, 'uuid' => $variant->uuid, 'variant' => $variant->name, 'field' => $field, 'from' => $variant->{$field}, 'to' => $value];
                }
            }
        }
        $problems = static::problems($product, $checked);
        if ($dryRun || ($problems && !$skipInvalid)) {
            return ['changes' => $changes, 'problems' => $problems, 'saved' => 0];
        }
        $bad   = collect($problems)->map(fn ($problem) => $problem['index'] . ':' . $problem['field'])->flip();
        $saved = DB::transaction(function () use ($changes, $variants, $bad) {
            $saved = 0;
            foreach (collect($changes)->reject(fn ($change) => $bad->has($change['index'] . ':' . $change['field']))->groupBy('uuid') as $uuid => $edits) {
                $variants->get($uuid)->fill($edits->pluck('to', 'field')->all())->save();
                $saved += $edits->count();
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
        $combos   = $product->variants()->get()->keyBy(fn ($variant) => json_encode((array) $variant->option_values));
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
            foreach (['unit_price', 'sale_price', 'unit_cost', 'weight'] as $field) {
                $value = data_get($row, $field);
                if ($value !== null && $value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                    $add($field, 'Enter a number of zero or more.');
                }
            }
            if (!$except && ($combos[json_encode((array) data_get($row, 'option_values', []))] ?? null)) {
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
