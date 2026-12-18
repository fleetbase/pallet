<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Http\Resources\Internal\v1\Product as ProductResource;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductFields;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The product edit sheet's server: everything its fields start from in one answer, the
 * company's own fields, its files, and putting lot counts right before a delete.
 */
class ProductEditController extends Controller
{
    /** GET products/editor?id=: what an edit (or, without an id, a new product) starts from. */
    public function show(Request $request)
    {
        $product = $request->filled('id') ? $this->product((string) $request->input('id'))->load(['supplier', 'category', 'files']) : null;
        $held    = $product ? Inventory::where('product_uuid', $product->uuid)->where('quantity', '>', 0)->selectRaw('COUNT(*) as held_rows, COALESCE(SUM(quantity), 0) as units')->toBase()->first() : null;
        $source  = $product && data_get($product->meta, 'duplicated_from') ? Product::withTrashed()->where('company_uuid', session('company'))->where('uuid', data_get($product->meta, 'duplicated_from'))->first() : null;
        $last    = $product ? DB::table('activity')->where('subject_id', $product->uuid)->where('subject_type', Product::class)->orderByDesc('id')->value('causer_id') ?? $product->created_by_uuid : null;

        return response()->json([
            'product'    => $product ? (new ProductResource($product))->resolve($request) : null,
            'saved_by'   => $last ? DB::table('users')->where('uuid', $last)->value('name') : null,
            'stock'      => ['rows' => (int) ($held->held_rows ?? 0), 'units' => (int) ($held->units ?? 0)],
            'suppliers'  => $product ? ProductSupplier::where('product_uuid', $product->uuid)->count() : 0,
            'source'     => $source ? ['id' => $source->public_id, 'name' => $source->name, 'sku' => $source->sku] : null,
            'fields'     => ProductFields::rows(),
            'values'     => (object) ($product ? ProductFields::values($product) : []),
            'warehouses' => Warehouse::where('company_uuid', session('company'))->orderBy('name')->get()->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'name' => $warehouse->name])->values(),
            'units'      => Product::where('company_uuid', session('company'))->whereNotNull('uom')->where('uom', '!=', '')->distinct()->orderBy('uom')->toBase()->pluck('uom'),
            'settings'   => ['currency' => PalletSettings::get('general.currency'), 'uom' => PalletSettings::get('general.unit_of_measure') ?: 'each', 'status' => PalletSettings::get('catalog.new_status'), 'sku_pattern' => PalletSettings::get('catalog.sku_pattern'), 'barcode_prefix' => PalletSettings::get('labels.barcode_prefix') ?: '200', 'label' => PalletSettings::get('labels.product_label')],
        ]);
    }

    /** POST products/fields { label, type, options, required } */
    public function addField(Request $request)
    {
        try {
            $field = ProductFields::add((string) $request->input('label'), (string) $request->input('type', 'text'), (array) $request->input('options', []), $request->boolean('required'));
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return response()->json(['uuid' => $field->uuid, 'fields' => ProductFields::rows()]);
    }

    /** DELETE products/fields/{field}: the field leaves every product, with its values. */
    public function removeField(string $field)
    {
        $record = ProductFields::all()->firstWhere('uuid', $field);
        if (!$record) {
            return response()->error('That field no longer exists.', 404);
        }
        DB::transaction(function () use ($record) {
            DB::table('custom_field_values')->where('custom_field_uuid', $record->uuid)->delete();
            $record->delete();
        });

        return response()->json(['fields' => ProductFields::rows()]);
    }

    /** PUT products/{id}/files { remove: [uuid], kinds: { uuid: kind } }: files taken off, and what each document is. */
    public function files(Request $request, string $id)
    {
        $product = $this->product($id);
        $files   = $product->files()->get()->keyBy('uuid');
        foreach ((array) $request->input('remove', []) as $uuid) {
            if ($file = $files->get($uuid)) {
                $file->delete();
                if ($product->photo_uuid === $uuid) {
                    $product->forceFill(['photo_uuid' => null])->save();
                }
            }
        }
        foreach ((array) $request->input('kinds', []) as $uuid => $kind) {
            if ($file = $files->get($uuid)) {
                File::where('uuid', $file->uuid)->update(['caption' => mb_substr((string) $kind, 0, 100) ?: null]);
            }
        }

        return response()->json(['files' => $product->files()->count()]);
    }

    /** POST products/{id}/recount-lots: each lot's recorded count becomes what its stock rows hold. */
    public function recountLots(string $id)
    {
        $product = $this->product($id);
        $changed = DB::transaction(function () use ($product) {
            $changed = 0;
            foreach ($product->batches()->lockForUpdate()->get() as $batch) {
                $held = (int) Inventory::where('batch_uuid', $batch->uuid)->sum('quantity');
                if ((int) $batch->quantity !== $held) {
                    $batch->forceFill(['quantity' => $held])->save();
                    $changed++;
                }
            }

            return $changed;
        });

        return response()->json(['changed' => $changed]);
    }

    protected function product(string $id): Product
    {
        return Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
