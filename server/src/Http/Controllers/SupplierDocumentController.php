<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductImport;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\Purchasing;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\SupplierImport;
use Fleetbase\Pallet\Support\SupplierPrices;
use Fleetbase\Pallet\Support\Suppliers;
use Fleetbase\Pallet\Support\SupplierScore;
use Illuminate\Http\Request;

/**
 * The supplier list and document: terms, what it sells and for how much, its orders and how well
 * it delivers. The plain resource is in SupplierController.
 */
class SupplierDocumentController extends Controller
{
    private const SORTS = ['name', 'code', 'country', 'currency', 'payment_terms', 'lead_days', 'on_time', 'open_orders', 'open_value', 'last_order', 'status', 'created_at'];
    private const KINDS = ['contract', 'certificate', 'price_list', 'invoice', 'photo', 'file'];

    /** Order segments of the document, as statuses. */
    private const SEGMENTS = ['open', 'to_close', 'closed', 'cancelled', 'drafts', 'all'];

    /* ── The list ───────────────────────────────────────────────────────── */

    private function asked(Request $request)
    {
        return Suppliers::narrow(Suppliers::rows(), $request->only(['country', 'currency', 'category', 'type', 'query']) + ['ids' => array_filter(is_array($request->input('ids')) ? $request->input('ids') : explode(',', (string) $request->input('ids')))]);
    }

    private function sorted(Request $request, $rows)
    {
        $sort  = (string) $request->input('sort', 'name');
        $field = ltrim($sort, '-');
        $field = in_array($field, self::SORTS, true) ? $field : 'name';
        $value = fn ($row) => match (true) {
            $field === 'open_value'  => collect($row['open_value'])->sum('value'),
            is_string($row[$field])  => mb_strtolower($row[$field]),
            default                  => $row[$field],
        };
        // what has no value comes last either way
        [$with, $without] = $rows->partition(fn ($row) => $value($row) !== null);

        return $with->sortBy($value, SORT_REGULAR, str_starts_with($sort, '-'))->concat($without)->values();
    }

    /** GET suppliers/table?view=&country=&currency=&category=&query=&sort=&page=&limit= */
    public function table(Request $request)
    {
        $rows   = $this->sorted($request, Suppliers::view($this->asked($request), $request->input('view')));
        $limit  = min(200, max(1, (int) $request->input('limit', 50)));
        $page   = max(1, (int) $request->input('page', 1));
        $values = $rows->flatMap(fn ($row) => $row['open_value'])->groupBy('currency')->map(fn ($group, $currency) => ['currency' => $currency, 'value' => $group->sum('value')])->values();
        $shown  = $rows->forPage($page, $limit)->values();

        return response()->json(['data' => $shown, 'meta' => [
            'total'  => $rows->count(), 'from' => $shown->isEmpty() ? null : ($page - 1) * $limit + 1, 'to' => $shown->isEmpty() ? null : ($page - 1) * $limit + $shown->count(), 'current_page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $limit)), 'per_page' => $limit,
            'active' => $rows->where('status', 'active')->count(), 'values' => $values, 'on_time' => ($rated = $rows->whereNotNull('on_time'))->isEmpty() ? null : (int) round($rated->avg('on_time')),
        ]]);
    }

    /** GET suppliers/table/counts: how many each view has, and what the filters can offer. */
    public function counts(Request $request)
    {
        $rows = $this->asked($request);

        return response()->json(collect(Suppliers::VIEWS)->mapWithKeys(fn ($view) => [$view => Suppliers::view($rows, $view)->count()])->all() + ['facets' => Suppliers::facets(Suppliers::rows())]);
    }

