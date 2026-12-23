<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Models\Setting;
use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Products in and out of spreadsheets: upload, map, review, import; and the list as a file.
 */
class ProductImportController extends PalletResourceController
{
    public $resource = 'product';

    public const MAPPINGS = 'pallet.product_import_mappings';
    public const OPTIONS  = ['mode', 'currency', 'unknown_categories', 'status'];

    /** Columns an export can have, in the order they come. */
    public const COLUMNS = ['name' => 'Name', 'sku' => 'SKU', 'barcode' => 'Barcode', 'category' => 'Category', 'supplier' => 'Supplier', 'status' => 'Status', 'unit_price' => 'Unit price', 'sale_price' => 'Sale price', 'unit_cost' => 'Unit cost', 'currency' => 'Currency', 'on_hand' => 'On hand', 'reserved' => 'Reserved', 'available' => 'Available', 'reorder_point' => 'Reorder point', 'reorder_quantity' => 'Reorder quantity', 'tags' => 'Tags', 'uom' => 'Unit of measure', 'weight' => 'Weight', 'weight_unit' => 'Weight unit', 'length' => 'Length', 'width' => 'Width', 'height' => 'Height', 'dimensions_unit' => 'Dimensions unit', 'is_lot_tracked' => 'Lot tracked', 'is_serialized' => 'Serial tracked', 'is_perishable' => 'Perishable', 'description' => 'Description'];

    /** POST products/import (file) → the session to map and review. */
    public function upload(Request $request)
    {
        $request->validate(['file' => 'required|file|max:20480']);
        try {
            $read = ProductImport::read($request->file('file'));
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return response()->error('That file could not be read. Save it again as CSV or Excel and try once more.', 422);
        }

        // the saved mapping that knows most of these columns, when it knows at least half of them
        $known   = fn ($mapping) => count(array_intersect($read['headers'], array_keys((array) data_get($mapping, 'columns'))));
        $saved   = collect($this->mappings())->sortByDesc($known)->first(fn ($mapping) => $known($mapping) * 2 >= count($read['headers']));
        $session = ChangeSet::create([
            'company_uuid'    => session('company'),
            'created_by_uuid' => session('user'),
            'type'            => 'import',
            'label'           => $request->file('file')->getClientOriginalName(),
            'status'          => 'draft',
            'rows'            => $read['rows'],
            'meta'            => ['headers' => $read['headers'], 'size' => $request->file('file')->getSize(), 'saved' => data_get($saved, 'name'), 'mapping' => ProductImport::match($read['headers'], (array) data_get($saved, 'columns', [])), 'options' => ['mode' => 'update', 'currency' => PalletSettings::get('general.currency'), 'unknown_categories' => 'create', 'status' => PalletSettings::get('catalog.new_status')]],
        ]);

        return response()->json($this->session($session));
    }

    public function show(string $id)
    {
        return response()->json($this->session($this->draft($id)));
    }

    /** GET products/import/last: the latest import that can still be undone. */
    public function last()
    {
        $set = ChangeSet::where('company_uuid', session('company'))->where('type', 'import')->where('status', 'applied')->where('undo_until', '>', now())->latest()->first();

        return response()->json(['import' => $set ? ['id' => $set->uuid, 'file' => $set->label, 'summary' => $set->summary, 'at' => $set->created_at, 'undo_until' => $set->undo_until] : null]);
    }

    /** PUT products/import/{id}/mapping { name }: map the columns the way a saved mapping does, or by their names alone. */
    public function useMapping(Request $request, string $id)
    {
        $session = $this->draft($id);
        $saved   = collect($this->mappings())->firstWhere('name', $request->input('name'));
        $headers = (array) data_get($session->meta, 'headers');
        $session->forceFill(['meta' => array_merge((array) $session->meta, ['saved' => data_get($saved, 'name'), 'mapping' => ProductImport::match($headers, (array) data_get($saved, 'columns', []))])])->save();

        return response()->json($this->session($session));
    }

