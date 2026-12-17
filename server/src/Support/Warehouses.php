<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseMember;
use Fleetbase\Pallet\Models\WarehouseRule;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Support\Auth;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * What a warehouse is set up to do: which one is the default, what is missing before it
 * can be used, its rules, and who may do what there. Screens and the flows that read a
 * warehouse's settings go through here, so a setting has one meaning.
 */
class Warehouses
{
    public const TYPES    = ['standard', 'distribution', 'fulfillment', 'cold-storage', 'hazmat', 'cross-dock', 'returns'];
    public const STATUSES = ['active', 'maintenance', 'inactive', 'closed'];
    public const DAYS     = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public const OPEN_PURCHASE = ['pending', 'approved', 'ordered', 'sent', 'confirmed', 'partial', 'partially_received'];
    /** The open purchase orders whose units are on their way: an approved one is not with the supplier yet. */
    public const INCOMING_PURCHASE = ['pending', 'ordered', 'sent', 'confirmed', 'partial', 'partially_received'];
    public const OPEN_SALES    = ['pending', 'confirmed', 'processing', 'partial', 'partially_fulfilled', 'allocated'];
    public const OPEN_PICKING  = ['pending', 'released', 'assigned', 'in_progress'];
    public const OPEN_COUNTS   = ['pending', 'scheduled', 'in_progress', 'counted', 'review'];
    public const OPEN_TRANSFER = ['requested', 'pending', 'approved', 'in_transit', 'shipped'];
    public const IN_TRANSIT    = ['in_transit', 'shipped'];

    /** Zones a new warehouse can start with: code, name, type, temperature controlled. */
    public const STARTS = [
        'empty' => [],
        'basic' => [['RCV', 'Receiving', 'receiving'], ['PICK', 'Pick', 'pick'], ['STG', 'Staging', 'staging'], ['QRN', 'Quarantine', 'quarantine']],
        'full'  => [['RCV', 'Receiving', 'receiving'], ['PICK', 'Pick', 'pick'], ['STG', 'Staging', 'staging'], ['QRN', 'Quarantine', 'quarantine'], ['BULK', 'Bulk', 'bulk'], ['DOCK', 'Docks', 'dock'], ['RTN', 'Returns', 'returns']],
    ];

    /** `meta.rules`: kept beside `Locations::rules()`, which reads the same place. */
    public const RULES = [
        'rotation'    => ['first_out' => 'fefo', 'no_expiry' => 'received', 'stop_before_days' => 0],
        'defaults'    => ['receiving' => null, 'quarantine' => null, 'returns' => null, 'staging' => null, 'damaged' => null],
        'capacity'    => ['when_full' => 'warn', 'mixed_products' => 'allowed', 'mixed_lots' => true],
        'picking'     => ['top_up' => false, 'order' => 'pick_then_bulk', 'from_staging' => false, 'recount_over' => null],
        // what `StockMoves::mixes()` reads; it follows capacity.mixed_products
        'allow_mixed' => true,
    ];

    /** `meta.docks` */
    public const DOCKS = ['next_free' => false, 'hold_outside_hours' => true, 'staged_wait_hours' => null, 'release_lane' => true];

    /** `meta.access` */
    public const ACCESS = [
        'visibility' => 'everyone',
        'approvals'  => [
            'adjustment' => ['over' => null, 'role' => 'supervisor'],
            'count'      => ['over' => null, 'role' => 'manager'],
            'transfer'   => ['over' => null, 'role' => 'manager'],
            'retire'     => ['role' => null],
        ],
    ];

    /** `meta.labels` */
    public const LABELS = ['template' => '100x50', 'barcode' => 'code128', 'arrow_up_to' => 2, 'show' => ['code', 'zone', 'shelf', 'type']];

