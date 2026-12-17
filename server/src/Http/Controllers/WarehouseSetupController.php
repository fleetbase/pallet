<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\DockAppointment;
use Fleetbase\Pallet\Models\PrintJob;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseMember;
use Fleetbase\Pallet\Models\WarehouseRule;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\LocationChanges;
use Fleetbase\Pallet\Support\Locations;
use Fleetbase\Pallet\Support\PutAway;
use Fleetbase\Pallet\Support\WarehouseFields;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Milon\Barcode\QRcode;

/** How a warehouse is run: its docks and their day, the people there, its rules and its labels. */
class WarehouseSetupController extends Controller
{
    private const SUBJECTS = [
        'purchase-order' => [PurchaseOrder::class, 'order_number'],
        'sales-order'    => [SalesOrder::class, 'order_number'],
        'transfer'       => [StockTransfer::class, 'transfer_number'],
    ];

    /** The warehouse, when this person may change that part of it. */
    private function open(string $id, string $ability): Warehouse
    {
        $warehouse = Warehouses::find($id);
        if ($refusal = Warehouses::refusal($warehouse, $ability)) {
            abort(response()->json(['errors' => [$refusal]], 403));
        }

        return $warehouse;
    }

    private function zone(Warehouse $warehouse): string
    {
        return $warehouse->timezone ?: config('app.timezone');
    }

    /* ── Docks ────────────────────────────────────────────────────────── */

    /** GET warehouses/{id}/docks?day=YYYY-MM-DD&span=day|week */
    public function docks(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $zone      = $this->zone($warehouse);
        $today     = now()->timezone($zone)->startOfDay();
        $from      = $request->input('day') ? Carbon::parse($request->input('day'), $zone)->startOfDay() : $today->copy();
        $to        = $from->copy()->addDays($request->input('span') === 'week' ? 7 : 1);
        $mine      = fn () => DockAppointment::with('dock')->where('warehouse_uuid', $warehouse->uuid)->where('status', '!=', 'cancelled');
        $booked    = $mine()->where('starts_at', '<', $to->copy()->utc())->where('ends_at', '>=', $from->copy()->utc())->orderBy('starts_at')->get();
        $now       = $mine()->where('status', 'arrived')->orderBy('arrived_at')->get()->groupBy('dock_uuid');
        $next      = $mine()->where('status', 'booked')->where('ends_at', '>=', now())->orderBy('starts_at')->get()->groupBy('dock_uuid');
        $docks     = WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->orderBy('dock_number')->get();
        $numbers   = $docks->pluck('dock_number', 'uuid');
        $lanes     = $this->lanes($warehouse, $numbers);
        $todays    = $mine()->where('starts_at', '>=', $today->copy()->utc())->where('starts_at', '<', $today->copy()->addDay()->utc())->get();
        $waiting   = collect($lanes)->where('units', '>', 0)->whereNotNull('since')->sortBy('since')->first();

        return response()->json([
            'timezone'     => $zone, 'now' => now(), 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(),
            'docks'        => $docks->map(fn ($dock) => $this->dock($dock) + [
                'now'  => ($at = ($now[$dock->uuid] ?? collect())->first()) ? $this->appointment($at) : null,
                'next' => ($after = ($next[$dock->uuid] ?? collect())->first()) ? $this->appointment($after) : null,
            ]),
            'appointments' => $booked->map(fn ($one) => $this->appointment($one)),
            'lanes'        => $lanes,
            'rules'        => Warehouses::settings($warehouse, 'docks'),
            'has_hours'    => Warehouses::hasHours($warehouse),
            'figures'      => ['today' => $todays->count(), 'done' => $todays->where('status', 'done')->count(), 'staged' => collect($lanes)->sum('units'), 'lanes' => collect($lanes)->where('units', '>', 0)->count(), 'waiting' => $waiting ? ['name' => $waiting['name'], 'since' => $waiting['since']] : null],
        ]);
    }

    private function dock(WarehouseDock $dock): array
    {
        return ['uuid' => $dock->uuid, 'id' => $dock->public_id, 'number' => $dock->dock_number, 'direction' => $dock->direction ?: 'both', 'type' => $dock->type, 'pallets' => is_numeric($dock->capacity) ? (int) $dock->capacity : null, 'status' => $dock->status ?: 'available', 'note' => data_get($dock->meta, 'note')];
    }