    /** POST products/import/{id}/mapping { name, mapping }: keep these choices under a name for the next file. */
    public function saveMapping(Request $request, string $id)
    {
        $session = $this->draft($id);
        $name    = trim((string) $request->input('name'));
        if ($name === '') {
            return response()->error('The mapping needs a name.', 422);
        }
        $headers      = (array) data_get($session->meta, 'headers');
        $saved        = $this->mappings();
        $saved[$name] = ['name' => $name, 'used_at' => now()->toIso8601String(), 'columns' => collect((array) $request->input('mapping'))->mapWithKeys(fn ($field, $index) => [$headers[$index] ?? '' => $field])->filter()->all()];
        Setting::configureCompany(self::MAPPINGS, $saved);
        $session->forceFill(['meta' => array_merge((array) $session->meta, ['saved' => $name])])->save();

        return response()->json(['mappings' => array_values($saved), 'saved' => $name]);
    }

    /** GET products/import/{id}/problems: the rows that cannot come in, as they were, with the reason beside them. */
    public function problems(string $id)
    {
        $session = ChangeSet::where('company_uuid', session('company'))->where('type', 'import')->where('uuid', $id)->firstOrFail();
        $bad     = $session->status === 'draft'
            ? collect(ProductImport::review($session))->where('action', 'error')->map(fn ($row) => [$row['line'], $session->rows[$row['line'] - 2] ?? [], collect($row['errors'])->map(fn ($error) => trim($error['message'] . ' ' . ($error['fix'] ?? '')))->implode(' ')])
            : collect((array) $session->rows)->where('outcome', 'failed')->map(fn ($row) => [$row['line'], (array) ($row['cells'] ?? []), $row['reason'] ?? '']);

        return $this->file(array_merge([array_merge(['Row', 'Problem'], (array) data_get($session->meta, 'headers'))], $bad->map(fn ($row) => array_merge([$row[0], $row[2]], array_values($row[1])))->values()->all()), 'rows-to-fix', 'csv');
    }

    /** PUT products/import/{id} { mapping, options, save_as } → every row with its action and problems. */
    public function review(Request $request, string $id)
    {
        $session = $this->draft($id);
        $meta    = (array) $session->meta;
        if ($request->has('mapping')) {
            $fields          = ProductImport::fields();
            $meta['mapping'] = array_map(fn ($field) => $field === 'ignore' || isset($fields[$field]) ? $field : null, (array) $request->input('mapping'));
        }
        $meta['options'] = array_merge((array) data_get($meta, 'options', []), array_intersect_key((array) $request->input('options', []), array_flip(self::OPTIONS)));
        $mapped          = array_filter($meta['mapping'], fn ($field) => $field && $field !== 'ignore');
        if (count($mapped) !== count(array_unique($mapped))) {
            return response()->error('Two columns are mapped to the same field.', 422);
        }
        if (!array_intersect($mapped, ['name', 'sku'])) {
            return response()->error('Map a column to the name or the SKU.', 422);
        }
        $session->forceFill(['meta' => $meta])->save();
        if ($name = trim((string) $request->input('save_as'))) {
            $saved        = $this->mappings();
            $saved[$name] = ['name' => $name, 'used_at' => now()->toIso8601String(), 'columns' => collect($meta['mapping'])->mapWithKeys(fn ($field, $index) => [$meta['headers'][$index] => $field])->filter()->all()];
            Setting::configureCompany(self::MAPPINGS, $saved);
        }
        $rows = collect(ProductImport::review($session));

        return response()->json(['id' => $session->uuid, 'rows' => $rows, 'counts' => ['all' => $rows->count(), 'new' => $rows->where('action', 'new')->count(), 'update' => $rows->where('action', 'update')->count(), 'error' => $rows->where('action', 'error')->count(), 'skip' => $rows->whereIn('action', ['skip', 'same'])->count(), 'warning' => $rows->filter(fn ($row) => $row['warnings'])->count()], 'categories' => $rows->where('action', '!=', 'error')->pluck('values.new_category')->filter()->unique()->values()]);
    }

