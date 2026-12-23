<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Category;
use Fleetbase\Models\CustomFieldValue;
use Fleetbase\Pallet\Http\Controllers\ProductCategoryController;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Products from a spreadsheet. The file is read into a change set that waits while its
 * columns are mapped and its rows reviewed; committing it applies the good rows and
 * keeps what each record was, so the whole import can be undone. Stock is never touched.
 */
class ProductImport
{
    public const MAX_ROWS = 5000;

    /** Field => [label, type, other names a column for it goes by]. */
    public const FIELDS = [
        'name'                   => ['Name', 'text', ['product', 'product name', 'title', 'item', 'item name', 'description short']],
        'sku'                    => ['SKU', 'text', ['item code', 'code', 'product code', 'part number', 'part no', 'article']],
        'barcode'                => ['Barcode', 'barcode', ['ean', 'ean13', 'ean-13', 'upc', 'gtin', 'bar code']],
        'description'            => ['Description', 'text', ['details', 'long description']],
        'category'               => ['Category', 'category', ['product category', 'group', 'type']],
        'supplier'               => ['Supplier', 'supplier', ['vendor', 'manufacturer', 'supplier name']],
        'unit_price'             => ['Unit price', 'money', ['price', 'sell price', 'selling price', 'retail price', 'list price', 'rrp']],
        'sale_price'             => ['Sale price', 'money', ['discount price', 'special price']],
        'unit_cost'              => ['Unit cost', 'money', ['cost', 'our cost', 'cost price', 'buy price', 'purchase price']],
        'currency'               => ['Currency', 'currency', ['ccy']],
        'status'                 => ['Status', 'status', ['state']],
        'tags'                   => ['Tags', 'tags', ['labels', 'keywords']],
        'uom'                    => ['Unit of measure', 'text', ['uom', 'unit', 'units']],
        'weight'                 => ['Weight', 'number', ['net weight', 'weight kg', 'kg']],
        'weight_unit'            => ['Weight unit', 'text', []],
        'length'                 => ['Length', 'number', ['l']],
        'width'                  => ['Width', 'number', ['w']],
        'height'                 => ['Height', 'number', ['h']],
        'dimensions_unit'        => ['Dimensions unit', 'text', ['dimension unit']],
        'dimensions'             => ['L × W × H (split in three)', 'dimensions', ['size', 'l x w x h', 'lxwxh', 'dimension', 'measurements']],
        'reorder_point'          => ['Reorder point', 'integer', ['min', 'min stock', 'minimum', 'reorder level']],
        'reorder_quantity'       => ['Reorder quantity', 'integer', ['reorder qty', 'order quantity']],
        'is_lot_tracked'         => ['Lot tracked', 'boolean', ['lot', 'batch tracked', 'lots']],
        'is_serialized'          => ['Serial tracked', 'boolean', ['serial', 'serialised', 'serialized']],
        'is_perishable'          => ['Perishable', 'boolean', ['expires']],
        'requires_quality_check' => ['Needs quality check', 'boolean', ['qc', 'quality check']],
        'min_quantity'           => ['Minimum quantity', 'integer', ['min qty']],
        'max_quantity'           => ['Maximum quantity', 'integer', ['max', 'max stock', 'max qty']],
        'shelf_life_days'        => ['Shelf life (days)', 'integer', ['shelf life']],
        'declared_value'         => ['Declared value', 'money', ['customs value']],
        'internal_id'            => ['Internal ID', 'text', ['erp id', 'legacy code', 'external id']],
    ];

    /** The product fields and the company's own, which go by `custom:<uuid>`. */
    public static function fields(): array
    {
        return self::FIELDS + ProductFields::rows()->mapWithKeys(fn ($field) => ["custom:{$field['uuid']}" => [$field['label'], $field['type'] === 'select' ? 'choice' : $field['type'], [], $field['options']]])->all();
    }

    /** "Shelving › Decks" as its levels. @return array<int, string> */
    public static function path(string $name): array
    {
        return array_slice(array_values(array_filter(array_map('trim', preg_split('/[›>]/u', $name)), 'strlen')), 0, ProductCategoryController::DEPTH);
    }

