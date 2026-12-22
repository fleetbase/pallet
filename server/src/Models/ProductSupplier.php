<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One supplier a product can be bought from, on that supplier's terms. At most one per
 * product is preferred; the product's own supplier_uuid follows it.
 *
 * @property string        $uuid
 * @property ?string       $public_id
 * @property string        $product_uuid
 * @property string        $supplier_uuid
 * @property ?string       $supplier_sku
 * @property ?int          $lead_time_days
 * @property ?int          $min_order_quantity
 * @property ?int          $pack_size
 * @property ?string       $unit_cost
 * @property ?string       $currency
 * @property bool          $is_preferred
 * @property Supplier|null $supplier
 * @property Product|null  $product
 * @property ?array        $price_breaks
 */
class ProductSupplier extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;

    /** @var string */
    protected $table = 'pallet_product_suppliers';

    /** @var string */
    protected $payloadKey = 'product_supplier';

    /** @var string */
    protected $publicIdType = 'product_supplier';

    /** @var array<int, string> */
    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'product_uuid',
        'supplier_uuid',
        'supplier_sku',
        'lead_time_days',
        'min_order_quantity',
        'pack_size',
        'unit_cost',
        'currency',
        'is_preferred',
        'notes',
        'meta',
        'price_breaks',
        'valid_from',
        'valid_to',
        'price_list',
        'previous_cost',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'lead_time_days'     => 'integer',
        'min_order_quantity' => 'integer',
        'pack_size'          => 'integer',
        'unit_cost'          => 'decimal:4',
        'is_preferred'       => 'boolean',
        'meta'               => Json::class,
        'price_breaks'       => Json::class,
        'valid_from'         => 'date',
        'valid_to'           => 'date',
        'previous_cost'      => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::updating(function ($row) {
            $was = (float) $row->getOriginal('unit_cost');
            if ($was > 0 && $row->isDirty('unit_cost') && round($was, 4) !== round((float) $row->unit_cost, 4)) {
                $row->previous_cost = $was;
            }
        });
    }

    /** @return array<int, array{from: int, price: float}> what a unit costs from some quantity on */
    public function breaks(): array
    {
        return array_map(fn ($one) => ['from' => (int) data_get($one, 'from'), 'price' => (float) data_get($one, 'price')], array_values((array) $this->price_breaks));
    }

    /** What a unit costs when this many are ordered. */
    public function priceFor(int $quantity): ?float
    {
        $price = $this->unit_cost !== null ? (float) $this->unit_cost : null;
        foreach ($this->breaks() as $one) {
            $price = $quantity >= $one['from'] ? $one['price'] : $price;
        }

        return $price;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }

    /** What a product's suppliers do by themselves, until someone switches it off for it. */
    public const RULES = ['use_preferred' => true, 'update_cost' => true, 'warn_below_minimum' => true];

    /** @return array<string, bool> */
    public static function rules(Product $product): array
    {
        return array_merge(self::RULES, array_intersect_key((array) data_get($product->meta, 'supplier_rules', []), self::RULES));
    }

    /** A receipt says what was paid last. Without a price list in force that is also what this supplier charges now. */
    public static function costReceived(?Product $product, ?string $supplierUuid, mixed $cost, ?string $currency = null): void
    {
        $row = $product && $supplierUuid && (float) $cost > 0 ? static::where('product_uuid', $product->uuid)->where('supplier_uuid', $supplierUuid)->first() : null;
        if (!$row) {
            return;
        }
        $row->meta = array_merge((array) $row->meta, ['last_cost' => (float) $cost]);
        if (!$row->price_list && self::rules($product)['update_cost']) {
            $row->fill(['unit_cost' => $cost] + array_filter(['currency' => $currency]));
        }
        $row->save();
    }

    /** Make this the one preferred supplier, and the product's supplier. */
    public function prefer(): void
    {
        static::where('product_uuid', $this->product_uuid)->where('uuid', '!=', $this->uuid)->update(['is_preferred' => false]);
        $this->is_preferred = true;
        $this->save();
        // through the model, so the change reaches the product's activity
        Product::where('uuid', $this->product_uuid)->first()?->update(['supplier_uuid' => $this->supplier_uuid]);
    }
}