    public const ROLES     = ['manager', 'supervisor', 'receiver', 'picker', 'counter'];
    public const ABILITIES = ['see', 'receive', 'move', 'pick', 'count', 'approve_counts', 'adjust', 'transfer', 'structure', 'rules'];
    public const CAN       = [
        'manager'    => self::ABILITIES,
        'supervisor' => ['see', 'receive', 'move', 'pick', 'count', 'approve_counts', 'adjust', 'transfer', 'structure'],
        'receiver'   => ['see', 'receive', 'move', 'count'],
        'picker'     => ['see', 'move', 'pick', 'count'],
        'counter'    => ['see', 'count'],
    ];

    /* ── Finding one ──────────────────────────────────────────────────── */

    public static function query()
    {
        return self::visible(Warehouse::query()->where('pallet_warehouses.company_uuid', session('company')));
    }

    public static function find(?string $id): Warehouse
    {
        return self::query()->where(fn ($where) => $where->where('pallet_warehouses.uuid', $id)->orWhere('pallet_warehouses.public_id', $id))->firstOrFail();
    }

    /** Leaves out warehouses that only their members may see, unless the person is one or runs the organisation. */
    public static function visible($query)
    {
        if (self::runsEverything()) {
            return $query;
        }

        return $query->where(fn ($where) => $where
            ->whereNull('pallet_warehouses.meta->access->visibility')
            ->orWhere('pallet_warehouses.meta->access->visibility', '!=', 'members')
            ->orWhere('pallet_warehouses.manager_uuid', session('user'))
            ->orWhereIn('pallet_warehouses.uuid', WarehouseMember::where('user_uuid', session('user'))->select('warehouse_uuid')));
    }

    /* ── The default ──────────────────────────────────────────────────── */

    public static function default(?string $company = null): ?Warehouse
    {
        return Warehouse::without(['place', 'sections', 'zones', 'docks'])->where('company_uuid', $company ?? session('company'))->where('is_default', true)->first();
    }

    /** The warehouse used when an order, adjustment or import names none. */
    public static function defaultUuid(?string $company = null): ?string
    {
        $default = self::default($company);

        return $default && $default->status === 'active' ? $default->uuid : null;
    }

    /** Why this one cannot be the default, or null. */
    public static function defaultRefusal(Warehouse $warehouse, ?string $status = null): ?string
    {
        $status ??= $warehouse->status;

        return $status === 'active' ? null : "{$warehouse->name} is not active, so it cannot be the default. Set its status to Active first.";
    }

    /** Makes one warehouse the default, or none. */
    public static function makeDefault(?Warehouse $warehouse): void
    {
        $was = self::default();
        DB::transaction(function () use ($warehouse) {
            Warehouse::where('company_uuid', session('company'))->where('is_default', true)->when($warehouse, fn ($query) => $query->where('uuid', '!=', $warehouse->uuid))->update(['is_default' => false]);
            if ($warehouse) {
                Warehouse::where('uuid', $warehouse->uuid)->update(['is_default' => true]);
                $warehouse->is_default = true;
                $warehouse->syncOriginalAttribute('is_default');
            }
            PalletSettings::save(['general' => ['default_warehouse_uuid' => $warehouse?->uuid]]);
        });

        if ($was?->uuid !== $warehouse?->uuid) {
            $about = $warehouse ?? $was;
            self::note($about, $warehouse ? 'Made the default warehouse' : 'No longer the default warehouse', ['default' => $was?->name], ['default' => $warehouse?->name]);
        }
    }

    /** Writes what somebody changed about a warehouse to the audit trail. */
    public static function note(Warehouse $warehouse, string $action, array $before = [], array $after = [], array $meta = []): void
    {
        \Fleetbase\Pallet\Models\Audit::create([
            'company_uuid'      => $warehouse->company_uuid,
            'created_by_uuid'   => session('user'),
            'performed_by_uuid' => session('user'),
            'auditable_uuid'    => $warehouse->uuid,
            'auditable_type'    => Warehouse::class,
            'event_type'        => 'warehouse',
            'action'            => $action,
            'old_values'        => $before ?: null,
            'new_values'        => $after ?: null,
            'meta'              => $meta + ['warehouse_uuid' => $warehouse->uuid],
            'completed_at'      => now(),
        ]);
    }

    /* ── Where it is, and what it still needs ─────────────────────────── */

