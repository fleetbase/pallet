<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/**
 * An organization's connection to a carrier that an extension brought. The values of its connection form are kept
 * encrypted in `credentials` and leave the server to nobody: see Support\CarrierAccounts.
 *
 * `status`: untested, connected or failed, with what the carrier said in `status_message`.
 * `warehouses`: uuids of the warehouses that ship with it; empty: all of them.
 * `credentials_source`: the id of credentials kept elsewhere that it uses in place of its own.
 *
 * @property ?string $uuid
 * @property ?string $public_id
 * @property ?string $company_uuid
 * @property ?string $carrier
 * @property ?string $name
 * @property ?string $credentials
 * @property ?string $credentials_source
 * @property ?array $options
 * @property ?array $warehouses
 * @property bool $is_sandbox
 * @property bool $is_enabled
 * @property bool $is_default
 * @property ?string $status
 * @property ?string $status_message
 * @property ?\Illuminate\Support\Carbon $tested_at
 * @property ?array $meta
 */
class CarrierAccount extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'pallet_carrier_accounts';

    protected $publicIdType = 'carrier_account';

    protected $fillable = ['company_uuid', 'carrier', 'name', 'credentials', 'credentials_source', 'options', 'warehouses', 'is_sandbox', 'is_enabled', 'is_default', 'status', 'status_message', 'tested_at', 'created_by_uuid', 'meta'];

    protected $hidden = ['credentials'];

    protected $casts = ['options' => Json::class, 'warehouses' => Json::class, 'meta' => Json::class, 'is_sandbox' => 'boolean', 'is_enabled' => 'boolean', 'is_default' => 'boolean', 'tested_at' => 'datetime'];

    /** The connection form's values. Unreadable (another app key) is the same as none: the account then asks for them again. */
    public function secrets(): array
    {
        if (!$this->credentials) {
            return [];
        }
        try {
            $values = json_decode(Crypt::decryptString($this->credentials), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($values) ? $values : [];
    }

    public function keep(array $values): static
    {
        $this->credentials = Crypt::encryptString(json_encode($values));

        return $this;
    }
}
