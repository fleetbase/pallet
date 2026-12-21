<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\Accounts;
use Fleetbase\Carriers\CarrierDriver;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Models\CarrierAccount;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The organization's carrier accounts as Pallet uses them. The accounts themselves, their keys and their test
 * belong to Fleetbase ({@see Accounts}) and are shared with every module that books with carriers. What is Pallet's
 * own about an account is kept under `pallet` in the account's `modules`: whether Pallet uses it (`is_on`), whether
 * it is Pallet's default (`is_default`), and the warehouses that ship with it (`warehouses`; none: all of them).
 *
 * Connecting a carrier from Pallet's settings is changing Pallet's settings (`update setting`); everybody may see
 * which are connected.
 */
class CarrierAccounts
{
    public const MODULE = 'pallet';

    protected static ?bool $ready = null;

    /** Whether the tables are there. Until the migrations have run there are no accounts, and nothing else changes. */
    public static function ready(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = Accounts::ready() && Schema::hasColumn('pallet_shipments', 'carrier_key');
            } catch (\Throwable) {
                return false;
            }
        }

        return static::$ready;
    }

    public static function flush(): void
    {
        static::$ready = null;
        Accounts::flush();
    }

    public static function refusal(): ?string
    {
        return Access::refusal('update setting');
    }

    private static function allow(): void
    {
        if ($why = self::refusal()) {
            throw new \RuntimeException($why);
        }
    }

    public static function isDefault(CarrierAccount $account): bool
    {
        return (bool) $account->setting(self::MODULE, 'is_default', false);
    }

    /** @return string[] uuids of the warehouses that ship with it; empty: all of them */
    public static function warehouses(CarrierAccount $account): array
    {
        return array_values(array_filter((array) $account->setting(self::MODULE, 'warehouses', []), 'is_string'));
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    /** @return Collection<int, CarrierAccount> Pallet's default first */
    public static function all(): Collection
    {
        return self::ready() ? Accounts::all()->sortByDesc(fn (CarrierAccount $account) => self::isDefault($account))->values() : collect();
    }

    public static function find(string $id): CarrierAccount
    {
        return Accounts::find($id);
    }

    /** The Carriers page of Pallet's settings. */
    public static function page(): array
    {
        $page    = Accounts::page();
        $company = (string) session('company');

        return [
            'accounts'   => self::all()->map(fn (CarrierAccount $account) => self::shape($account))->values()->all(),
            'warehouses' => Warehouse::where('company_uuid', $company)->orderBy('name')->get(['uuid', 'name'])->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'name' => $warehouse->name])->all(),
            'is_ready'   => self::ready(), 'refusal' => self::refusal(),
        ] + $page;
    }

    /** An account as the browser may have it: no secret, only whether one is kept. */
    public static function shape(CarrierAccount $account): array
    {
        return ['is_enabled' => $account->isOnFor(self::MODULE), 'is_default' => self::isDefault($account), 'warehouses' => self::warehouses($account)] + Accounts::shape($account);
    }

    public static function webhookUrl(CarrierAccount $account): string
    {
        return Accounts::webhookUrl($account);
    }

    /* ── For a driver ─────────────────────────────────────────────────── */

    public static function driver(CarrierAccount $account): CarrierDriver
    {
        return Accounts::driver($account);
    }

    public static function context(CarrierAccount $account, ?CarrierProfile $profile = null): Account
    {
        return Accounts::context($account, $profile);
    }

    /** The account of that id as a driver gets it, when Pallet uses it; null when it is off, gone or unreadable. */
    public static function account(string $carrier, string $publicId): ?Account
    {
        $account = self::ready() ? CarrierAccount::where('carrier', $carrier)->where('public_id', $publicId)->first() : null;

        return $account && $account->isOnFor(self::MODULE) ? Accounts::account($carrier, $publicId) : null;
    }

    /**
     * Accounts a warehouse may ship with: turned on for Pallet, their carrier installed, and not kept to other
     * warehouses. The default comes first.
     *
     * @return Collection<int, CarrierAccount>
     */
    public static function usable(?string $warehouseUuid = null, ?string $capability = null): Collection
    {
        if (!self::ready()) {
            return collect();
        }

        return Accounts::usable(self::MODULE, $capability)->filter(function (CarrierAccount $account) use ($warehouseUuid) {
            $only = self::warehouses($account);

            return !$only || !$warehouseUuid || in_array($warehouseUuid, $only, true);
        })->sortByDesc(fn (CarrierAccount $account) => self::isDefault($account))->values();
    }

    /* ── Writing ──────────────────────────────────────────────────────── */

    /**
     * @param array{carrier?: string, name?: ?string, values?: array, credentials_source?: ?string, is_sandbox?: bool, is_enabled?: bool, is_default?: bool, warehouses?: string[], options?: array} $data
     *                                                                                                                                                                                                      `is_enabled`, `is_default` and `warehouses` are Pallet's own: turning an account off here leaves it on for the other modules.
     */
    public static function save(array $data, ?string $id = null): CarrierAccount
    {
        self::allow();
        if (!self::ready()) {
            throw new \RuntimeException('Pallet’s carrier tables are not there yet. An administrator has to run the migrations first.');
        }
        $own = [];
        if (array_key_exists('is_enabled', $data)) {
            $own['is_on'] = (bool) $data['is_enabled'];
        }
        if (array_key_exists('is_default', $data)) {
            $own['is_default'] = (bool) $data['is_default'] ?: null;
        }
        if (array_key_exists('warehouses', $data)) {
            $own['warehouses'] = Warehouse::where('company_uuid', session('company'))->whereIn('uuid', array_filter((array) $data['warehouses'], 'is_string'))->pluck('uuid')->all() ?: null;
        }
        // an account that is new, or that Pallet turns on, is on; one Pallet turns off stays connected for the others
        $account = Accounts::save(array_diff_key($data, ['is_enabled' => 1, 'is_default' => 1, 'warehouses' => 1]) + (!$id || !empty($own['is_on']) ? ['is_enabled' => true] : []) + ['modules' => [self::MODULE => $own]], $id);
        if (self::isDefault($account)) {
            foreach (Accounts::all() as $other) {
                $other->uuid !== $account->uuid && self::isDefault($other) && $other->configure(self::MODULE, ['is_default' => null])->save();
            }
        }

        return $account->refresh();
    }

    /** Asks the carrier whether the keys work, and keeps the answer on the account. */
    public static function test(CarrierAccount $account, bool $isAsked = true): bool
    {
        $isAsked && self::allow();

        return Accounts::test($account);
    }

    public static function mark(CarrierAccount $account, string $status, ?string $message = null): void
    {
        Accounts::mark($account, $status, $message);
    }

    /** Shipments it booked keep their carrier, tracking and labels; they cannot be asked about or voided any more. */
    public static function remove(string $id): void
    {
        self::allow();
        Accounts::remove($id);
    }
}