    /** Its coordinates, or null when it has no address or the place was never put on the map. */
    public static function point(Warehouse $warehouse): ?array
    {
        $location = $warehouse->place?->location;
        $lat      = $location && method_exists($location, 'getLat') ? (float) $location->getLat() : 0.0;
        $lng      = $location && method_exists($location, 'getLng') ? (float) $location->getLng() : 0.0;

        return abs($lat) < 0.000001 && abs($lng) < 0.000001 ? null : ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
    }

    public static function hasStreet(Warehouse $warehouse): bool
    {
        return (bool) ($warehouse->place?->street1 || $warehouse->place?->city || $warehouse->place?->country);
    }

    public static function capacity(Warehouse $warehouse, ?float $locations = null): float
    {
        if (data_get($warehouse->meta, 'capacity_from') === 'locations') {
            return $locations ?? (float) BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->sum('capacity');
        }

        return (float) $warehouse->capacity;
    }

    /** One row of the setup checklist per warehouse. */
    public static function checklist($warehouses): array
    {
        $uuids = $warehouses->pluck('uuid');
        $count = fn (string $table) => DB::table($table)->whereIn('warehouse_uuid', $uuids)->whereNull('deleted_at')->groupBy('warehouse_uuid')->selectRaw('warehouse_uuid, count(*) as total')->pluck('total', 'warehouse_uuid');
        $zones = $count('pallet_warehouse_zones');
        $docks = $count('pallet_warehouse_docks');
        $rules = $count('pallet_warehouse_rules');
        $bins  = DB::table('pallet_bin_locations')->whereIn('warehouse_uuid', $uuids)->whereNull('deleted_at')->whereNull('retired_at')->groupBy('warehouse_uuid')->selectRaw('warehouse_uuid, count(*) as total, sum(capacity) as capacity')->get()->keyBy('warehouse_uuid');

        return $warehouses->map(function ($warehouse) use ($zones, $docks, $rules, $bins) {
            $checks = [
                'address'   => self::hasStreet($warehouse) && self::point($warehouse) !== null,
                'capacity'  => self::capacity($warehouse, (float) ($bins[$warehouse->uuid]->capacity ?? 0)) > 0,
                'zones'     => ($zones[$warehouse->uuid] ?? 0) > 0,
                'locations' => ($bins[$warehouse->uuid]->total ?? 0) > 0,
                'docks'     => ($docks[$warehouse->uuid] ?? 0) > 0,
                'hours'     => self::hasHours($warehouse),
                'manager'   => (bool) $warehouse->manager_uuid,
                'rules'     => ($rules[$warehouse->uuid] ?? 0) > 0 || data_get($warehouse->meta, 'rules') !== null,
            ];

            return ['uuid' => $warehouse->uuid, 'public_id' => $warehouse->public_id, 'name' => $warehouse->name, 'checks' => $checks, 'missing' => count(array_filter($checks, fn ($done) => !$done)), 'placed' => self::point($warehouse) !== null, 'has_place' => (bool) $warehouse->place_uuid];
        })->values()->all();
    }

    public static function hasHours(Warehouse $warehouse): bool
    {
        return collect(self::hours($warehouse))->contains(fn ($day) => $day['open']);
    }

    /** Opening hours by day, whatever was stored: `[{ day, open, from, to, receive_from, receive_to }]`. */
    public static function hours(Warehouse $warehouse): array
    {
        $stored = (array) ($warehouse->operating_hours ?? []);

        return array_map(function ($day) use ($stored) {
            $row = (array) ($stored[$day] ?? $stored[substr($day, 0, 3)] ?? collect($stored)->first(fn ($entry) => is_array($entry) && ($entry['day'] ?? null) === $day) ?? []);

            return [
                'day'          => $day,
                'open'         => (bool) ($row['open'] ?? (!empty($row['from']) && empty($row['closed']))),
                'from'         => $row['from'] ?? null,
                'to'           => $row['to'] ?? null,
                'receive_from' => $row['receive_from'] ?? null,
                'receive_to'   => $row['receive_to'] ?? null,
            ];
        }, self::DAYS);
    }

