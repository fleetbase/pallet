<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;

/**
 * What a scanned or typed code is. One question for every scan field: a location, a
 * product or variant (barcode or SKU), a lot, a stock row, or a document by its number.
 * Barcodes win over codes people type, so a location called "100" never hides a product
 * whose barcode is 100.
 */
class Scan
{
    /** Documents by number, in the order their series are looked through. */
    private const DOCUMENTS = [
        'purchase_order' => [PurchaseOrder::class, 'order_number'],
        'sales_order'    => [SalesOrder::class, 'order_number'],
        'transfer'       => [StockTransfer::class, 'transfer_number'],
        'count'          => [CycleCount::class, 'count_number'],
        'pick_list'      => [PickList::class, 'pick_list_number'],
        'adjustment'     => [StockAdjustment::class, 'number'],
    ];

    /** @return array{kind: ?string, record: ?array, message: ?string} */
    public static function resolve(string $code, ?string $warehouse = null): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['kind' => null, 'record' => null, 'message' => 'Scan or type a code.'];
        }
        $place = $warehouse ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $warehouse)->orWhere('public_id', $warehouse))->value('uuid') : null;

        foreach (['location' => fn () => self::location($code, $place, true), 'product' => fn () => self::product($code, 'barcode'), 'variant' => fn () => self::variant($code, 'barcode'), 'lot' => fn () => self::lot($code), 'product ' => fn () => self::product($code, 'sku'), 'variant ' => fn () => self::variant($code, 'sku'), 'location ' => fn () => self::location($code, $place, false), 'stock' => fn () => self::stock($code)] as $kind => $find) {
            if ($record = $find()) {
                return ['kind' => trim($kind), 'record' => $record, 'message' => null];
            }
        }
        foreach (self::DOCUMENTS as $kind => [$model, $column]) {
            $record = $model::query()->withOnly([])->where('company_uuid', session('company'))->where(fn ($query) => $query->where($column, $code)->orWhere('public_id', $code))->first();
            if ($record) {
                return ['kind' => $kind, 'record' => ['uuid' => $record->uuid, 'id' => $record->public_id, 'name' => $record->{$column} ?: $record->public_id, 'status' => $record->status], 'message' => null];
            }
        }

        return ['kind' => null, 'record' => null, 'message' => "Nothing here has the code “{$code}”."];
    }

    private static function location(string $code, ?string $warehouse, bool $barcode): ?array
    {
        $location = Locations::scan($code, $warehouse) ?? ($warehouse ? Locations::scan($code) : null);
        if (!$location || ($barcode && $location->barcode !== $code)) {
            return null;
        }

        return [
            'uuid'           => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'zone' => $location->zone?->code ?: $location->zone?->name,
            'warehouse_uuid' => $location->warehouse_uuid, 'warehouse' => Warehouse::where('uuid', $location->warehouse_uuid)->value('name'), 'other_warehouse' => $warehouse !== null && $location->warehouse_uuid !== $warehouse,
            'capacity'       => (float) $location->capacity, 'free' => Locations::free($location), 'retired' => $location->retired_at !== null,
        ];
    }

    private static function product(string $code, string $column): ?array
    {
        $product = Product::where('company_uuid', session('company'))->where(fn ($query) => $column === 'barcode' ? $query->where('barcode', $code) : $query->where('sku', $code)->orWhere('public_id', $code))->first();

        return $product ? self::item($product) : null;
    }

    private static function variant(string $code, string $column): ?array
    {
        $variant = ProductVariant::where('company_uuid', session('company'))->where($column, $code)->first();
        $product = $variant ? Product::where('uuid', $variant->product_uuid)->first() : null;

        return $product ? ['uuid' => $variant->uuid, 'id' => $variant->public_id, 'name' => $variant->name, 'sku' => $variant->sku, 'product' => self::item($product)] : null;
    }

    private static function lot(string $code): ?array
    {
        $batch   = Batch::where('company_uuid', session('company'))->where('batch_number', $code)->latest()->first();
        $product = $batch ? Product::where('uuid', $batch->product_uuid)->first() : null;

        return $product ? ['uuid' => $batch->uuid, 'id' => $batch->public_id, 'name' => $batch->batch_number, 'expires' => $batch->expiry_date_at ? \Illuminate\Support\Carbon::parse($batch->expiry_date_at)->toIso8601String() : null, 'product' => self::item($product)] : null;
    }

    private static function stock(string $code): ?array
    {
        $row = Inventory::where('company_uuid', session('company'))->where('public_id', $code)->first();

        return $row ? ['uuid' => $row->uuid, 'id' => $row->public_id, 'name' => $row->product?->name, 'quantity' => (int) $row->quantity, 'warehouse_uuid' => $row->warehouse_uuid, 'location' => $row->binLocation?->bin_number, 'product' => $row->product ? self::item($row->product) : null] : null;
    }

    private static function item(Product $product): array
    {
        return ['uuid' => $product->uuid, 'id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'barcode' => $product->barcode, 'photo' => $product->photo_url, 'lot_tracked' => (bool) $product->is_lot_tracked, 'has_variants' => (bool) $product->has_variants, 'is_kit' => (bool) $product->is_kit];
    }
}