    /** POST products/import/{id}/commit */
    public function commit(string $id)
    {
        set_time_limit(600);
        $session = $this->draft($id);
        $saved   = $this->mappings();
        if (($name = data_get($session->meta, 'saved')) && isset($saved[$name])) {
            $saved[$name]['used_at'] = now()->toIso8601String();
            Setting::configureCompany(self::MAPPINGS, $saved);
        }

        return response()->json(ProductImport::commit($session));
    }

    /** GET products/import/template */
    public function template()
    {
        $columns = ['name', 'sku', 'barcode', 'category', 'supplier', 'unit_price', 'unit_cost', 'reorder_point', 'reorder_quantity', 'weight', 'dimensions'];
        $example = ['Corner Brace 90°', 'CRN-0001', '', 'Brackets', '', '4.80', '2.15', '40', '100', '0.35', '10 x 10 x 4 cm'];

        return $this->file([array_map(fn ($field) => $field === 'dimensions' ? 'L x W x H' : ProductImport::FIELDS[$field][0], $columns), $example], 'products-template', 'csv');
    }

    /** POST products/export { ids | filters, columns, format, stock_by_warehouse } */
    /** One cell of the export: a variant's own value where it has one, else the product's. */
    protected function exported(Product $product, $variant, string $column, $stock)
    {
        $scale = 10 ** ProductImport::decimals($product->currency);
        $value = fn (string $key) => $variant && $variant->{$key} !== null ? $variant->{$key} : $product->{$key};

        return match ($column) {
            'name'                                             => $variant ? "{$product->name} · {$variant->name}" : $product->name,
            'sku', 'barcode'                                   => $variant ? $variant->{$column} : $product->{$column},
            'category'                                         => $product->category?->name,
            'supplier'                                         => $product->supplier?->name,
            'unit_price', 'sale_price', 'unit_cost'            => $value($column) !== null ? (float) $value($column) / $scale : null,
            'on_hand', 'reserved', 'available'                 => (int) $stock->sum($column),
            'tags'                                             => implode(', ', (array) $product->tags),
            'is_lot_tracked', 'is_serialized', 'is_perishable' => $product->{$column} ? 'Yes' : 'No',
            default                                            => ($added = Extensions::get(Extensions::PRODUCT_EXPORT, $column)) ? $added['value']($product) : $product->{$column},
        };
    }