    /** GET suppliers/table/export */
    public function export(Request $request)
    {
        $rows = $this->sorted($request, Suppliers::view($this->asked($request), $request->input('view')));

        return ProductTimeline::csv(['Name', 'Code', 'Type', 'Status', 'Email', 'Phone', 'Country', 'Currency', 'Payment terms', 'Lead time (days)', 'On-time %', 'Open orders', 'Open value', 'Last order', 'Preferred for'], $rows->map(fn ($row) => [$row['name'], $row['code'], $row['type'], $row['status'], $row['email'], $row['phone'], $row['country'], $row['currency'], $row['payment_terms'], $row['lead_days'], $row['on_time'], $row['open_orders'], collect($row['open_value'])->map(fn ($one) => "{$one['currency']} " . number_format($one['value'] / 10 ** ProductImport::decimals($one['currency']), ProductImport::decimals($one['currency']), '.', ''))->implode(' + '), $row['last_order'], $row['preferred']]), 'suppliers.csv');
    }

    /** POST suppliers/import (file, apply?): what a spreadsheet of suppliers would add and change, or adds and changes it. */
    public function import(Request $request)
    {
        $request->validate(['file' => 'required|file|max:20480']);

        return StockControl::attempt(fn () => SupplierImport::run($request->file('file'), $request->boolean('apply')));
    }

    /* ── One supplier ───────────────────────────────────────────────────── */

    /** GET suppliers/{id}/document */
    public function show(string $id)
    {
        return response()->json(Suppliers::show(Suppliers::find($id)));
    }

    /** GET suppliers/form: what the form offers. */
    public function form()
    {
        return response()->json(['currency' => PalletSettings::currency(), 'taxes' => (array) PalletSettings::get('purchasing.taxes', []), 'over_receipt' => (float) PalletSettings::get('receiving.over_tolerance', 5)]);
    }

    /** GET suppliers/alike?name=&code=&tax_number=&email=&except= */
    public function alike(Request $request)
    {
        return response()->json(['suppliers' => Suppliers::alike($request->only(['name', 'code', 'tax_number', 'email']), $request->input('except'))]);
    }

    /** POST suppliers/form { supplier } */
    public function store(Request $request)
    {
        return $this->write(null, (array) $request->input('supplier'));
    }

    /** PUT suppliers/{id}/document { supplier }: only what is named changes. */
    public function update(Request $request, string $id)
    {
        return $this->write(Suppliers::find($id), (array) $request->input('supplier'));
    }

    private function write($supplier, array $data)
    {
        $issues = Suppliers::issues($data, $supplier);
        if ($issues) {
            return response()->json(['errors' => array_values($issues), 'issues' => $issues], 422);
        }

        return StockControl::attempt(function () use ($supplier, $data) {
            $supplier = Suppliers::save($supplier, $data);

            return ['uuid' => $supplier->uuid, 'public_id' => $supplier->public_id, 'name' => $supplier->name, 'status' => Suppliers::stage($supplier->status)];
        });
    }