    private function appointment(DockAppointment $one): array
    {
        return ['id' => $one->public_id, 'dock' => $one->dock_uuid, 'dock_number' => $one->dock?->dock_number, 'direction' => $one->direction, 'subject' => $one->subject_uuid ? ['type' => $one->subject_type, 'uuid' => $one->subject_uuid] : null, 'number' => $one->subject_number, 'party' => $one->party, 'pallets' => $one->pallets, 'from' => $one->starts_at, 'to' => $one->ends_at, 'arrived_at' => $one->arrived_at, 'departed_at' => $one->departed_at, 'status' => $one->status, 'notes' => $one->notes];
    }

    /** Staging lanes are locations of type staging, or in a staging zone. */
    private function lanes(Warehouse $warehouse, $docks): array
    {
        $zones = WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->where('type', 'staging')->pluck('uuid');
        $lanes = BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->where(fn ($where) => $where->where('type', 'staging')->orWhereIn('zone_uuid', $zones))->orderBy('bin_number')->get();
        $held  = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->whereIn('i.bin_location_uuid', $lanes->pluck('uuid'))->whereNull('i.deleted_at')->where('i.quantity', '>', 0)->get(['i.bin_location_uuid as lane', 'i.quantity', 'i.created_at', 'i.updated_at', 'p.sku', 'p.name'])->groupBy('lane');
        $busy  = DockAppointment::where('warehouse_uuid', $warehouse->uuid)->where('status', 'arrived')->where('direction', 'outbound')->pluck('dock_uuid');

        return $lanes->map(function ($lane) use ($held, $docks, $busy) {
            $rows  = $held[$lane->uuid] ?? collect();
            $units = (int) $rows->sum('quantity');

            return ['uuid' => $lane->uuid, 'public_id' => $lane->public_id, 'name' => $lane->bin_number, 'dock' => $lane->dock_uuid, 'dock_number' => $docks[$lane->dock_uuid] ?? null, 'holding' => $rows->pluck('sku')->filter()->unique()->values(), 'units' => $units, 'capacity' => (float) $lane->capacity, 'since' => $units ? Carbon::parse($rows->min('created_at'))->toIso8601String() : null, 'state' => Locations::isBlocked($lane) ? 'blocked' : ($units === 0 ? 'free' : ($lane->dock_uuid && $busy->contains($lane->dock_uuid) ? 'loading' : 'waiting'))];
        })->all();
    }

    /** POST warehouses/{id}/docks, PATCH warehouses/{id}/docks/{dock} { number, direction, type, pallets, status, note } */
    public function saveDock(Request $request, string $id, ?string $dock = null)
    {
        $warehouse = $this->open($id, 'structure');
        $record    = $dock ? $this->findDock($warehouse, $dock) : new WarehouseDock(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'warehouse_uuid' => $warehouse->uuid, 'direction' => 'inbound', 'type' => 'leveller', 'status' => 'available']);
        $number    = $request->has('number') ? trim((string) $request->input('number')) : $record->dock_number;
        if (!$number) {
            return response()->error('A dock needs a number.', 422);
        }
        if (WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->where('dock_number', $number)->when($dock, fn ($query) => $query->where('uuid', '!=', $record->uuid))->exists()) {
            return response()->error("Dock {$number} already exists at {$warehouse->name}.", 422);
        }
        if ($request->filled('pallets') && (!is_numeric($request->input('pallets')) || $request->input('pallets') < 0)) {
            return response()->error('Give the number of pallets the dock takes, 0 or more.', 422);
        }
        $record->dock_number = $number;
        $record->fill($request->only(['direction', 'type', 'status']));
        if ($request->has('pallets')) {
            $record->capacity = $request->filled('pallets') ? (string) (int) $request->input('pallets') : null;
        }
        if ($request->has('note')) {
            $record->meta = array_merge((array) $record->meta, ['note' => trim((string) $request->input('note')) ?: null]);
        }
        $record->save();