    public function export(Request $request)
    {
        $query = Product::query()->without(['files', 'photo']);
        if ($ids = (array) $request->input('ids', [])) {
            $query->where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $ids)->orWhereIn('public_id', $ids));
        } else {
            $filters = Request::create('/', 'GET', (array) $request->input('filters', []));
            $filters->setLaravelSession($request->session());
            $query = (new ProductFilter($filters))->apply($query);
        }
        $products = $query->with(['category', 'supplier'])->orderBy('name')->get();
        $labels   = self::COLUMNS + array_map(fn ($column) => $column['label'], Extensions::all(Extensions::PRODUCT_EXPORT));
        $chosen   = array_values(array_intersect(array_keys($labels), (array) $request->input('columns', []) ?: ['name', 'sku', 'category', 'on_hand', 'available', 'unit_price', 'supplier']));
        // how stock breaks down: totals on the product's row, or a row per warehouse, or per location and lot
        $by    = in_array($request->input('stock'), ['warehouse', 'location']) ? $request->input('stock') : 'totals';
        $extra = ['totals' => [], 'warehouse' => ['Warehouse'], 'location' => ['Warehouse', 'Location', 'Lot']][$by];
        $units = DB::table('pallet_inventories as i')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')
            ->whereIn('i.product_uuid', $products->pluck('uuid'))->whereNull('i.deleted_at')->orderBy('w.name')
            ->get(['i.product_uuid', 'i.variant_uuid', 'w.name as warehouse', 'b.bin_number as location', 'l.batch_number as lot', 'i.quantity as on_hand', 'i.reserved_quantity as reserved', 'i.available_quantity as available']);
        $asRows = $request->boolean('variants');
        if ($asRows) {
            $products->load('variants');
        }

        $rows = [array_merge(array_map(fn ($column) => $labels[$column], $chosen), $extra)];
        foreach ($products as $product) {
            $held  = $units->where('product_uuid', $product->uuid);
            $lines = collect([[$product, null, $held]]);
            if ($asRows && $product->variants->isNotEmpty()) {
                $lines = $lines->concat($product->variants->map(fn ($variant) => [$product, $variant, $held->where('variant_uuid', $variant->uuid)]));
            }
            foreach ($lines as [$product, $variant, $stock]) {
                $groups = match ($by) {
                    'warehouse' => $stock->groupBy('warehouse')->map(fn ($group) => [$group, [$group->first()->warehouse]])->values(),
                    'location'  => $stock->groupBy(fn ($row) => "{$row->warehouse}|{$row->location}|{$row->lot}")->map(fn ($group) => [$group, [$group->first()->warehouse, $group->first()->location ?? 'Unbinned', $group->first()->lot]])->values(),
                    default     => collect(),
                };
                foreach ($groups->isEmpty() ? [[$stock, array_fill(0, count($extra), null)]] : $groups as [$group, $where]) {
                    $rows[] = array_merge(array_map(fn ($column) => $this->exported($product, $variant, $column, $group), $chosen), $where);
                }
            }
        }

        return $this->file($rows, 'products-' . now()->format('Y-m-d'), $request->input('format') === 'xlsx' ? 'xlsx' : 'csv');
    }

    protected function file(array $rows, string $name, string $format)
    {
        if ($format === 'xlsx') {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            foreach ($rows as $row => $cells) {
                foreach (array_values($cells) as $column => $value) {
                    $cell = $book->getActiveSheet()->getCell([$column + 1, $row + 1]);
                    is_int($value) || is_float($value) ? $cell->setValue($value) : $cell->setValueExplicit((string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }

            return response()->streamDownload(fn () => (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output'), "{$name}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $cells) {
                // a cell that starts like a formula must not run as one when the file is opened
                fputcsv($out, array_map(fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) && !is_numeric($value) ? "'{$value}" : $value, $cells), ',', '"', '');
            }
            fclose($out);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function session(ChangeSet $session): array
    {
        $rows  = (array) $session->rows;
        $saved = (array) data_get(collect($this->mappings())->firstWhere('name', data_get($session->meta, 'saved')), 'columns', []);

        return [
            'id'       => $session->uuid,
            'file'     => $session->label,
            'rows'     => count($rows),
            'columns'  => collect((array) data_get($session->meta, 'headers'))->map(fn ($header, $index) => ['index' => $index, 'header' => $header, 'sample' => collect($rows)->map(fn ($row) => $row[$index] ?? '')->first(fn ($value) => $value !== ''), 'field' => data_get($session->meta, "mapping.{$index}"), 'source' => data_get($session->meta, "mapping.{$index}") === null ? null : (isset($saved[$header]) ? 'saved' : 'name')])->values(),
            'saved'    => data_get($session->meta, 'saved'),
            'size'     => data_get($session->meta, 'size'),
            'options'  => data_get($session->meta, 'options'),
            'fields'   => collect(ProductImport::fields())->map(fn ($field, $key) => ['key' => $key, 'label' => $field[0], 'type' => $field[1]])->values(),
            'mappings' => array_values($this->mappings()),
        ];
    }

    /** Column mappings kept by name, so next month's file from the same supplier maps itself. */
    protected function mappings(): array
    {
        return (array) Setting::lookupFromCompany(self::MAPPINGS, []);
    }

    protected function draft(string $id): ChangeSet
    {
        $session = ChangeSet::where('company_uuid', session('company'))->where('type', 'import')->where('uuid', $id)->firstOrFail();
        abort_if($session->status !== 'draft', 422, 'This file was already imported.');

        return $session;
    }
}