    /** POST suppliers/{id}/status { status, reason } */
    public function status(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['status' => Suppliers::setStatus(Suppliers::find($id), (string) $request->input('status'), $request->input('reason'))->status]);
    }

    /** GET suppliers/{id}/activity */
    public function activity(string $id)
    {
        return response()->json(['events' => Suppliers::activity(Suppliers::find($id))]);
    }

    /** GET suppliers/{id}/performance?months=12 */
    public function performance(Request $request, string $id)
    {
        return response()->json(SupplierScore::performance(Suppliers::find($id), min(36, max(3, (int) $request->input('months', 12)))));
    }

    /* ── What it sells ──────────────────────────────────────────────────── */

    /** GET suppliers/{id}/products?query= */
    public function products(Request $request, string $id)
    {
        $supplier = Suppliers::find($id);
        $all      = SupplierPrices::products($supplier);
        $rows     = $request->input('query') ? SupplierPrices::products($supplier, $request->input('query')) : $all;

        return response()->json(['rows' => $rows->take(500)->values(), 'count' => $rows->count(), 'lists' => SupplierPrices::lists($supplier, $all)]);
    }

    /** PUT suppliers/{id}/products/{product}: what it charges for one product. */
    public function saveProduct(Request $request, string $id, string $product)
    {
        $request->validate(['lead_days' => 'nullable|integer|min:0|max:999', 'moq' => 'nullable|integer|min:0', 'pack_size' => 'nullable|integer|min:1', 'price' => 'nullable|numeric|min:0', 'currency' => 'nullable|alpha|size:3', 'breaks' => 'array']);
        $supplier = Suppliers::find($id);
        $product  = Product::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $product)->orWhere('public_id', $product))->firstOrFail();

        return StockControl::attempt(fn () => ['uuid' => SupplierPrices::write($supplier, $product, $request->only(['supplier_sku', 'pack_size', 'pack_name', 'moq', 'price', 'currency', 'lead_days', 'notes', 'breaks', 'is_preferred']))->uuid]);
    }

    /** DELETE suppliers/{id}/products/{product} */
    public function removeProduct(string $id, string $product)
    {
        $supplier = Suppliers::find($id);
        $row      = ProductSupplier::where('supplier_uuid', $supplier->uuid)->where('product_uuid', $product)->first();
        if ($row) {
            SupplierPrices::remove($row);
        } else {
            Product::where('company_uuid', session('company'))->where('uuid', $product)->where('supplier_uuid', $supplier->uuid)->firstOrFail()->update(['supplier_uuid' => null]);
        }

        return response()->json(['removed' => true]);
    }

    /** GET suppliers/{id}/products/export */
    public function exportProducts(string $id)
    {
        $supplier = Suppliers::find($id);
        $amount   = fn ($value, $currency) => $value === null ? null : $value / 10 ** ProductImport::decimals($currency);

        return ProductTimeline::csv(['Product', 'Our SKU', 'Supplier SKU', 'Pack', 'Pack size', 'MOQ', 'Currency', 'Price', 'Price breaks', 'Lead time (days)', 'Last cost', 'Preferred', 'Price list', 'Valid from', 'Valid to'], SupplierPrices::products($supplier)->map(fn ($row) => [$row['name'], $row['sku'], $row['supplier_sku'], $row['pack_name'], $row['pack_size'], $row['moq'], $row['currency'], $amount($row['price'], $row['currency']), collect($row['breaks'])->map(fn ($one) => "{$one['from']}: {$amount($one['price'], $row['currency'])}")->implode('; '), $row['lead_days'], $amount($row['last_cost'], $row['currency']), $row['is_preferred'] ? 'Yes' : 'No', $row['price_list'], $row['valid_from'], $row['valid_to']]), 'price-list-' . ($supplier->internal_id ?: $supplier->public_id) . '.csv');
    }

    /* ── A price list ───────────────────────────────────────────────────── */

    /** POST suppliers/{id}/price-lists (file) → the session to map and look through. */
    public function startPrices(Request $request, string $id)
    {
        $request->validate(['file' => 'required|file|max:20480']);
        $supplier = Suppliers::find($id);

        return StockControl::attempt(fn () => SupplierPrices::review($supplier, SupplierPrices::start($supplier, $request->file('file'))));
    }

    /** PUT suppliers/{id}/price-lists/{session} { mapping?, valid_from?, valid_to?, currency?, name?, choices? } → what it would change now. */
    public function adjustPrices(Request $request, string $id, string $session)
    {
        $supplier = Suppliers::find($id);

        return StockControl::attempt(fn () => SupplierPrices::review($supplier, SupplierPrices::adjust(SupplierPrices::session($supplier, $session), $request->only(['mapping', 'valid_from', 'valid_to', 'currency', 'name', 'choices']))));
    }

    /** POST suppliers/{id}/price-lists/{session}/apply { skip } */
    public function applyPrices(Request $request, string $id, string $session)
    {
        $supplier = Suppliers::find($id);

        return StockControl::attempt(fn () => SupplierPrices::apply($supplier, SupplierPrices::session($supplier, $session), $request->boolean('skip')));
    }

    /* ── Its orders ─────────────────────────────────────────────────────── */

    /** GET suppliers/{id}/orders?view= */
    public function orders(Request $request, string $id)
    {
        $supplier = Suppliers::find($id);
        $orders   = PurchaseDocument::rows()->where('pallet_purchase_orders.supplier_uuid', $supplier->uuid)->orderByRaw('coalesce(pallet_purchase_orders.order_created_at, pallet_purchase_orders.created_at) desc')->orderByDesc('pallet_purchase_orders.id')->get();
        $segment  = fn ($order) => match ($stage = Purchasing::stage($order, (int) $order->line_count)) {
            'draft'                  => 'drafts',
            'received'               => 'to_close',
            'closed', 'closed_short' => 'closed',
            'cancelled'              => 'cancelled',
            default                  => 'open',
        };
        $groups   = $orders->groupBy($segment);
        $view     = in_array($request->input('view'), self::SEGMENTS, true) ? $request->input('view') : 'open';
        $shown    = $view === 'all' ? $orders : $groups->get($view, collect());
        $uuids    = $shown->pluck('uuid');
        $asked    = PurchaseDocument::asked($uuids);
        $issues   = PurchaseDocument::issues($uuids);
        $nobody   = Suppliers::unassigned($supplier);

        return response()->json([
            'rows'       => $shown->take(200)->map(fn ($order) => PurchaseDocument::row($order, $asked, $issues))->values(),
            'counts'     => collect(self::SEGMENTS)->mapWithKeys(fn ($name) => [$name => $name === 'all' ? $orders->count() : $groups->get($name, collect())->count()]),
            'unassigned' => ['orders' => $nobody->map(fn ($order) => ['uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id])->values(), 'skus' => $nobody->flatMap(fn ($order) => $order->items->map(fn ($item) => $item->product?->sku ?: $item->product?->name))->filter()->unique()->take(4)->values()],
        ]);
    }

    /** POST suppliers/{id}/orders/assign { ids } */
    public function assign(Request $request, string $id)
    {
        $supplier = Suppliers::find($id);

        return StockControl::attempt(fn () => ['orders' => Suppliers::assign($supplier, array_filter((array) $request->input('ids')))]);
    }

    /* ── Its documents ──────────────────────────────────────────────────── */

    /** GET suppliers/{id}/documents */
    public function documents(string $id)
    {
        $supplier = Suppliers::find($id);

        return response()->json(['files' => File::where('company_uuid', $supplier->company_uuid)->where('subject_uuid', $supplier->uuid)->orderByDesc('id')->get()
            ->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'kind' => data_get($file->meta, 'kind') ?: (str_starts_with((string) $file->content_type, 'image/') ? 'photo' : 'file'), 'by' => StockControl::person($file->uploader_uuid)['name'] ?? null, 'added_at' => $file->created_at?->toIso8601String(), 'expires_at' => data_get($file->meta, 'expires_at'), 'size' => (int) $file->file_size, 'url' => $file->url, 'type' => $file->content_type])]);
    }

    /** PUT suppliers/{id}/documents/{file} { kind?, expires_at? } */
    public function changeDocument(Request $request, string $id, string $file)
    {
        $file = $this->file($id, $file);
        $meta = (array) $file->meta;
        if (in_array($request->input('kind'), self::KINDS, true)) {
            $meta['kind'] = $request->input('kind');
        }
        if ($request->has('expires_at')) {
            $request->validate(['expires_at' => 'nullable|date']);
            $meta['expires_at'] = $request->input('expires_at');
        }
        $file->fill(['meta' => $meta])->save();

        return response()->json(['uuid' => $file->uuid]);
    }

    /** DELETE suppliers/{id}/documents/{file} */
    public function removeDocument(string $id, string $file)
    {
        $this->file($id, $file)->delete();

        return response()->json(['deleted' => true]);
    }

    private function file(string $id, string $file): File
    {
        $supplier = Suppliers::find($id);

        return File::where('company_uuid', $supplier->company_uuid)->where('subject_uuid', $supplier->uuid)->where('uuid', $file)->firstOrFail();
    }
}