        return response()->json(['dock' => $this->dock($record)]);
    }

    /** DELETE warehouses/{id}/docks/{dock} */
    public function deleteDock(string $id, string $dock)
    {
        $warehouse = $this->open($id, 'structure');
        $record    = $this->findDock($warehouse, $dock);
        $ahead     = DockAppointment::where('dock_uuid', $record->uuid)->whereIn('status', ['booked', 'arrived'])->where('ends_at', '>=', now())->count();
        if ($ahead) {
            return response()->error("{$ahead} appointments are booked at {$record->dock_number}. Move or cancel them first.", 422);
        }
        BinLocation::where('dock_uuid', $record->uuid)->update(['dock_uuid' => null]);
        $record->delete();

        return response()->json(['status' => 'ok']);
    }

    private function findDock(Warehouse $warehouse, ?string $id): WarehouseDock
    {
        return WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** GET warehouses/{id}/appointment-subjects?direction&query: open orders and transfers a truck can be booked for. */
    public function subjects(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $like      = '%' . addcslashes(trim((string) $request->input('query')), '%_') . '%';
        $isIn      = $request->input('direction') !== 'outbound';
        $orders    = ($isIn ? PurchaseOrder::with('supplier') : SalesOrder::with('customer'))->where('warehouse_uuid', $warehouse->uuid)->whereIn('status', $isIn ? Warehouses::OPEN_PURCHASE : Warehouses::OPEN_SALES)->where(fn ($where) => $where->where('order_number', 'like', $like)->orWhere('public_id', 'like', $like))->latest('created_at')->limit(20)->get()
            ->map(fn ($order) => ['uuid' => $order->uuid, 'type' => $isIn ? 'purchase-order' : 'sales-order', 'name' => $order->order_number ?: $order->public_id, 'party' => $isIn ? $order->supplier?->name : $order->customer?->name]);
        $transfers = StockTransfer::with(['fromWarehouse:uuid,name', 'toWarehouse:uuid,name'])->where($isIn ? 'to_warehouse_uuid' : 'from_warehouse_uuid', $warehouse->uuid)->whereIn('status', Warehouses::OPEN_TRANSFER)->where('transfer_number', 'like', $like)->latest('created_at')->limit(20)->get()
            ->map(fn ($transfer) => ['uuid' => $transfer->uuid, 'type' => 'transfer', 'name' => $transfer->transfer_number ?: $transfer->public_id, 'party' => $isIn ? $transfer->fromWarehouse?->name : $transfer->toWarehouse?->name]);

        return response()->json(['data' => $orders->concat($transfers)->values()]);
    }

    /** POST warehouses/{id}/appointments, PATCH warehouses/{id}/appointments/{appointment} */
    public function saveAppointment(Request $request, string $id, ?string $appointment = null)
    {
        $warehouse = $this->open($id, 'receive');
        $record    = $appointment ? $this->findAppointment($warehouse, $appointment) : new DockAppointment(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'warehouse_uuid' => $warehouse->uuid, 'status' => 'booked']);
        $zone      = $this->zone($warehouse);
        $rules     = Warehouses::settings($warehouse, 'docks');
        $record->fill($request->only(['direction', 'party', 'pallets', 'notes']));
        $record->direction ??= 'inbound';
        // times come as the wall clock at the warehouse
        foreach (['from' => 'starts_at', 'to' => 'ends_at'] as $key => $column) {
            if ($request->filled($key)) {
                $record->{$column} = Carbon::parse($request->input($key), $zone)->utc();
            }
        }
        if (!$record->starts_at || !$record->ends_at || $record->ends_at->lte($record->starts_at)) {
            return response()->error('An appointment needs a start before its end.', 422);
        }
        if ($request->has('subject')) {
            [$class, $number]       = self::SUBJECTS[$request->input('subject.type')] ?? [null, null];
            $subject                = $class ? $class::where('company_uuid', session('company'))->where('uuid', $request->input('subject.uuid'))->first() : null;
            $record->subject_type   = $subject ? $request->input('subject.type') : null;
            $record->subject_uuid   = $subject?->uuid;
            $record->subject_number = $subject ? ($subject->{$number} ?: $subject->public_id) : null;
        }
        $dock = $request->filled('dock') ? $this->findDock($warehouse, $request->input('dock')) : ($record->dock_uuid ? $record->dock : null);
        if (!$dock) {
            if (!$rules['next_free']) {
                return response()->error('Choose a dock.', 422);
            }
            $dock = WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->whereIn('direction', [$record->direction, 'both'])->where('status', 'available')->orderBy('dock_number')->get()->first(fn ($one) => !$this->clash($one, $record));
            if (!$dock) {
                return response()->error("No {$record->direction} dock is free then.", 422);
            }
        }
        if (in_array($dock->status, ['maintenance', 'closed'])) {
            return response()->error("{$dock->dock_number} is out of service.", 422);
        }
        if (!in_array($dock->direction ?: 'both', [$record->direction, 'both'])) {
            return response()->error("{$dock->dock_number} is for {$dock->direction} trucks.", 422);
        }
        if ($clash = $this->clash($dock, $record)) {
            $from = $clash->starts_at->copy()->timezone($zone)->format('H:i');
            $to   = $clash->ends_at->copy()->timezone($zone)->format('H:i');

            return response()->error("{$dock->dock_number} is taken from {$from} to {$to}" . ($clash->subject_number ? " by {$clash->subject_number}" : '') . '.', 422);
        }
        if (is_numeric($dock->capacity) && (int) $dock->capacity > 0 && (int) $record->pallets > (int) $dock->capacity) {
            return response()->error("{$dock->dock_number} takes {$dock->capacity} pallets at most.", 422);
        }
        $closed = Warehouses::closedAt($warehouse, $record->starts_at, $record->ends_at, $record->direction === 'inbound');
        if ($closed && $rules['hold_outside_hours']) {
            return response()->error($closed . ' Choose a time inside the hours, or allow appointments outside them in Dock rules.', 422);
        }
        $record->dock_uuid = $dock->uuid;
        $record->save();

        return response()->json(['appointment' => $this->appointment($record->load('dock')), 'warning' => $closed]);
    }

    private function clash(WarehouseDock $dock, DockAppointment $record): ?DockAppointment
    {
        return DockAppointment::where('dock_uuid', $dock->uuid)->whereIn('status', ['booked', 'arrived'])->when($record->exists, fn ($query) => $query->where('uuid', '!=', $record->uuid))->where('starts_at', '<', $record->ends_at)->where('ends_at', '>', $record->starts_at)->first();
    }

    private function findAppointment(Warehouse $warehouse, string $id): DockAppointment
    {
        return DockAppointment::where('warehouse_uuid', $warehouse->uuid)->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** POST warehouses/{id}/appointments/{appointment}/{step}: arrive, depart, cancel or reopen. */
    public function appointmentStep(string $id, string $appointment, string $step)
    {
        $warehouse = $this->open($id, 'receive');
        $record    = $this->findAppointment($warehouse, $appointment);
        $dock      = $record->dock;
        $allowed   = ['arrive' => ['booked'], 'depart' => ['arrived'], 'cancel' => ['booked', 'arrived'], 'reopen' => ['arrived', 'done', 'cancelled']][$step] ?? [];
        if (!in_array($record->status, $allowed)) {
            return response()->error("This appointment is {$record->status}, so that step does not apply.", 422);
        }
        if ($step === 'arrive' && ($other = DockAppointment::where('dock_uuid', $record->dock_uuid)->where('status', 'arrived')->first())) {
            return response()->error("{$dock?->dock_number} still has " . ($other->subject_number ?: $other->party ?: 'a truck') . ' at it.', 422);
        }
        DB::transaction(function () use ($record, $dock, $step, $warehouse) {
            $record->fill(match ($step) {
                'arrive' => ['status' => 'arrived', 'arrived_at' => now()],
                'depart' => ['status' => 'done', 'departed_at' => now()],
                'cancel' => ['status' => 'cancelled'],
                default  => ['status' => 'booked', 'arrived_at' => null, 'departed_at' => null],
            })->save();
            if ($dock && !in_array($dock->status, ['maintenance', 'closed'])) {
                $dock->status = DockAppointment::where('dock_uuid', $dock->uuid)->where('status', 'arrived')->exists() ? 'occupied' : 'available';
                $dock->save();
            }
            // an empty lane goes back to the pool when its carrier leaves
            if ($step === 'depart' && $record->direction === 'outbound' && Warehouses::settings($warehouse, 'docks')['release_lane']) {
                BinLocation::where('dock_uuid', $record->dock_uuid)->whereNotIn('uuid', DB::table('pallet_inventories')->whereNull('deleted_at')->where('quantity', '>', 0)->whereNotNull('bin_location_uuid')->select('bin_location_uuid'))->update(['dock_uuid' => null]);
            }
        });

        return response()->json(['appointment' => $this->appointment($record)]);
    }

    /** PATCH warehouses/{id}/lanes/{location} { dock } */
    public function lane(Request $request, string $id, string $location)
    {
        $warehouse = $this->open($id, 'structure');
        $lane      = Locations::find($location, $warehouse->uuid);
        if (!$lane) {
            return response()->error('That lane is not in this warehouse.', 404);
        }
        $lane->forceFill(['dock_uuid' => $request->filled('dock') ? $this->findDock($warehouse, $request->input('dock'))->uuid : null])->save();

        return response()->json(['status' => 'ok']);
    }

    /** PUT warehouses/{id}/settings/{group} */
    public function settings(Request $request, string $id, string $group)
    {
        $warehouse = $this->open($id, 'rules');
        $values    = $request->except(['group']);
        if ($group === 'docks' && isset($values['staged_wait_hours']) && (!is_numeric($values['staged_wait_hours']) || $values['staged_wait_hours'] <= 0)) {
            return response()->error('Give the hours staged stock may wait, more than 0, or leave it empty.', 422);
        }
        if ($group === 'access') {
            foreach ((array) data_get($values, 'approvals', []) as $rule) {
                if ((isset($rule['over']) && (!is_numeric($rule['over']) || $rule['over'] < 0)) || (isset($rule['role']) && !in_array($rule['role'], Warehouses::ROLES))) {
                    return response()->error('An approval needs a limit of 0 or more and a role.', 422);
                }
            }
            if (isset($values['visibility']) && !in_array($values['visibility'], ['everyone', 'members', 'members_read'])) {
                return response()->error('Choose who sees this warehouse.', 422);
            }
        }

        return response()->json(['settings' => Warehouses::saveSettings($warehouse, $group, $values)]);
    }

    /* ── Staff and access ─────────────────────────────────────────────── */

    /** GET warehouses/{id}/team */
    public function team(string $id)
    {
        $warehouse = Warehouses::find($id);
        $members   = WarehouseMember::with('user')->where('warehouse_uuid', $warehouse->uuid)->orderByRaw('field(role, "' . implode('", "', Warehouses::ROLES) . '")')->get();
        $people    = $members->pluck('user_uuid')->push($warehouse->manager_uuid)->filter()->unique();
        $count     = fn (string $table, array $open) => DB::table($table)->where('warehouse_uuid', $warehouse->uuid)->whereIn('assigned_to_uuid', $people)->whereIn('status', $open)->whereNull('deleted_at')->groupBy('assigned_to_uuid')->selectRaw('assigned_to_uuid, count(*) as total')->pluck('total', 'assigned_to_uuid');
        $picks     = $count('pallet_pick_lists', Warehouses::OPEN_PICKING);
        $counts    = $count('pallet_cycle_counts', Warehouses::OPEN_COUNTS);
        $receipts  = $count('pallet_purchase_orders', Warehouses::OPEN_PURCHASE);
        $worked    = DB::table('pallet_stock_transactions')->whereIn('created_by_uuid', $people)->groupBy('created_by_uuid')->selectRaw('created_by_uuid, max(created_at) as at')->pluck('at', 'created_by_uuid');
        $zones     = WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->orderBy('code')->get(['uuid', 'code', 'name']);
        $row       = fn ($user, $member) => [
            'uuid'        => $member?->uuid, 'user' => ['uuid' => $user->uuid, 'name' => $user->name, 'avatar' => $user->avatar_url ?? null], 'role' => $member?->role ?? 'manager', 'zones' => $member?->zones ?? [], 'shift' => $member?->shift, 'device' => $member?->device,
            'last_active' => collect([$user->last_login, $worked[$user->uuid] ?? null])->filter()->max(), 'is_me' => $user->uuid === session('user'), 'tasks' => ['picks' => (int) ($picks[$user->uuid] ?? 0), 'counts' => (int) ($counts[$user->uuid] ?? 0), 'receipts' => (int) ($receipts[$user->uuid] ?? 0)],
        ];
        $rows = $members->filter(fn ($member) => $member->user)->map(fn ($member) => $row($member->user, $member))->values();
        if ($warehouse->manager && !$members->contains('user_uuid', $warehouse->manager_uuid)) {
            $rows->prepend($row($warehouse->manager, null));
        }

        return response()->json([
            'members' => $rows, 'zones' => $zones, 'roles' => Warehouses::ROLES, 'abilities' => Warehouses::ABILITIES, 'can' => Warehouses::CAN, 'access' => Warehouses::settings($warehouse, 'access'),
            'manager' => $warehouse->manager ? ['uuid' => $warehouse->manager->uuid, 'name' => $warehouse->manager->name, 'role' => $warehouse->manager->role_name ?? null] : null,
        ]);
    }

    /** GET warehouses/people?query */
    public function people(Request $request)
    {
        $like = '%' . addcslashes(trim((string) $request->input('query')), '%_\\') . '%';

        return response()->json(['data' => DB::table('users as u')->join('company_users as c', 'c.user_uuid', '=', 'u.uuid')->where('c.company_uuid', session('company'))->whereNull('c.deleted_at')->whereNull('u.deleted_at')->where(fn ($where) => $where->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like))->orderBy('u.name')->distinct()->limit(30)->get(['u.uuid', 'u.name', 'u.email'])]);
    }

    /** POST warehouses/{id}/team, PATCH warehouses/{id}/team/{member} { user, role, zones, shift, device } */
    public function saveMember(Request $request, string $id, ?string $member = null)
    {
        $warehouse = $this->open($id, 'rules');
        $record    = $member ? WarehouseMember::where('warehouse_uuid', $warehouse->uuid)->where('uuid', $member)->firstOrFail() : new WarehouseMember(['company_uuid' => session('company'), 'warehouse_uuid' => $warehouse->uuid]);
        if (!$member) {
            $user = $request->input('user');
            if (!$user || !DB::table('company_users')->where('company_uuid', session('company'))->where('user_uuid', $user)->whereNull('deleted_at')->exists()) {
                return response()->error('Choose someone in this organisation.', 422);
            }
            if (Warehouses::member($warehouse, $user)) {
                return response()->error('This person is on the team already.', 422);
            }
            $record->user_uuid = $user;
        }
        $role = $request->input('role', $record->role);
        if (!in_array($role, Warehouses::ROLES)) {
            return response()->error('Choose a role.', 422);
        }
        $was          = $record->role;
        $record->role = $role;
        $record->fill($request->only(['shift', 'device']));
        if ($request->has('zones')) {
            $record->zones = WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->whereIn('uuid', (array) $request->input('zones'))->pluck('uuid')->all();
        }
        $record->save();
        if ($was !== $role) {
            Warehouses::note($warehouse, $member ? 'Role changed' : 'Joined the team', ['role' => $was], ['member' => $record->user?->name, 'role' => $role]);
        }

        return response()->json(['uuid' => $record->uuid]);
    }

    /** DELETE warehouses/{id}/team/{member} */
    public function removeMember(string $id, string $member)
    {
        $warehouse = $this->open($id, 'rules');
        $record    = WarehouseMember::where('warehouse_uuid', $warehouse->uuid)->where('uuid', $member)->firstOrFail();
        $record->delete();
        Warehouses::note($warehouse, 'Left the team', ['member' => $record->user?->name, 'role' => $record->role]);

        return response()->json(['status' => 'ok']);
    }

    /* ── Rules ────────────────────────────────────────────────────────── */

    /** GET warehouses/{id}/rules */
    public function rules(string $id)
    {
        $warehouse = Warehouses::find($id);

        return response()->json([
            'rules'      => Warehouses::putAwayRules($warehouse->uuid)->map(fn ($rule) => $rule->only(['uuid', 'when_type', 'when_value', 'target_type', 'target_value', 'choose_by', 'is_on'])),
            'settings'   => Warehouses::settings($warehouse, 'rules'),
            'zones'      => WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->orderBy('code')->get(['uuid', 'code', 'name', 'type']),
            'locations'  => BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->orderBy('bin_number')->limit(5000)->get(['uuid', 'bin_number as name', 'type']),
            'types'      => Locations::TYPES,
            'categories' => DB::table('categories')->where('company_uuid', session('company'))->where('for', 'pallet_product')->whereNull('deleted_at')->orderBy('name')->get(['uuid', 'name']),
            'tolerance'  => \Fleetbase\Pallet\Support\PalletSettings::get('counts.tolerance'),
        ]);
    }

    /** PUT warehouses/{id}/rules { rules: [...], settings: {...} }: the whole screen at once, so the order is what was seen. */
    public function saveRules(Request $request, string $id)
    {
        $warehouse = $this->open($id, 'rules');
        $rules     = $this->readRules($warehouse, (array) $request->input('rules', []));
        $settings  = (array) $request->input('settings', []);
        $ahead     = data_get($settings, 'rotation.stop_before_days');
        $over      = data_get($settings, 'picking.recount_over');
        if (($ahead !== null && (!is_numeric($ahead) || $ahead < 0)) || ($over !== null && (!is_numeric($over) || $over < 0))) {
            return response()->error('Days and percentages are numbers of 0 or more.', 422);
        }
        DB::transaction(function () use ($warehouse, $rules, $settings) {
            $old   = Warehouses::putAwayRules($warehouse->uuid)->keyBy('uuid');
            $plain = fn ($list) => collect($list)->map(fn ($rule) => Arr::only($rule, ['when_type', 'when_value', 'target_type', 'target_value', 'choose_by', 'is_on']))->values()->toJson();
            $was   = $plain($old->values()->map->toArray());
            $kept  = [];
            foreach ($rules as $position => $values) {
                $record = $old[$values['uuid'] ?? ''] ?? new WarehouseRule(['company_uuid' => session('company'), 'warehouse_uuid' => $warehouse->uuid]);
                $record->fill(Arr::except($values, 'uuid') + ['position' => $position + 1])->save();
                $kept[] = $record->uuid;
            }
            WarehouseRule::where('warehouse_uuid', $warehouse->uuid)->whereNotIn('uuid', $kept)->get()->each->delete();
            if ($was !== $plain($rules)) {
                Warehouses::note($warehouse, 'Put-away rules changed', ['rules' => $old->count()], ['rules' => count($rules)]);
            }
            Warehouses::saveSettings($warehouse, 'rules', $settings);
        });

        return $this->rules($warehouse->uuid);
    }

    private function readRules(Warehouse $warehouse, array $rules): array
    {
        return array_map(function ($rule, $index) use ($warehouse) {
            $number = $index + 1;
            $clean  = ['uuid' => $rule['uuid'] ?? null, 'when_type' => $rule['when_type'] ?? null, 'when_value' => isset($rule['when_value']) && $rule['when_value'] !== '' ? (string) $rule['when_value'] : null, 'target_type' => $rule['target_type'] ?? null, 'target_value' => ($rule['target_value'] ?? '') ?: null, 'choose_by' => $rule['choose_by'] ?? 'priority', 'is_on' => (bool) ($rule['is_on'] ?? true)];
            $why    = match (true) {
                !in_array($clean['when_type'], PutAway::WHEN)                                                                                                     => 'choose when it applies',
                !in_array($clean['target_type'], PutAway::TARGETS) || !in_array($clean['choose_by'], PutAway::CHOOSE)                                             => 'choose where it puts stock',
                in_array($clean['when_type'], ['quantity', 'expires_within']) && !((int) $clean['when_value'] > 0)                                                => 'give a number above 0',
                $clean['when_type'] === 'category' && !$clean['when_value']                                                                                       => 'choose a category',
                $clean['target_type'] !== 'same' && !$clean['target_value']                                                                                       => 'choose where it puts stock',
                $clean['target_type'] === 'zone' && !WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->where('uuid', $clean['target_value'])->exists()    => 'its zone is not in this warehouse',
                $clean['target_type'] === 'location' && !BinLocation::where('warehouse_uuid', $warehouse->uuid)->where('uuid', $clean['target_value'])->exists()  => 'its location is not in this warehouse',
                default                                                                                                                                           => null,
            };
            if ($why) {
                abort(response()->json(['errors' => ["Rule {$number}: {$why}."]], 422));
            }

            return $clean;
        }, array_values($rules), array_keys(array_values($rules)));
    }

    /** POST warehouses/{id}/rules/test { product, quantity, lot, expiry, rules? }: where it would go, and why. Nothing is written. */
    public function testRules(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $product   = Product::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $request->input('product'))->orWhere('public_id', $request->input('product')))->first();
        if (!$product) {
            return response()->error('Choose a product to test with.', 422);
        }
        $lot     = trim((string) $request->input('lot'));
        $expires = $request->input('expiry') ?: ($lot ? DB::table('pallet_inventories as i')->leftJoin('pallet_batches as b', 'b.uuid', '=', 'i.batch_uuid')->where('i.product_uuid', $product->uuid)->where(fn ($where) => $where->where('i.lot_number', $lot)->orWhere('b.batch_number', $lot))->min('i.expiry_date_at') : null);
        $rules   = $request->has('rules') ? $this->readRules($warehouse, (array) $request->input('rules')) : null;

        return response()->json(PutAway::suggest($warehouse, $product, max(1, (int) $request->input('quantity', 1)), $expires ? Carbon::parse($expires) : null, $rules) + ['product' => ['name' => $product->name, 'sku' => $product->sku], 'expires' => $expires]);
    }

    /* ── Labels ───────────────────────────────────────────────────────── */

    /** GET warehouses/{id}/labels */
    public function labels(string $id)
    {
        $warehouse = Warehouses::find($id);

        return response()->json([
            'settings' => Warehouses::settings($warehouse, 'labels'),
            'docks'    => WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->orderBy('dock_number')->get()->map(fn ($dock) => $this->dock($dock)),
            'pallets'  => DB::table('pallet_stock_transactions as t')->join('pallet_inventories as i', 'i.uuid', '=', 't.inventory_uuid')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->where('i.warehouse_uuid', $warehouse->uuid)->where('t.transaction_type', 'received')->where('t.quantity', '>', 0)->whereNull('t.deleted_at')->orderByDesc('t.id')->limit(20)
                ->get(['t.public_id as id', 't.quantity', 't.created_at as at', 't.meta', 'p.name', 'p.sku', 'i.lot_number as lot'])->map(fn ($row) => ['reference' => data_get(json_decode($row->meta ?? 'null', true), 'reference_number')] + Arr::except((array) $row, 'meta')),
            'jobs'     => PrintJob::where('warehouse_uuid', $warehouse->uuid)->latest('id')->limit(10)->get()->map(fn ($job) => ['uuid' => $job->uuid, 'kind' => $job->kind, 'title' => $job->title, 'labels' => $job->labels, 'status' => $job->status, 'request' => $job->request, 'at' => $job->created_at]),
        ]);
    }

    /** GET warehouses/{id}/qr?ids[]&origin: the QR code of each location, as rows of 0 and 1. It opens the location in the console. */
    public function qr(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $origin    = rtrim((string) $request->input('origin'), '/');
        if (!preg_match('#^https?://[^/\s]+$#', $origin)) {
            return response()->error('The address of the console is missing.', 422);
        }
        $codes = BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereIn('uuid', array_slice((array) $request->input('ids', []), 0, 100))->get()->mapWithKeys(function ($location) use ($warehouse, $origin) {
            $code = new QRcode("{$origin}/pallet/facilities/warehouses/{$warehouse->public_id}?tab=structure&find=" . rawurlencode($location->bin_number), 'M');

            return [$location->uuid => array_map(fn ($row) => implode('', $row), $code->getBarcodeArray()['bcode'])];
        });

        return response()->json(['codes' => $codes]);
    }

    /** POST warehouses/{id}/print-jobs { kind, title, labels, status, locations: [uuid], request } */
    public function printed(Request $request, string $id)
    {
        $warehouse = Warehouses::find($id);
        $kinds     = ['locations', 'zones', 'docks', 'pallets'];
        $count     = (int) $request->input('labels');
        if (!in_array($request->input('kind'), $kinds) || $count < 1) {
            return response()->error('There is nothing to print.', 422);
        }
        $job = PrintJob::create(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'warehouse_uuid' => $warehouse->uuid, 'kind' => $request->input('kind'), 'title' => mb_substr((string) $request->input('title'), 0, 190), 'labels' => $count, 'status' => $request->input('status') === 'cancelled' ? 'cancelled' : 'printed', 'request' => $request->input('request')]);
        $ids = (array) $request->input('locations', []);
        if ($ids && $job->status === 'printed') {
            LocationChanges::printed($ids, ['template' => $request->input('request.template'), 'copies' => $request->input('request.copies')]);
        }

        return response()->json(['uuid' => $job->uuid]);
    }

    /** PATCH warehouses/{id}/print-jobs/{job} { status }: somebody says whether the paper came out. */
    public function printJob(Request $request, string $id, string $job)
    {
        $warehouse = Warehouses::find($id);
        $record    = PrintJob::where('warehouse_uuid', $warehouse->uuid)->where('uuid', $job)->firstOrFail();
        $record->update(['status' => in_array($request->input('status'), ['printed', 'failed', 'cancelled']) ? $request->input('status') : $record->status]);

        return response()->json(['status' => $record->status]);
    }

    /* ── The company's own fields ─────────────────────────────────────── */

    /** POST warehouses/fields { label, type, options, required } */
    public function addField(Request $request)
    {
        try {
            WarehouseFields::add((string) $request->input('label'), (string) $request->input('type', 'text'), (array) $request->input('options', []), $request->boolean('required'));
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return response()->json(['fields' => WarehouseFields::rows()]);
    }

    /** DELETE warehouses/fields/{field}: the field leaves every warehouse, with its values. */
    public function removeField(string $field)
    {
        $record = WarehouseFields::all()->firstWhere('uuid', $field);
        if (!$record) {
            return response()->error('That field no longer exists.', 404);
        }
        DB::transaction(function () use ($record) {
            DB::table('custom_field_values')->where('custom_field_uuid', $record->uuid)->delete();
            $record->delete();
        });

        return response()->json(['fields' => WarehouseFields::rows()]);
    }

    /* ── Locations, many at once ──────────────────────────────────────── */

    /** POST warehouses/{id}/locations/{change} { ids, capacity?, reason?, dry_run? }: capacity, unblock, retire or restore. */
    public function locations(Request $request, string $id, string $change)
    {
        $warehouse = $this->open($id, 'structure');
        $ids       = BinLocation::where('warehouse_uuid', $warehouse->uuid)->whereIn('uuid', (array) $request->input('ids', []))->pluck('uuid')->all();
        if (!$ids) {
            return response()->error('Choose at least one location.', 422);
        }
        if ($change === 'retire' && ($refusal = Warehouses::approvalRefusal($warehouse, 'retire', 1))) {
            return response()->error($refusal, 403);
        }
        $dryRun = $request->boolean('dry_run');

        try {
            return response()->json(match ($change) {
                'capacity' => LocationChanges::capacity(array_map(fn ($uuid) => ['id' => $uuid, 'capacity' => $request->input('capacity')], $ids)),
                'unblock'  => LocationChanges::unblock($ids, $request->boolean('count_first'), $dryRun),
                'restore'  => LocationChanges::restore($ids),
                'retire'   => LocationChanges::retire($ids, $request->only(['reason', 'keep_code']), $dryRun),
            });
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
    }
}