    /** Why a time falls outside when the warehouse is open, or null (also when it keeps no hours). */
    public static function closedAt(Warehouse $warehouse, \DateTimeInterface $from, \DateTimeInterface $to, bool $receiving = false): ?string
    {
        if (!self::hasHours($warehouse)) {
            return null;
        }
        $zone  = $warehouse->timezone ?: config('app.timezone');
        $start = \Illuminate\Support\Carbon::instance($from)->timezone($zone);
        $end   = \Illuminate\Support\Carbon::instance($to)->timezone($zone);
        $day   = self::hours($warehouse)[$start->dayOfWeekIso - 1];
        if (!$day['open']) {
            return "{$warehouse->name} is closed on {$start->format('l')}.";
        }
        $opens  = ($receiving ? $day['receive_from'] : null) ?: $day['from'];
        $closes = ($receiving ? $day['receive_to'] : null) ?: $day['to'];
        if (($opens && $start->format('H:i') < $opens) || ($closes && ($end->format('H:i') > $closes || !$end->isSameDay($start)) && $closes !== '24:00')) {
            return ($receiving ? 'Receiving is open ' : 'It is open ') . "{$opens} to {$closes} on {$start->format('l')}.";
        }

        return null;
    }

    /** What still needs this warehouse, so it can be seen before it is closed or deleted. */
    public static function links(Warehouse $warehouse): array
    {
        $uuid  = $warehouse->uuid;
        $stock = Inventory::where('warehouse_uuid', $uuid)->where('quantity', '!=', 0)->selectRaw('count(*) as total, coalesce(sum(quantity), 0) as units')->toBase()->first();
        $count = fn ($query, array $open) => $query->whereIn('status', $open)->count();

        return [
            'stock_rows'    => (int) $stock->total,
            'units'         => (int) $stock->units,
            'products'      => Inventory::where('warehouse_uuid', $uuid)->where('quantity', '!=', 0)->join('pallet_products', 'pallet_products.uuid', '=', 'pallet_inventories.product_uuid')->distinct()->limit(3)->pluck('pallet_products.sku')->filter()->values(),
            'transfers_in'  => $count(StockTransfer::where('to_warehouse_uuid', $uuid), self::OPEN_TRANSFER),
            'transfers_out' => $count(StockTransfer::where('from_warehouse_uuid', $uuid), self::OPEN_TRANSFER),
            'purchases'     => $count(PurchaseOrder::where('warehouse_uuid', $uuid), self::OPEN_PURCHASE),
            'sales'         => $count(SalesOrder::where('warehouse_uuid', $uuid), self::OPEN_SALES),
            'pick_lists'    => $count(PickList::where('warehouse_uuid', $uuid), self::OPEN_PICKING),
            'counts'        => $count(CycleCount::where('warehouse_uuid', $uuid), self::OPEN_COUNTS),
            'is_default'    => (bool) $warehouse->is_default,
        ];
    }

    /** Why it cannot be closed, or null. */
    public static function closingRefusal(Warehouse $warehouse): ?string
    {
        $links = self::links($warehouse);
        if ($links['units'] !== 0 || $links['stock_rows'] > 0) {
            return "{$links['units']} units are held here. Move or transfer them before closing.";
        }
        $open = $links['transfers_in'] + $links['transfers_out'] + $links['purchases'] + $links['sales'] + $links['pick_lists'];

        return $open > 0 ? "{$open} open orders, transfers or pick lists still use it." : null;
    }

    /* ── Settings ─────────────────────────────────────────────────────── */

    /** One group of settings over its defaults, with only the keys the group has. */
    public static function settings(?Warehouse $warehouse, string $group): array
    {
        $defaults = ['rules' => self::RULES, 'docks' => self::DOCKS, 'access' => self::ACCESS, 'labels' => self::LABELS][$group];

        return self::over($defaults, (array) data_get($warehouse?->meta, $group, []));
    }