    /** Pallet's categories by their whole path and, where only one goes by it, their own name. @return array<string, string> */
    protected static function categories(): array
    {
        $all   = Category::where('for', ProductCategoryController::FOR)->where('company_uuid', session('company'))->get()->keyBy('uuid');
        $found = [];
        foreach ($all as $category) {
            $names = [$category->name];
            for ($up = $all->get($category->parent_uuid), $level = 0; $up && $level < 8; $up = $all->get($up->parent_uuid), $level++) {
                array_unshift($names, $up->name);
            }
            $found[mb_strtolower(implode(' › ', $names))] = $category->uuid;
        }
        foreach ($all->groupBy(fn ($category) => mb_strtolower($category->name)) as $name => $same) {
            $found[$name] ??= $same->first()->uuid;
        }

        return $found;
    }

    /** Read a CSV or Excel file into headers and rows of text. */
    public static function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (in_array($extension, ['csv', 'txt', 'tsv'])) {
            $text = (string) file_get_contents($file->getRealPath());
            $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
            $line = strtok($text, "\n") ?: '';
            $cut  = collect([',', ';', "\t"])->sortByDesc(fn ($mark) => substr_count($line, $mark))->first();
            $pipe = fopen('php://temp', 'r+');
            fwrite($pipe, $text);
            rewind($pipe);
            $rows = [];
            while (($cells = fgetcsv($pipe, 0, $cut, '"', '')) !== false) {
                $rows[] = $cells;
            }
            fclose($pipe);
        } elseif (in_array($extension, ['xlsx', 'xls'])) {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath())->getSheet(0);
            $rows  = $sheet->toArray(null, true, false, false);
        } else {
            throw new \RuntimeException('Use a CSV or Excel file.');
        }

        $rows    = array_values(array_filter($rows, fn ($cells) => collect($cells)->contains(fn ($cell) => trim((string) $cell) !== '')));
        $headers = array_map(fn ($cell) => trim((string) $cell), array_shift($rows) ?? []);
        if (!$headers || !$rows) {
            throw new \RuntimeException('That file has no rows under its headings.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \RuntimeException('At most ' . number_format(self::MAX_ROWS) . ' rows in one file; this one has ' . number_format(count($rows)) . '.');
        }
        $width = count($headers);

        return ['headers' => $headers, 'rows' => array_map(fn ($cells) => array_map(fn ($cell) => trim((string) $cell), array_slice(array_pad($cells, $width, ''), 0, $width)), $rows)];
    }

    /** Which field each column is for: a saved mapping first, then its name. */
    public static function match(array $headers, array $saved = []): array
    {
        $plain = fn ($text) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
        $used  = [];
        $map   = [];
        foreach ($headers as $index => $header) {
            $name  = $plain($header);
            $field = $saved[$header] ?? null;
            foreach ($field ? [] : static::fields() as $key => [$label, , $aliases]) {
                if ($name === $plain($key) || $name === $plain($label) || in_array($name, array_map($plain, $aliases))) {
                    $field = $key;
                    break;
                }
            }
            $map[$index] = $field && ($field === 'ignore' || !isset($used[$field])) ? $field : null;
            if ($map[$index] && $map[$index] !== 'ignore') {
                $used[$map[$index]] = true;
            }
        }

        return $map;
    }

    /**
     * What each row would do: New, Update, Skip or Error, the changes, and every problem
     * with the cell it is in and how to fix it.
     */
    public static function review(ChangeSet $session): array
    {
        $options    = (array) data_get($session->meta, 'options', []);
        $mapping    = array_filter((array) data_get($session->meta, 'mapping', []), fn ($field) => $field && $field !== 'ignore');
        $products   = Product::without(['files', 'photo'])->where('company_uuid', session('company'))->get();
        $bySku      = $products->filter(fn ($product) => $product->sku)->keyBy(fn ($product) => strtolower($product->sku));
        $byBarcode  = $products->filter(fn ($product) => $product->barcode)->keyBy('barcode');
        $variants   = ProductVariant::where('company_uuid', session('company'))->whereNotNull('sku')->with('product')->get()->keyBy(fn ($variant) => strtolower($variant->sku));
        $categories = static::categories();
        $fields     = static::fields();
        $mode       = data_get($options, 'mode', 'update');
        $suppliers  = Supplier::where('company_uuid', session('company'))->get()->keyBy(fn ($supplier) => strtolower((string) $supplier->name));
        $currency   = data_get($options, 'currency') ?: PalletSettings::get('general.currency');
        $custom     = array_filter($mapping, fn ($field) => str_starts_with((string) $field, 'custom:'));
        $own        = $custom ? CustomFieldValue::where('company_uuid', session('company'))->whereIn('custom_field_uuid', array_map(fn ($field) => substr($field, 7), $custom))->get()->groupBy('subject_uuid')->map(fn ($group) => $group->pluck('value', 'custom_field_uuid')->all())->all() : [];
        $seen       = [];
        $rows       = [];

        foreach ((array) $session->rows as $index => $cells) {
            $line     = $index + 2;
            $values   = [];
            $errors   = [];
            $warnings = [];
            $shown    = [];
            foreach ($mapping as $column => $field) {
                $raw = trim((string) ($cells[$column] ?? ''));
                if ($raw === '') {
                    continue;
                }
                static::cell($field, $raw, $currency, $values, $errors, $fields[$field] ?? null);
            }
            $sku     = (string) ($values['sku'] ?? '');
            $key     = strtolower($sku);
            $current = $sku !== '' ? $bySku->get($key) : null;

            if ($sku !== '' && isset($seen[$key])) {
                $errors[] = ['field' => 'sku', 'message' => "SKU {$sku} is also on row {$seen[$key]}.", 'fix' => 'Keep one of the two rows.'];
            } elseif ($sku !== '') {
                $seen[$key] = $line;
            }
            if (!$current && $sku !== '' && $variants->has($key)) {
                $errors[] = ['field' => 'sku', 'message' => "SKU {$sku} is a variant of {$variants->get($key)->product?->name}.", 'fix' => 'Use another SKU.'];
            }
            if (!$current && $mode !== 'update_only' && empty($values['name'])) {
                $errors[] = ['field' => 'name', 'message' => 'A new product needs a name.', 'fix' => 'Fill in the name.'];
            }
            if (!empty($values['barcode'])) {
                $owner = $byBarcode->get($values['barcode']);
                if ($owner && $owner->uuid !== $current?->uuid) {
                    $errors[] = ['field' => 'barcode', 'message' => "Barcode {$values['barcode']} is used by {$owner->name}.", 'fix' => 'Use another barcode.'];
                }
            }
            if (isset($values['category'])) {
                $name                   = $values['category'];
                $path                   = static::path($name);
                $name                   = implode(' › ', $path);
                $shown['category_uuid'] = $name;
                $category               = $categories[mb_strtolower($name)] ?? null;
                $unknown                = data_get($options, 'unknown_categories', 'create');
                unset($values['category']);
                if ($category) {
                    $values['category_uuid'] = $category;
                } elseif ($unknown === 'error') {
                    $errors[] = ['field' => 'category', 'message' => "There is no category {$name}.", 'fix' => 'Create it first, or let the import create it.'];
                } elseif ($unknown === 'create' && $path) {
                    $values['new_category'] = $name;
                    $warnings[]             = ['field' => 'category', 'message' => "Category {$name} will be created."];
                } else {
                    $warnings[] = ['field' => 'category', 'message' => "There is no category {$name}; it stays uncategorised."];
                }
            }
            if (isset($values['supplier'])) {
                $name     = $values['supplier'];
                $supplier = $suppliers->get(strtolower($name));
                unset($values['supplier']);
                if ($supplier) {
                    $shown['supplier_uuid']  = $supplier->name;
                    $values['supplier_uuid'] = $supplier->uuid;
                } else {
                    $warnings[] = ['field' => 'supplier', 'message' => "There is no supplier called {$name}; it is left out."];
                }
            }
            if (isset($values['sale_price']) && (float) ($values['unit_price'] ?? $current?->unit_price) > 0 && $values['sale_price'] > (float) ($values['unit_price'] ?? $current?->unit_price)) {
                $warnings[] = ['field' => 'sale_price', 'message' => 'The sale price is above the price.'];
            }

            $action = $mode === 'update_only' ? 'skip' : 'new';
            $diff   = [];
            if ($current) {
                foreach (ProductChanges::TRACKING as $flag) {
                    if (isset($values[$flag]) && $values[$flag] !== (bool) $current->{$flag} && $current->total_stock > 0) {
                        unset($values[$flag]);
                        $warnings[] = ['field' => $flag, 'message' => 'Tracking is left as it is: the product holds stock.'];
                    }
                }
                foreach (array_diff_key($values, ['new_category' => 1, 'sku' => 1, 'custom' => 1]) as $field => $value) {
                    if (json_encode(ChangeSet::plain(is_bool($value) ? (int) $value : $value)) !== json_encode(ChangeSet::plain(is_bool($current->{$field}) ? (int) $current->{$field} : $current->{$field}))) {
                        $was    = ['category_uuid' => $current->category?->name, 'supplier_uuid' => $current->supplier?->name];
                        $diff[] = array_key_exists($field, $was) ? ['field' => $field, 'from' => $was[$field], 'to' => $shown[$field] ?? null] : ['field' => $field, 'from' => $current->{$field}, 'to' => $value];
                    }
                }
                foreach ($values['custom'] ?? [] as $uuid => $value) {
                    $had = $own[$current->uuid][$uuid] ?? null;
                    if (json_encode(ChangeSet::plain($had)) !== json_encode(ChangeSet::plain($value))) {
                        $diff[] = ['field' => "custom:{$uuid}", 'from' => $had, 'to' => $value];
                    }
                }
                $action = $mode === 'create' ? 'skip' : ($diff || isset($values['new_category']) ? 'update' : 'same');
            }
            if ($mode === 'update_only' && !$current) {
                $errors = [];
            }
            $rows[] = ['line' => $line, 'action' => $errors ? 'error' : $action, 'name' => $values['name'] ?? $current?->name, 'sku' => $sku ?: null, 'category' => $shown['category_uuid'] ?? $current?->category?->name, 'price' => $values['unit_price'] ?? $current?->unit_price, 'currency' => $values['currency'] ?? $current?->currency ?? $currency, 'product_id' => $current?->public_id, 'uuid' => $current?->uuid, 'values' => $values, 'changes' => $diff, 'errors' => $errors, 'warnings' => $warnings];
        }

        return $rows;
    }

    /** Apply the good rows. The session becomes the record of what was done. */
    public static function commit(ChangeSet $session): array
    {
        $review   = static::review($session);
        $currency = data_get($session->meta, 'options.currency') ?: PalletSettings::get('general.currency');
        $status   = data_get($session->meta, 'options.status') ?: PalletSettings::get('catalog.new_status');
        $results  = [];
        $made     = [];
        $known    = static::categories();
        $cells    = (array) $session->rows;

        foreach ($review as $index => $row) {
            $result = ['line' => $row['line'], 'name' => $row['name'], 'sku' => $row['sku']];
            if ($row['action'] === 'error') {
                $result['cells'] = $cells[$index] ?? [];
            }
            if (!in_array($row['action'], ['new', 'update'])) {
                $results[] = $result + ['outcome' => $row['action'] === 'error' ? 'failed' : 'skipped', 'reason' => $row['action'] === 'error' ? collect($row['errors'])->pluck('message')->implode(' ') : ($row['action'] === 'same' ? 'Nothing to change.' : ($row['uuid'] ? 'The SKU already exists.' : 'No product has this SKU.'))];
                continue;
            }
            try {
                $results[] = $result + DB::transaction(function () use ($row, $currency, $status, &$made, &$known) {
                    $values = $row['values'];
                    if (isset($values['new_category'])) {
                        $parent = null;
                        $trail  = [];
                        foreach (static::path($values['new_category']) as $name) {
                            $trail[] = $name;
                            $key     = mb_strtolower(implode(' › ', $trail));
                            if (!isset($known[$key])) {
                                $known[$key] = Category::create(['company_uuid' => session('company'), 'owner_uuid' => session('company'), 'owner_type' => 'company', 'name' => $name, 'parent_uuid' => $parent, 'for' => ProductCategoryController::FOR])->uuid;
                                $made[$key]  = $known[$key];
                            }
                            $parent = $known[$key];
                        }
                        $values['category_uuid'] = $parent;
                        unset($values['new_category']);
                    }
                    $custom = $values['custom'] ?? [];
                    unset($values['custom']);
                    if ($row['action'] === 'new') {
                        $product = Product::create(['status' => $status, 'currency' => $currency] + $values + ['company_uuid' => session('company'), 'created_by_uuid' => session('user')]);
                        if (isset($values['status'])) {
                            $product->forceFill(['status' => $values['status']])->save();
                        }
                        ProductFields::save($product, $custom);

                        return ['outcome' => 'created', 'uuid' => $product->uuid, 'id' => $product->public_id];
                    }
                    $product = Product::where('company_uuid', session('company'))->where('uuid', $row['uuid'])->lockForUpdate()->firstOrFail();
                    unset($values['sku']);
                    $before = $product->only(array_keys($values));
                    $product->forceFill($values)->save();
                    $had = $custom ? array_intersect_key(ProductFields::values($product), $custom) + array_fill_keys(array_keys($custom), null) : [];
                    ProductFields::save($product, $custom);

                    return ['outcome' => 'changed', 'uuid' => $product->uuid, 'id' => $product->public_id, 'before' => $before, 'after' => $values, 'custom_before' => $had];
                });
            } catch (\Throwable $e) {
                // a category made for this row went with it
                $known = static::categories();
                $made  = array_intersect($made, $known);
                report($e);
                $results[] = $result + ['outcome' => 'failed', 'reason' => $e instanceof \RuntimeException && !$e instanceof \Illuminate\Database\QueryException ? $e->getMessage() : 'It could not be saved.'];
            }
        }

        $counts  = collect($results)->countBy('outcome');
        $summary = ['created' => $counts['created'] ?? 0, 'changed' => $counts['changed'] ?? 0, 'skipped' => $counts['skipped'] ?? 0, 'failed' => $counts['failed'] ?? 0, 'categories' => count($made)];
        $session->forceFill(['status' => 'applied', 'rows' => $results, 'summary' => $summary, 'meta' => array_merge((array) $session->meta, ['categories' => array_values($made)]), 'undo_until' => now()->addHours(ChangeSet::UNDO_HOURS)])->save();

        return ['id' => $session->uuid, 'summary' => $summary, 'rows' => collect($results)->whereIn('outcome', ['failed', 'skipped'])->map(fn ($row) => array_diff_key($row, ['cells' => 1]))->values(), 'undo_until' => $session->undo_until->toIso8601String()];
    }

    /** One cell into the value its field stores, or the reason it cannot be. */
    protected static function cell(string $field, string $raw, ?string $currency, array &$values, array &$errors, ?array $definition = null): void
    {
        $type = $definition[1] ?? self::FIELDS[$field][1] ?? 'text';
        if (str_starts_with($field, 'custom:')) {
            static::own(substr($field, 7), $raw, $type, (array) ($definition[3] ?? []), $values, $errors);

            return;
        }
        $bad  = function (string $message, ?string $fix = null) use (&$errors, $field, $raw) { $errors[] = ['field' => $field, 'value' => $raw, 'message' => $message, 'fix' => $fix]; };

        switch ($type) {
            case 'money':
                $number = static::number($raw);
                if ($number === null || $number < 0) {
                    $bad("“{$raw}” is not a price.", 'Use a plain number such as 4.80.');
                } else {
                    $values[$field] = round($number * (10 ** static::decimals($currency)), 4);
                }
                break;
            case 'number':
            case 'integer':
                $number = static::number($raw);
                if ($number === null || $number < 0 || ($type === 'integer' && floor($number) !== $number)) {
                    $bad("“{$raw}” is not a " . ($type === 'integer' ? 'whole ' : '') . 'number.');
                } else {
                    $values[$field] = $type === 'integer' ? (int) $number : $number;
                }
                break;
            case 'dimensions':
                if (preg_match('/^\s*([\d.,]+)\s*[x×*]\s*([\d.,]+)\s*[x×*]\s*([\d.,]+)\s*([a-z]{2})?\s*$/iu', $raw, $parts)) {
                    $values += ['length' => static::number($parts[1]), 'width' => static::number($parts[2]), 'height' => static::number($parts[3])] + (isset($parts[4]) ? ['dimensions_unit' => strtolower($parts[4])] : []);
                } else {
                    $bad("“{$raw}” is not a size.", 'Write it as 30 x 20 x 10.');
                }
                break;
            case 'boolean':
                $values[$field] = in_array(strtolower($raw), ['1', 'yes', 'y', 'true', 'x', 'on', '✓']);
                break;
            case 'status':
                $status                                                              = strtolower($raw);
                in_array($status, ['active', 'draft', 'archived']) ? $values[$field] = $status : $bad("“{$raw}” is not a status.", 'Use active, draft or archived.');
                break;
            case 'currency':
                preg_match('/^[A-Za-z]{3}$/', $raw) ? $values[$field] = strtoupper($raw) : $bad("“{$raw}” is not a currency.", 'Use a three-letter code such as SGD.');
                break;
            case 'tags':
                $values[$field] = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;|]/', $raw)))));
                break;
            case 'barcode':
                if ($wrong = Barcode::problem($raw)) {
                    $bad($wrong['message'], "Did you mean {$wrong['suggestion']}?");
                } else {
                    $values[$field] = $raw;
                }
                break;
            default:
                mb_strlen($raw) > 255 && $field !== 'description' ? $bad('It is longer than 255 characters.') : $values[$field] = $raw;
        }
    }

    /** One cell of a field of the company's own. */
    protected static function own(string $uuid, string $raw, string $type, array $options, array &$values, array &$errors): void
    {
        $value = match ($type) {
            'number'  => static::number($raw),
            // a money field keeps the stored amount, as the money input writes it
            'money'   => ($amount = static::number($raw)) === null ? null : (string) (int) round($amount * (static::decimals(PalletSettings::currency()) ? 100 : 1)),
            'boolean' => in_array(strtolower($raw), ['1', 'yes', 'y', 'true', 'x', 'on', '✓']) ? '1' : '0',
            'date'    => ($time = strtotime($raw)) ? date('Y-m-d', $time) : null,
            'choice'  => collect($options)->first(fn ($option) => strcasecmp((string) $option, $raw) === 0),
            default   => $raw,
        };
        if ($value === null) {
            $errors[] = ['field' => "custom:{$uuid}", 'value' => $raw, 'message' => "“{$raw}” is not " . ['number' => 'a number', 'money' => 'an amount', 'date' => 'a date', 'choice' => 'one of its choices'][$type] . '.', 'fix' => $type === 'choice' ? 'Use one of: ' . implode(', ', $options) . '.' : null];
        } else {
            $values['custom'][$uuid] = $value;
        }
    }

    /** "S$1,234.50", "1.234,50" and "1234.5" are all 1234.5. */
    public static function number(string $raw): ?float
    {
        $text = preg_replace('/[^\d.,\-]/u', '', preg_replace('/^[A-Za-z$€£¥]{1,4}\s*/u', '', trim($raw)));
        if ($text === '' || preg_match('/[A-Za-z]/', preg_replace('/^[A-Z]{1,3}\$?\s*|\s*(kg|g|lbs?|oz|cm|mm|m|in|ft|pcs|ea|[A-Z]{3})$/', '', trim($raw)))) {
            return null;
        }
        $comma = strrpos($text, ',');
        $point = strrpos($text, '.');
        if ($comma !== false && $point !== false) {
            $text = $comma > $point ? str_replace(',', '.', str_replace('.', '', $text)) : str_replace(',', '', $text);
        } elseif ($comma !== false) {
            $text = preg_match('/,\d{1,2}$/', $text) ? str_replace(',', '.', $text) : str_replace(',', '', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    public static function decimals(?string $currency): int
    {
        return in_array($currency, ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'UGX', 'XAF', 'XOF', 'PYG']) ? 0 : (in_array($currency, ['BHD', 'KWD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
    }
}
