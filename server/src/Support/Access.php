<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\Permission;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Auth\Schemas\Pallet;
use Fleetbase\Support\Auth;
use Illuminate\Support\Collection;

/**
 * Who may do what in Pallet: Fleetbase's permissions and nothing else. A permission is written
 * `approve purchase-order` (see Auth\Schemas\Pallet) and comes from a role, a policy or the person.
 * Administrators have them all. Limits elsewhere (an amount, a number of units) only say whether
 * something has to be approved, never by whom.
 */
class Access
{
    public static function can(string $permission, ?string $userUuid = null): bool
    {
        $user = $userUuid ? User::where('uuid', $userUuid)->first() : Auth::getUserFromSession();
        if (!$user) {
            // nobody behind the request: a command, a job or an API key, which have their own limits
            return $userUuid === null;
        }

        return $user->isAdmin() || self::holds(self::member($user->uuid), $permission);
    }

    /** What to say to somebody who may not, or null. */
    public static function refusal(string $permission, ?string $userUuid = null): ?string
    {
        if (self::can($permission, $userUuid)) {
            return null;
        }
        [$action, $resource] = explode(' ', $permission);
        $resource            = ['batch' => 'lot', 'inventory' => 'stock', 'inventory-reservation' => 'reservation', 'bin-location' => 'location', 'warehouse-zone' => 'zone'][$resource] ?? str_replace('-', ' ', $resource);
        $resource            = match (true) {
            $resource === 'stock'            => $resource,
            str_ends_with($resource, 's')    => $resource,
            default                          => $resource . 's',
        };

        return 'You do not have permission to ' . str_replace('-', ' ', $action) . " {$resource}. An administrator can give it to you in IAM.";
    }

    /** Everybody in the organization who may. @return Collection<int, User> */
    public static function people(string $permission): Collection
    {
        $members = CompanyUser::where('company_uuid', session('company'))->with('user')->get()->filter(fn ($member) => $member->user && !in_array($member->user->type, ['customer', 'contact'], true));

        return $members->filter(fn ($member) => $member->user->isAdmin() || self::holds($member, $permission))->map(fn ($member) => $member->user)->unique('uuid')->sortBy('name')->values();
    }

    /** Whether Pallet's permissions are installed. Until they are, nothing is guarded, as in every other extension. */
    public static function isInstalled(): bool
    {
        return Permission::where('name', 'pallet *')->exists();
    }

    public static function isAction(string $action, string $resource): bool
    {
        $known = collect((new Pallet())->resources)->firstWhere('name', $resource);

        return $known && in_array($action, $known['actions'], true);
    }

    private static function member(string $userUuid): ?CompanyUser
    {
        return CompanyUser::where('company_uuid', session('company'))->where('user_uuid', $userUuid)->first();
    }

    private static function holds(?CompanyUser $member, string $permission): bool
    {
        if (!$member) {
            return false;
        }
        [, $resource] = explode(' ', $permission);
        $names        = ["pallet {$permission}", "pallet * {$resource}", 'pallet *'];

        // an administrator of the organization has everything, also before Pallet's permissions are installed
        return $member->hasRole('Administrator') || $member->getAllPermissions()->whereIn('name', $names)->isNotEmpty();
    }
}
