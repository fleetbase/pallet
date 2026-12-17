<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Models\Setting;
use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\Product;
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

        $saved   = collect($this->mappings())->sortByDesc(fn ($mapping) => count(array_intersect($read['headers'], array_keys((array) data_get($mapping, 'columns')))))->first();
        $session = ChangeSet::create([
            'company_uuid'    => session('company'),
            'created_by_uuid' => session('user'),
            'type'            => 'import',
            'label'           => $request->file('file')->getClientOriginalName(),
            'status'          => 'draft',
            'rows'            => $read['rows'],
            'meta'            => ['headers' => $read['headers'], 'mapping' => ProductImport::match($read['headers'], (array) data_get($saved, 'columns', [])), 'options' => ['mode' => 'update', 'currency' => PalletSettings::get('general.currency'), 'unknown_categories' => 'create', 'status' => PalletSettings::get('catalog.new_status')]],
        ]);

        return response()->json($this->session($session));
    }

    public function show(string $id)
    {
        return response()->json($this->session($this->draft($id)));
    }

    /** PUT products/import/{id} { mapping, options, save_as } → every row with its action and problems. */
    public function review(Request $request, string $id)
    {
        $session = $this->draft($id);
        $meta    = (array) $session->meta;
        if ($request->has('mapping')) {
            $meta['mapping'] = array_map(fn ($field) => $field === 'ignore' || isset(ProductImport::FIELDS[$field]) ? $field : null, (array) $request->input('mapping'));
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
            $saved[$name] = ['name' => $name, 'columns' => collect($meta['mapping'])->mapWithKeys(fn ($field, $index) => [$meta['headers'][$index] => $field])->filter()->all()];
            Setting::configureCompany(self::MAPPINGS, $saved);
        }
        $rows = collect(ProductImport::review($session));

        return response()->json(['id' => $session->uuid, 'rows' => $rows, 'counts' => ['all' => $rows->count(), 'new' => $rows->where('action', 'new')->count(), 'update' => $rows->where('action', 'update')->count(), 'error' => $rows->where('action', 'error')->count(), 'skip' => $rows->whereIn('action', ['skip', 'same'])->count(), 'warning' => $rows->filter(fn ($row) => $row['warnings'])->count()]]);
    }

    /** POST products/import/{id}/commit */
    public function commit(string $id)
    {
        return response()->json(ProductImport::commit($this->draft($id)));
    }

    /** GET products/import/template */
    public function template()
    {
        $columns = ['name', 'sku', 'barcode', 'category', 'supplier', 'unit_price', 'unit_cost', 'reorder_point', 'reorder_quantity', 'weight', 'dimensions'];
        $example = ['Corner Brace 90°', 'CRN-0001', '', 'Brackets', '', '4.80', '2.15', '40', '100', '0.35', '10 x 10 x 4 cm'];

        return $this->file([array_map(fn ($field) => $field === 'dimensions' ? 'L x W x H' : ProductImport::FIELDS[$field][0], $columns), $example], 'products-template', 'csv');
    }

    /** POST products/export { ids | filters, columns, format, stock_by_warehouse } */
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
        $chosen   = array_values(array_intersect(array_keys(self::COLUMNS), (array) $request->input('columns', []) ?: ['name', 'sku', 'category', 'on_hand', 'available', 'unit_price', 'supplier']));
        $stock    = DB::table('pallet_inventories as i')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'i.warehouse_uuid')->whereIn('i.product_uuid', $products->pluck('uuid'))->whereNull('i.deleted_at')
            ->selectRaw('i.product_uuid, w.name as warehouse, SUM(i.quantity) as on_hand, SUM(i.reserved_quantity) as reserved, SUM(i.available_quantity) as available')->groupBy('i.product_uuid', 'w.name')->get();
        $houses = $request->boolean('stock_by_warehouse') ? $stock->pluck('warehouse')->filter()->unique()->sort()->values() : collect();

        $rows = [array_merge(array_map(fn ($column) => self::COLUMNS[$column], $chosen), $houses->map(fn ($name) => "{$name} on hand")->all())];
        foreach ($products as $product) {
            $held   = $stock->where('product_uuid', $product->uuid);
            $scale  = 10 ** ProductImport::decimals($product->currency);
            $rows[] = array_merge(array_map(fn ($column) => match ($column) {
                'category'                                                                => $product->category?->name,
                'supplier'                                                                => $product->supplier?->name,
                'unit_price', 'sale_price', 'unit_cost'                                   => $product->{$column} !== null ? (float) $product->{$column} / $scale : null,
                'on_hand', 'reserved', 'available'                                        => (int) $held->sum($column),
                'tags'                                                                    => implode(', ', (array) $product->tags),
                'is_lot_tracked', 'is_serialized', 'is_perishable'                        => $product->{$column} ? 'Yes' : 'No',
                default                                                                   => $product->{$column},
            }, $chosen), $houses->map(fn ($name) => (int) $held->where('warehouse', $name)->sum('on_hand'))->all());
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
        $rows = (array) $session->rows;

        return [
            'id'       => $session->uuid,
            'file'     => $session->label,
            'rows'     => count($rows),
            'columns'  => collect((array) data_get($session->meta, 'headers'))->map(fn ($header, $index) => ['index' => $index, 'header' => $header, 'sample' => collect($rows)->map(fn ($row) => $row[$index] ?? '')->first(fn ($value) => $value !== ''), 'field' => data_get($session->meta, "mapping.{$index}")])->values(),
            'options'  => data_get($session->meta, 'options'),
            'fields'   => collect(ProductImport::FIELDS)->map(fn ($field, $key) => ['key' => $key, 'label' => $field[0], 'type' => $field[1]])->values(),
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