    public static function saveSettings(Warehouse $warehouse, string $group, array $values): array
    {
        $before = self::settings($warehouse, $group);
        $after  = self::over($before, $values);
        if ($group === 'rules') {
            $after['allow_mixed'] = $after['capacity']['mixed_products'] !== 'never';
        }
        $warehouse->meta = array_merge((array) $warehouse->meta, [$group => $after]);
        $warehouse->save();

        $was     = Arr::dot($before);
        $is      = Arr::dot($after);
        $changed = array_filter(array_unique(array_merge(array_keys($was), array_keys($is))), fn ($key) => ($was[$key] ?? null) !== ($is[$key] ?? null));
        if ($changed) {
            self::note($warehouse, ['rules' => 'Rules changed', 'docks' => 'Dock rules changed', 'access' => 'Access changed', 'labels' => 'Label settings changed'][$group], Arr::only($was, $changed), Arr::only($is, $changed));
        }

        return $after;
    }

    /** `$values` laid over `$base`, keeping only keys `$base` knows; a list is replaced whole. */
    private static function over(array $base, array $values): array
    {
        foreach ($base as $key => $value) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $base[$key] = is_array($value) && Arr::isAssoc($value) && is_array($values[$key]) ? self::over($value, $values[$key]) : $values[$key];
        }

