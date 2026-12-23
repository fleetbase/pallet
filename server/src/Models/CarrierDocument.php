<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A paper a carrier gave for a booking: a parcel's label, a return label, a customs invoice. `content` is the file
 * itself, base64; `url` is where the carrier keeps it when it sent no file.
 *
 * @property ?string $uuid
 * @property ?string $public_id
 * @property ?string $shipment_uuid
 * @property ?string $sales_return_uuid
 * @property ?string $package_uuid
 * @property ?string $kind
 * @property ?string $format
 * @property ?string $parcel
 * @property ?string $tracking_number
 * @property ?string $url
 * @property ?string $content
 */
class CarrierDocument extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_carrier_documents';

    protected $publicIdType = 'carrier_document';

    protected $fillable = ['company_uuid', 'shipment_uuid', 'sales_return_uuid', 'package_uuid', 'carrier', 'kind', 'format', 'parcel', 'tracking_number', 'url', 'content'];

    protected $hidden = ['content'];
}
