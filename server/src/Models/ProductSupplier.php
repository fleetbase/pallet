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
    ];

    /** @var array<string, string> */
    protected $casts = [
        'lead_time_days'     => 'integer',
        'min_order_quantity' => 'integer',
        'pack_size'          => 'integer',
        'unit_cost'          => 'decimal:4',
        'is_preferred'       => 'boolean',
        'meta'               => Json::class,
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }

    /** Make this the one preferred supplier, and the product's supplier. */
    public function prefer(): void
    {
        static::where('product_uuid', $this->product_uuid)->where('uuid', '!=', $this->uuid)->update(['is_preferred' => false]);
        $this->is_preferred = true;
        $this->save();
        Product::where('uuid', $this->product_uuid)->update(['supplier_uuid' => $this->supplier_uuid]);
    }
}