        return $base;
    }

    /** @return \Illuminate\Support\Collection<int, WarehouseRule> */
    public static function putAwayRules(string $warehouseUuid)
    {
        return WarehouseRule::where('warehouse_uuid', $warehouseUuid)->orderBy('position')->get();
    }

    /** The location a default names: a location, or the first open one in a zone. */
    public static function defaultLocation(Warehouse $warehouse, string $which): ?BinLocation
    {
        $value = data_get(self::settings($warehouse, 'rules'), "defaults.{$which}");
        if (!$value) {
            return null;
        }
        $query = BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNotIn('uuid', Locations::closed('putaway'));

        return (clone $query)->where('uuid', $value)->first() ?? $query->where('zone_uuid', $value)->orderBy('priority')->orderBy('bin_number')->first();
    }

    /**
     * Puts stock rows in the order a warehouse picks them, leaving out what it no longer
     * sells. With no rules of its own (or no warehouse) that is first expired, first out.
     */
    public static function rotate($query, ?string $warehouseUuid, string $table = 'pallet_inventories')
    {
        $warehouse = $warehouseUuid ? Warehouse::without(['place', 'sections', 'zones', 'docks'])->where('uuid', $warehouseUuid)->first() : null;
        if (!$warehouse || data_get($warehouse->meta, 'rules') === null) {
            return $query->orderByRaw("{$table}.expiry_date_at is null, {$table}.expiry_date_at asc")->orderBy("{$table}.received_at");
        }
        $rules = self::settings($warehouse, 'rules');
        $type  = "(select b.type from pallet_bin_locations b where b.uuid = {$table}.bin_location_uuid)";
        if (($days = (int) $rules['rotation']['stop_before_days']) > 0) {
            $query->where(fn ($where) => $where->whereNull("{$table}.expiry_date_at")->orWhere("{$table}.expiry_date_at", '>', now()->addDays($days)));
        }
        if (!$rules['picking']['from_staging']) {
            $query->whereRaw("coalesce({$type}, '') != 'staging'");
        }
        if ($rules['picking']['order'] === 'pick_then_bulk') {
            $query->orderByRaw("case when {$type} = 'pick' then 0 else 1 end");
        }
        match ($rules['rotation']['first_out']) {
            'lifo'           => $query->orderByDesc("{$table}.received_at"),
            'fifo', 'manual' => $query->orderBy("{$table}.received_at"),
            default          => $rules['rotation']['no_expiry'] === 'first' ? $query->orderByRaw("{$table}.expiry_date_at is null desc, {$table}.expiry_date_at asc")->orderBy("{$table}.received_at") : $query->orderByRaw("{$table}.expiry_date_at is null, {$table}.expiry_date_at asc")->orderBy("{$table}.received_at"),
        };

        return $query;
    }

    /* ── Who may do what ──────────────────────────────────────────────── */

    public static function runsEverything(): bool
    {
        $user = Auth::getUserFromSession();

        // no person behind the request: a command, a job or an API key, which have their own limits
        // roles belong to the person's place in the organisation, not to the person
        return !$user || $user->isAdmin() || (bool) $user->loadCompanyUser()->companyUser?->hasRole('Administrator');
    }

    public static function member(Warehouse $warehouse, ?string $user = null): ?WarehouseMember
    {
        return WarehouseMember::where('warehouse_uuid', $warehouse->uuid)->where('user_uuid', $user ?? session('user'))->first();
    }

    public static function roleOf(Warehouse $warehouse): ?string
    {
        return $warehouse->manager_uuid && $warehouse->manager_uuid === session('user') ? 'manager' : self::member($warehouse)?->role;
    }

    /**
     * Why this person may not do something at a warehouse, or null. A role there only takes
     * away from what their permissions give: somebody with no role is limited by who may see
     * the warehouse, not by the roles.
     */
    public static function refusal(Warehouse $warehouse, string $ability): ?string
    {
        if (self::runsEverything()) {
            return null;
        }
        $role = self::roleOf($warehouse);
        if ($role) {
            return in_array($ability, self::CAN[$role] ?? []) ? null : "Your role at {$warehouse->name} ({$role}) cannot do this.";
        }

        return match (data_get(self::settings($warehouse, 'access'), 'visibility')) {
            'members'       => "Only people who work at {$warehouse->name} can do this.",
            'members_read'  => $ability === 'see' ? null : "{$warehouse->name} is read-only for people who do not work there.",
            default         => null,
        };
    }

    /** The warehouse's own limit for something, when it set one. */
    public static function limit(?string $warehouseUuid, string $what): ?float
    {
        $meta = $warehouseUuid ? Warehouse::without(['place', 'sections', 'zones', 'docks'])->where('uuid', $warehouseUuid)->first()?->meta : null;
        $over = data_get($meta, "access.approvals.{$what}.over");

        return is_numeric($over) ? (float) $over : null;
    }

    /** Why this person may not let something through, when it is over the warehouse's limit. */
    public static function approvalRefusal(Warehouse $warehouse, string $what, float $amount): ?string
    {
        $rule = data_get(self::settings($warehouse, 'access'), "approvals.{$what}", []);
        $role = $rule['role'] ?? null;
        $over = $rule['over'] ?? null;
        if (!$role || self::runsEverything() || ($what !== 'retire' && (!is_numeric($over) || $amount <= (float) $over))) {
            return null;
        }
        $rank = array_flip(self::ROLES);
        $mine = self::roleOf($warehouse);

        return $mine && $rank[$mine] <= $rank[$role] ? null : "A {$role} at {$warehouse->name} has to approve this.";
    }

    /* ── Shared words ─────────────────────────────────────────────────── */

    /** The time zone nearest a point, within its country when that is known. */
    public static function timezoneAt(?float $lat, ?float $lng, ?string $country = null): ?string
    {
        $zones = [];
        if ($country && strlen($country) === 2) {
            $zones = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, strtoupper($country));
        }
        if (!$zones && ($lat === null || $lng === null)) {
            return null;
        }
        $zones = $zones ?: \DateTimeZone::listIdentifiers();
        if (count($zones) === 1 || $lat === null || $lng === null) {
            return $zones[0];
        }

        return collect($zones)->sortBy(function ($zone) use ($lat, $lng) {
            $at = (new \DateTimeZone($zone))->getLocation();
            if (!$at || ($at['latitude'] == 0 && $at['longitude'] == 0)) {
                return INF;
            }
            $across = min(abs($at['longitude'] - $lng), 360 - abs($at['longitude'] - $lng)) * cos(deg2rad($lat));

            return ($at['latitude'] - $lat) ** 2 + $across ** 2;
        })->first();
    }

    public static function zoneOf(?string $uuid): ?WarehouseZone
    {
        return $uuid ? WarehouseZone::where('uuid', $uuid)->first() : null;
    }
}
