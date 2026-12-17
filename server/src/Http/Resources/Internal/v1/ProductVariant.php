<?php

namespace Fleetbase\Pallet\Http\Resources\Internal\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

/**
 * A JsonResource forwards every unknown property to the model it wraps, through
 * __get. Naming that model here is what lets static analysis follow the forward;
 * without it every $this->column read is an undefined property.
 *
 * @mixin \Fleetbase\Pallet\Models\ProductVariant
 */
class ProductVariant extends FleetbaseResource
{
    public function toArray($request)
    {
        // Read the parent's reorder and Storefront fields without attaching it as a
        // relation. Reading $this->product lazily attached the product (with its
        // variants, by the model's $with), so the next serialisation of that shared
        // product embedded one level deeper: a list showing one product with variants
        // twenty times grew exponentially and never returned, holding the worker.
        $product = $this->relationLoaded('product')
            ? $this->getRelation('product')
            : $this->product()->without(['category', 'supplier', 'variants', 'files', 'photo'])->first(['uuid', 'storefront_product_uuid', 'reorder_point', 'reorder_quantity']);

        return [
            'id'                      => $this->when(Http::isInternalRequest(), $this->public_id, $this->public_id),
            'uuid'                    => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'               => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid'            => $this->company_uuid,
            'created_by_uuid'         => $this->created_by_uuid,
            'product_uuid'            => $this->product_uuid,
            'storefront_variant_uuid' => $this->storefront_variant_uuid,
            'product'                 => $this->whenLoaded('product', fn () => new Product($this->product)),
            'name'                    => $this->name,
            'display_name'            => $this->display_name,
            'sku'                     => $this->sku,
            'barcode'                 => $this->barcode,
            'photo_uuid'              => $this->photo_uuid,
            'photo_url'               => $this->photo_uuid ? $this->photo?->url : null,
            'option_values'           => $this->option_values,
            'currency'                => $this->currency,
            'unit_cost'               => $this->unit_cost,
            'unit_price'              => $this->unit_price,
            'sale_price'              => $this->sale_price,
            'declared_value'          => $this->declared_value,
            'weight'                  => $this->weight,
            'weight_unit'             => $this->weight_unit,
            'total_stock'             => (int) $this->total_stock,
            'available_stock'         => (int) $this->available_stock,
            'reserved_stock'          => (int) $this->reserved_stock,
            'is_out_of_stock'         => (bool) $this->is_out_of_stock,
            'inventory_summary'       => [
                'product_uuid'             => $this->product_uuid,
                'variant_uuid'             => $this->uuid,
                'storefront_product_uuid'  => $product?->storefront_product_uuid,
                'storefront_variant_uuid'  => $this->storefront_variant_uuid,
                'total_quantity'           => (int) $this->total_stock,
                'available_quantity'       => (int) $this->available_stock,
                'reserved_quantity'        => (int) $this->reserved_stock,
                'out_of_stock'             => (bool) $this->is_out_of_stock,
                'low_stock'                => $product?->reorder_point !== null && (int) $this->available_stock <= (int) $product->reorder_point,
                'reorder_point'            => (int) ($product?->reorder_point ?? 0),
                'reorder_quantity'         => (int) ($product?->reorder_quantity ?? 0),
            ],
            'status'          => $this->status,
            'meta'            => $this->meta,
            'updated_at'      => $this->updated_at,
            'created_at'      => $this->created_at,
        ];
    }
}
