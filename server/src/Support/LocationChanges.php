<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseRule;
use Fleetbase\Pallet\Models\WarehouseZone;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything that changes locations: creating them in bulk, editing, capacity, blocking,
 * retiring and restoring. Each change is one change set that can be undone, and one audit
 * entry per location. A dry run and the real run go through the same plan.
 */
class LocationChanges
{
    public const MOST = 2000;
    /** What a person may set on a location, and how each is read. */
    private const FIELDS = [
        'zone_uuid'        => 'zone',
        'aisle_code'       => 'code',
        'rack_code'        => 'code',
        'level_code'       => 'code',
        'bin_code'         => 'code',
        'bin_number'       => 'text',
        'barcode'          => 'text',
        'type'             => 'text',
        'status'           => 'text',
        'capacity'         => 'number',
        'max_weight'       => 'number',
        'dimensions'       => 'size',
        'is_pickable'      => 'flag',
        'is_replenishable' => 'flag',
        'allow_mixed'      => 'flag',
        'priority'         => 'number',
        'topup_min'        => 'number',
        'topup_max'        => 'number',
    ];
    private const BLOCK  = ['blocked_at', 'blocked_until', 'blocked_by_uuid', 'blocked_reason', 'blocked_note', 'stops_putaway', 'stops_picking', 'stops_counting', 'status', 'meta'];
    private const RETIRE = ['retired_at', 'retired_by_uuid', 'retired_reason', 'keeps_code'];

    /** @return Collection<int, BinLocation> */
    public static function pick(array $ids, bool $lock = false): Collection
    {
        $found = BinLocation::where('company_uuid', session('company'))->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))
            ->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('bin_number')->get();
        if ($found->isEmpty()) {
            throw new \RuntimeException('Choose at least one location.');
        }

        return $found;
    }

    /* ── Create in bulk ─────────────────────────────────────────────────── */

    public static function bulk(array $input, bool $dryRun): array
    {
        $warehouse = self::warehouse(data_get($input, 'warehouse'));
        $zone      = data_get($input, 'zone') ? self::zone(data_get($input, 'zone'), $warehouse->uuid) : null;
        $pattern   = trim((string) data_get($input, 'pattern', '{aisle}-{rack}-{shelf}'));
        $ranges    = [];
        foreach (['aisle' => 'aisles', 'rack' => 'racks', 'shelf' => 'shelves', 'bin' => 'bins'] as $token => $field) {
            $used           = str_contains($pattern, '{' . $token . '}');
            $values         = BinLocation::expandRange((string) data_get($input, $field, ''));
            $ranges[$token] = $values ?: [null];
            if ($used && !$values) {
                throw new \RuntimeException("The pattern uses the {$token}, so give at least one.");
            }
            if (!$used && count($values) > 1) {
                throw new \RuntimeException("There are several values for the {$token}, so the pattern needs {{$token}} in it or their codes would be the same.");
            }
        }
        $total = array_product(array_map('count', $ranges));
        if (!str_contains($pattern, '{')) {
            throw new \RuntimeException('The pattern needs at least one of aisle, rack, shelf or bin.');
        }
        if ($total > self::MOST) {
            throw new \RuntimeException(number_format($total) . ' locations is more than one run creates (' . number_format(self::MOST) . ').');
        }

        return DB::transaction(function () use ($input, $warehouse, $zone, $pattern, $ranges, $dryRun) {
            $rows = self::bulkPlan($input, $warehouse, $zone, $pattern, $ranges);
            $left = self::emptied($rows, $zone);
            $told = [
                'summary'    => collect($rows)->countBy('state')->all() + ['new' => 0, 'move' => 0, 'skip' => 0, 'same' => 0, 'clash' => 0],
                'locations'  => array_map(fn ($row) => Arr::except($row, ['location']), $rows),
                'empties'    => $left,
                'warehouse'  => ['id' => $warehouse->public_id, 'name' => $warehouse->name],
                'zone'       => $zone ? ['uuid' => $zone->uuid, 'id' => $zone->public_id, 'name' => $zone->name, 'code' => $zone->code] : null,
            ];
            if ($dryRun) {
                return $told + ['dry_run' => true];
            }
            if ($told['summary']['clash'] > 0) {
                throw new \RuntimeException($told['summary']['clash'] . ' of these cannot be created. Change the pattern or the ranges.');
            }
            if ($told['summary']['new'] + $told['summary']['move'] === 0) {
                throw new \RuntimeException('All of these exist already. There is nothing to create.');
            }

            return $told + self::bulkWrite($input, $warehouse, $zone, $rows);
        });
    }

    private static function bulkPlan(array $input, Warehouse $warehouse, ?WarehouseZone $zone, string $pattern, array $ranges): array
    {
        $skip     = (array) data_get($input, 'skip', []);
        $barcode  = data_get($input, 'barcode', '{code}');
        $existing = BinLocation::where('warehouse_uuid', $warehouse->uuid)->get()->sortBy(fn ($location) => $location->retired_at ? 1 : 0)
            ->groupBy(fn ($location) => strtoupper((string) $location->bin_number))->map->first();
        $taken = BinLocation::where('company_uuid', session('company'))->whereNotNull('barcode')->where(fn ($query) => $query->whereNull('retired_at')->orWhere('keeps_code', true))->pluck('bin_number', 'barcode')->mapWithKeys(fn ($name, $code) => [strtoupper((string) $code) => $name]);
        $rows  = [];
        $made  = [];

        foreach ($ranges['aisle'] as $aisle) {
            foreach ($ranges['rack'] as $rack) {
                foreach ($ranges['shelf'] as $at => $shelf) {
                    foreach ($ranges['bin'] as $bin) {
                        $tokens = ['{aisle}' => $aisle, '{rack}' => $rack, '{shelf}' => $shelf, '{level}' => $shelf, '{bin}' => $bin];
                        $name   = strtr($pattern, $tokens);
                        $found  = $existing[strtoupper($name)] ?? null;
                        $code   = $barcode ? strtr($barcode, $tokens + ['{code}' => $name]) : null;
                        $row    = ['name' => $name, 'aisle' => $aisle, 'rack' => $rack, 'shelf' => $shelf, 'bin' => $bin, 'shelf_at' => $at + 1, 'barcode' => $code, 'state' => 'new', 'note' => null, 'location' => null];
                        if (isset($made[strtoupper($name)])) {
                            $row['state'] = 'clash';
                            $row['note']  = 'the pattern makes this code twice';
                        } elseif ($found && $found->retired_at) {
                            $row['state'] = $found->keeps_code ? 'clash' : 'new';
                            $row['note']  = $found->keeps_code ? 'a retired location keeps this code' : null;
                        } elseif ($found) {
                            $row['location'] = $found;
                            $row += ['uuid' => $found->uuid, 'zone' => $found->zone?->code ?: $found->zone?->name, 'zone_uuid' => $found->zone_uuid, 'type' => $found->type, 'capacity' => (float) $found->capacity, 'on_hand' => Locations::load($found->uuid)];
                            $row['state'] = !$zone || $found->zone_uuid === $zone->uuid ? 'same' : (in_array($found->uuid, $skip) || in_array($name, $skip) ? 'skip' : 'move');
                            // moving in takes the type along, and the capacity unless it holds more than that
                            $row['becomes'] = array_filter(['type' => data_get($input, 'defaults.type'), 'capacity' => (float) data_get($input, 'defaults.capacity') >= $row['on_hand'] ? (float) data_get($input, 'defaults.capacity') : null]);
                        } elseif ($code && $taken->has(strtoupper($code))) {
                            $row['state'] = 'clash';
                            $row['note']  = 'its barcode is on ' . $taken[strtoupper($code)];
                        }
                        $made[strtoupper($name)] = true;
                        $rows[]                  = $row;
                    }
                }
            }
        }

        return $rows;
    }

    /** Zones that are left with no locations once these move out of them. */
    private static function emptied(array $rows, ?WarehouseZone $zone): array
    {
        return collect($rows)->filter(fn ($row) => $row['state'] === 'move' && $row['zone_uuid'])->groupBy('zone_uuid')->map(function ($moving, $uuid) {
            $left = BinLocation::where('zone_uuid', $uuid)->whereNull('retired_at')->count() - $moving->count();

            return $left > 0 ? null : ['zone' => $moving->first()['zone'], 'locations' => $moving->pluck('name')->all(), 'uuids' => $moving->pluck('uuid')->all()];
        })->filter()->values()->all();
    }

    private static function bulkWrite(array $input, Warehouse $warehouse, ?WarehouseZone $zone, array $rows): array
    {
        $values  = self::clean(Arr::only((array) data_get($input, 'defaults', []), ['type', 'status', 'capacity', 'max_weight', 'dimensions', 'is_pickable', 'is_replenishable', 'allow_mixed', 'priority', 'topup_min', 'topup_max']), null);
        $byShelf = data_get($input, 'priority_by') === 'shelf';
        $written = [];

        foreach ($rows as $row) {
            if ($row['state'] === 'move') {
                $location = $row['location'];
                $becomes  = ['zone_uuid' => $zone->uuid, 'aisle_code' => $row['aisle'], 'rack_code' => $row['rack'], 'level_code' => $row['shelf'], 'bin_code' => $row['bin']] + $row['becomes'];
                $before   = $location->only(array_keys($becomes));
                $location->forceFill($becomes)->save();
                self::stockFollows($location);
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => $location->only(array_keys($before))];
            } elseif ($row['state'] === 'new') {
                $location = BinLocation::create($values + [
                    'company_uuid'   => session('company'),
                    'warehouse_uuid' => $warehouse->uuid,
                    'zone_uuid'      => $zone?->uuid,
                    'bin_number'     => $row['name'],
                    'aisle_code'     => $row['aisle'],
                    'rack_code'      => $row['rack'],
                    'level_code'     => $row['shelf'],
                    'bin_code'       => $row['bin'],
                    'barcode'        => $row['barcode'],
                    'type'           => 'storage',
                    'status'         => 'active',
                    'capacity'       => 0,
                    'priority'       => $byShelf ? $row['shelf_at'] : 5,
                ]);
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'created', 'before' => null, 'after' => null];
            }
        }

        $made  = collect($written)->where('outcome', 'created');
        $moved = collect($written)->where('outcome', 'changed');
        $where = $zone ? ($zone->code ?: $zone->name) : $warehouse->name;
        $set   = self::keep('location_bulk', trim(($made->count() ? "Created {$made->count()} locations" : '') . ($moved->count() ? ($made->count() ? ', moved ' : 'Moved ') . "{$moved->count()} into {$where}" : '')), $written, ['warehouse' => $warehouse->public_id, 'zone' => $zone?->public_id]);
        ($zone ?? $warehouse)->logAuditEvent(AuditEventType::LOCATION, 'Locations Created', 'created', null, [
            'warehouse_uuid' => $warehouse->uuid, 'name' => $where, 'created' => $made->count(), 'moved' => $moved->count(), 'first' => data_get($written, '0.name'), 'last' => data_get(end($written), 'name'), 'change_set' => $set->uuid,
        ]);

        return ['dry_run' => false, 'created' => $made->count(), 'moved' => $moved->count(), 'ids' => array_column($written, 'id'), 'change_set' => self::told($set)];
    }

    /* ── One location ───────────────────────────────────────────────────── */

    /** Create a location, or change the fields that were sent of one that exists. */
    public static function save(array $input): array
    {
        return DB::transaction(function () use ($input) {
            $location = data_get($input, 'id') ? self::pick([data_get($input, 'id')], true)->first() : null;
            $isNew    = !$location;
            if ($location?->retired_at) {
                throw new \RuntimeException("{$location->bin_number} is retired. Restore it before changing it.");
            }
            $warehouse = $location?->warehouse ?? self::warehouse(data_get($input, 'warehouse'));
            $values    = self::clean(Arr::only($input, array_keys(self::FIELDS)), $warehouse->uuid);
            $name      = $values['bin_number'] ?? $location?->bin_number;
            if (!$name) {
                throw new \RuntimeException('Give the location a code.');
            }
            self::free($name, $values['barcode'] ?? null, $warehouse->uuid, $location?->uuid);
            if ($location) {
                self::fits($location, $values);
                self::typeSuits($location, $values);
            } else {
                $location = new BinLocation(['company_uuid' => session('company'), 'warehouse_uuid' => $warehouse->uuid, 'type' => 'storage', 'status' => 'active', 'capacity' => 0]);
                $values += ['barcode' => $name];
            }

            $before = $location->only(array_keys($values));
            $location->fill($values)->save();
            if (!$isNew && array_key_exists('zone_uuid', $values) && $values['zone_uuid'] !== $before['zone_uuid']) {
                self::stockFollows($location);
            }
            $changed = collect($values)->keys()->filter(fn ($key) => $isNew || json_encode(ChangeSet::plain($before[$key])) !== json_encode(ChangeSet::plain($location->$key)))->values()->all();
            $set     = null;
            if ($changed) {
                $set = self::keep('location_edit', $isNew ? "Created {$name}" : "Changed {$name}", [['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $name, 'outcome' => $isNew ? 'created' : 'changed', 'before' => $isNew ? null : Arr::only($before, $changed), 'after' => $isNew ? null : $location->only($changed)]]);
                self::log($location, $isNew ? 'Location Created' : 'Location Updated', $isNew ? 'created' : 'updated', null, $isNew ? [] : Arr::only($before, $changed), $isNew ? [] : $location->only($changed));
            }

            return ['id' => $location->public_id, 'uuid' => $location->uuid, 'name' => $name, 'changed' => $changed, 'change_set' => $set ? self::told($set) : null];
        });
    }

    /* ── Capacity ───────────────────────────────────────────────────────── */

    /** @param array $rows `{ id, capacity?, max_weight?, dimensions?, topup_max?, topup_min? }` each */
    public static function capacity(array $rows): array
    {
        return DB::transaction(function () use ($rows) {
            $input   = collect($rows)->keyBy('id');
            $written = [];
            foreach (self::pick($input->keys()->all(), true) as $location) {
                $values = self::clean(Arr::only((array) ($input[$location->public_id] ?? $input[$location->uuid]), ['capacity', 'max_weight', 'dimensions', 'topup_min', 'topup_max']), $location->warehouse_uuid);
                self::fits($location, $values);
                $before = $location->only(array_keys($values));
                $location->fill($values)->save();
                $changed = array_values(array_filter(array_keys($values), fn ($key) => json_encode(ChangeSet::plain($before[$key])) !== json_encode(ChangeSet::plain($location->$key))));
                if ($changed) {
                    self::log($location, 'Capacity Changed', 'capacity', null, Arr::only($before, $changed), $location->only($changed));
                    $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => Arr::only($before, $changed), 'after' => $location->only($changed)];
                }
            }
            if (!$written) {
                throw new \RuntimeException('Nothing changed.');
            }

            return ['changed' => count($written), 'rows' => $written, 'change_set' => self::told(self::keep('location_capacity', 'Changed capacity on ' . count($written) . ' locations', $written))];
        });
    }

    /** Give locations without a barcode their code as one, or the barcode sent for each. */
    public static function barcodes(array $codes): array
    {
        return DB::transaction(function () use ($codes) {
            $written = [];
            foreach (self::pick(array_keys($codes), true) as $location) {
                $code = trim((string) ($codes[$location->public_id] ?? $codes[$location->uuid] ?? '')) ?: $location->bin_number;
                self::free($location->bin_number, $code, $location->warehouse_uuid, $location->uuid);
                $before = $location->only(['barcode']);
                $location->forceFill(['barcode' => $code])->save();
                self::log($location, 'Barcode Set', 'barcode', null, $before, ['barcode' => $code]);
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => ['barcode' => $code]];
            }

            return ['changed' => count($written), 'change_set' => self::told(self::keep('location_barcode', 'Set barcodes on ' . count($written) . ' locations', $written))];
        });
    }

    public static function printed(array $ids, array $about = []): array
    {
        $locations = self::pick($ids);
        BinLocation::whereIn('uuid', $locations->pluck('uuid'))->update(['last_printed_at' => now()]);
        foreach ($locations as $location) {
            self::log($location, 'Label Printed', 'label', null, [], [], Arr::only($about, ['template', 'copies']));
        }

        return ['printed' => $locations->count(), 'at' => now()->toIso8601String()];
    }

    /* ── Block and unblock ──────────────────────────────────────────────── */

    public static function block(array $ids, array $input, bool $dryRun): array
    {
        $reason = trim((string) data_get($input, 'reason'));
        $stops  = array_values(array_intersect(Locations::STOPS, (array) data_get($input, 'stops', [])));
        $until  = data_get($input, 'until') ? Carbon::parse(data_get($input, 'until')) : null;

        return DB::transaction(function () use ($ids, $input, $reason, $stops, $until, $dryRun) {
            $locations = self::pick($ids, true);
            foreach ($locations as $location) {
                if ($location->retired_at) {
                    throw new \RuntimeException("{$location->bin_number} is retired, so there is nothing to block.");
                }
            }
            $effects = self::blockEffects($locations, $stops);
            if ($dryRun) {
                return ['dry_run' => true, 'effects' => Arr::except($effects, ['moves', 'drop'])];
            }
            if (!$reason) {
                throw new \RuntimeException('Choose why it is blocked.');
            }
            if (!$stops) {
                throw new \RuntimeException('Choose at least one thing to stop: put-away, picking or counting.');
            }
            if ($until && $until->isPast()) {
                throw new \RuntimeException('The end of the block has passed already. Choose a later time, or leave it open.');
            }

            $written = [];
            foreach ($locations as $location) {
                $before = $location->only(self::BLOCK);
                self::put($location, $reason, $stops, $until, data_get($input, 'note'));
                self::log($location, 'Location Blocked', 'blocked', $reason, [], ['stops' => $stops, 'until' => $until?->toIso8601String()], ['note' => data_get($input, 'note')]);
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => $location->only(self::BLOCK)];
            }
            foreach ($effects['moves'] as $move) {
                self::rehold($move);
            }
            foreach ($effects['drop'] as $item) {
                $item->delete();
            }
            $label = $locations->count() === 1 ? "Blocked {$locations->first()->bin_number}" : "Blocked {$locations->count()} locations";

            return ['dry_run' => false, 'effects' => Arr::except($effects, ['moves', 'drop']), 'change_set' => self::told(self::keep('location_block', $label, $written, ['reason' => $reason]))];
        });
    }

    private static function put(BinLocation $location, string $reason, array $stops, ?Carbon $until, ?string $note): void
    {
        $location->forceFill([
            'blocked_at'      => now(),
            'blocked_until'   => $until,
            'blocked_by_uuid' => session('user'),
            'blocked_reason'  => $reason,
            'blocked_note'    => $note ?: null,
            'stops_putaway'   => in_array('putaway', $stops),
            'stops_picking'   => in_array('picking', $stops),
            'stops_counting'  => in_array('counting', $stops),
        ])->save();
    }

    /** What points at these locations, and where each hold and pick line goes when picking stops. */
    private static function blockEffects(Collection $locations, array $stops): array
    {
        $uuids = $locations->pluck('uuid')->all();
        $rows  = Inventory::whereIn('bin_location_uuid', $uuids)->where('quantity', '>', 0)->lockForUpdate()->get()->keyBy('uuid');
        $moves = $holds = $picks = $drop = [];

        if (in_array('picking', $stops)) {
            $spare = [];
            $open  = InventoryReservation::whereIn('inventory_uuid', $rows->keys())->where('status', 'active')->orderBy('reserved_at')->get();
            foreach ($open as $hold) {
                $from = $rows[$hold->inventory_uuid];
                $need = (int) $hold->quantity;
                $to   = [];
                foreach (self::elsewhere($from, $uuids) as $row) {
                    $spare[$row->uuid] ??= (int) $row->available_quantity;
                    $take = min($need, $spare[$row->uuid]);
                    if ($take > 0) {
                        $spare[$row->uuid] -= $take;
                        $need -= $take;
                        $to[]    = ['location' => $row->binLocation?->bin_number, 'lot' => $row->batch?->batch_number ?? $row->lot_number, 'quantity' => $take];
                        $moves[] = ['hold' => $hold->uuid, 'from' => $from->uuid, 'to' => $row->uuid, 'quantity' => $take];
                    }
                }
                $holds[] = ['order' => $hold->salesOrder?->order_number, 'product' => $hold->product?->name, 'from' => $from->binLocation?->bin_number, 'quantity' => (int) $hold->quantity, 'to' => $to, 'stays' => $need];
            }
            foreach (PickListItem::with('pickList.assignedTo', 'pickList.salesOrder', 'product')->whereIn('inventory_uuid', $rows->keys())->where('status', 'pending')->whereHas('pickList', fn ($query) => $query->whereIn('status', Warehouses::OPEN_PICKING))->get() as $item) {
                $hold    = collect($moves)->first(fn ($move) => $move['from'] === $item->inventory_uuid);
                $picks[] = LocationViews::pickLine($item) + ['from' => $rows[$item->inventory_uuid]->binLocation?->bin_number, 'moves' => (bool) $hold];
            }
        }

        $counting = CycleCountItem::with('cycleCount')->whereIn('bin_location_uuid', $uuids)->where('status', 'pending')->whereHas('cycleCount', fn ($query) => $query->whereIn('status', Warehouses::OPEN_COUNTS))->get();
        if (in_array('counting', $stops)) {
            $drop = $counting->all();
        }

        return [
            'stock'    => ['units' => $rows->sum('quantity'), 'reserved' => $rows->sum('reserved_quantity'), 'skus' => $rows->pluck('product_uuid')->unique()->count()],
            'holds'    => $holds,
            'picks'    => $picks,
            'rules'    => in_array('putaway', $stops) ? self::rulesTo($locations) : [],
            'counts'   => $counting->groupBy('cycle_count_uuid')->map(fn ($items) => ['id' => $items->first()->cycleCount->public_id, 'number' => $items->first()->cycleCount->count_number, 'lines' => $items->count(), 'skipped' => in_array('counting', $stops)])->values()->all(),
            'moves'    => $moves,
            'drop'     => $drop,
        ];
    }

    /** Stock of the same product that may be picked instead, first to expire first. */
    private static function elsewhere(Inventory $from, array $except): Collection
    {
        $query = Inventory::where('company_uuid', $from->company_uuid)->where('warehouse_uuid', $from->warehouse_uuid)->where('product_uuid', $from->product_uuid)->where('variant_uuid', $from->variant_uuid)
            ->whereIn('status', ['active', 'available'])->where('available_quantity', '>', 0)
            ->where(fn ($where) => $where->whereNull('bin_location_uuid')->orWhereNotIn('bin_location_uuid', $except))
            ->orderByRaw('expiry_date_at is null, expiry_date_at asc')->orderBy('received_at')->lockForUpdate();

        return Locations::allowing($query, 'picking')->get();
    }

    /** Hold the same units on another stock row, and send the pick lines that were for them along. */
    private static function rehold(array $move): void
    {
        $hold = InventoryReservation::where('uuid', $move['hold'])->lockForUpdate()->first();
        $from = Inventory::where('uuid', $move['from'])->lockForUpdate()->first();
        $to   = Inventory::where('uuid', $move['to'])->lockForUpdate()->first();
        $from->releaseReservation($move['quantity']);
        if (!$to->reserve($move['quantity'])) {
            throw new \RuntimeException('The stock the reservations would move to was taken just now. Try again.');
        }
        if ($move['quantity'] === (int) $hold->quantity) {
            $hold->forceFill(['inventory_uuid' => $to->uuid])->save();
        } else {
            $rest = $hold->replicate(['id', 'uuid', 'public_id', 'number']);
            $rest->forceFill(['inventory_uuid' => $to->uuid, 'quantity' => $move['quantity']])->save();
            $hold->forceFill(['quantity' => (int) $hold->quantity - $move['quantity']])->save();
        }

        $left  = $move['quantity'];
        $items = PickListItem::where('inventory_uuid', $from->uuid)->where('status', 'pending')->whereHas('pickList', fn ($query) => $query->whereIn('status', Warehouses::OPEN_PICKING)
            ->when($hold->sales_order_uuid, fn ($orders, $order) => $orders->where(fn ($where) => $where->where('sales_order_uuid', $order)->orWhereNull('sales_order_uuid'))))->get();
        foreach ($items as $item) {
            $take = min($left, (int) $item->quantity_requested);
            if ($take <= 0) {
                break;
            }
            $left -= $take;
            $points = ['inventory_uuid' => $to->uuid, 'bin_location_uuid' => $to->bin_location_uuid, 'lot_number' => $to->batch?->batch_number ?? $to->lot_number];
            if ($take === (int) $item->quantity_requested) {
                $item->forceFill($points)->save();
            } else {
                $rest = $item->replicate(['id', 'uuid', 'public_id']);
                $rest->forceFill($points + ['quantity_requested' => $take])->save();
                $item->forceFill(['quantity_requested' => (int) $item->quantity_requested - $take])->save();
            }
        }
    }

    /** Put-away rules of the warehouse that send stock to one of these locations. */
    private static function rulesTo(Collection $locations): array
    {
        if (!Schema::hasTable('pallet_warehouse_rules')) {
            return [];
        }
        $names = $locations->flatMap(fn ($location) => [$location->uuid, $location->public_id, $location->bin_number])->all();
        $zones = $locations->flatMap(fn ($location) => [$location->zone_uuid, $location->zone?->public_id, $location->zone?->code])->filter()->all();

        return WarehouseRule::whereIn('warehouse_uuid', $locations->pluck('warehouse_uuid')->unique())->where('is_on', true)->whereIn('target_value', array_merge($names, $zones))->orderBy('position')->get()
            ->map(fn ($rule) => ['uuid' => $rule->uuid, 'position' => $rule->position, 'direct' => in_array($rule->target_value, $names)])->all();
    }

    public static function unblock(array $ids, bool $countFirst, bool $dryRun): array
    {
        return DB::transaction(function () use ($ids, $countFirst, $dryRun) {
            $locations = self::pick($ids, true)->filter(fn ($location) => $location->blocked_at || in_array($location->status, Locations::OUT_OF_USE))->values();
            if ($locations->isEmpty()) {
                throw new \RuntimeException('None of these are blocked.');
            }
            $rows    = Inventory::whereIn('bin_location_uuid', $locations->pluck('uuid'))->where('quantity', '>', 0)->get();
            $effects = ['units' => $rows->sum('quantity'), 'reserved' => $rows->sum('reserved_quantity'), 'free' => $rows->sum('available_quantity'), 'skus' => $rows->pluck('product_uuid')->unique()->count(), 'room' => $locations->sum(fn ($location) => max(0, (float) Locations::free($location))), 'rules' => self::rulesTo($locations)];
            if ($dryRun) {
                return ['dry_run' => true, 'effects' => $effects];
            }

            $counts  = $countFirst && $rows->isNotEmpty() ? self::countIn($locations, $rows) : collect();
            $written = [];
            foreach ($locations as $location) {
                $before = $location->only(self::BLOCK);
                $waits  = $counts->get($location->uuid);
                if ($waits) {
                    $location->meta = array_merge((array) $location->meta, ['waits_for_count' => $waits->uuid]);
                    self::put($location, 'Waiting for a count', ['picking'], null, $waits->count_number);
                } else {
                    self::open($location);
                }
                self::log($location, 'Location Unblocked', 'unblocked', null, [], [], ['count' => $waits?->count_number]);
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => $location->only(self::BLOCK)];
            }
            $label = $locations->count() === 1 ? "Unblocked {$locations->first()->bin_number}" : "Unblocked {$locations->count()} locations";

            return ['dry_run' => false, 'effects' => $effects, 'counts' => $counts->map(fn ($count) => ['id' => $count->public_id, 'number' => $count->count_number])->unique('id')->values()->all(), 'change_set' => self::told(self::keep('location_unblock', $label, $written))];
        });
    }

    private static function open(BinLocation $location): void
    {
        $location->forceFill(array_fill_keys(['blocked_at', 'blocked_until', 'blocked_by_uuid', 'blocked_reason', 'blocked_note'], null) + ['stops_putaway' => false, 'stops_picking' => false, 'stops_counting' => false, 'meta' => Arr::except((array) $location->meta, 'waits_for_count')]);
        if (in_array($location->status, Locations::OUT_OF_USE)) {
            $location->status = 'active';
        }
        $location->save();
    }

    /** One count per warehouse over the stock in these locations, by location. */
    private static function countIn(Collection $locations, Collection $rows): Collection
    {
        $made = collect();
        foreach ($locations->groupBy('warehouse_uuid') as $warehouse => $group) {
            $here = $rows->whereIn('bin_location_uuid', $group->pluck('uuid'));
            if ($here->isEmpty()) {
                continue;
            }
            $count = CycleCount::create(['company_uuid' => session('company'), 'warehouse_uuid' => $warehouse, 'type' => 'spot', 'status' => 'pending', 'scheduled_at' => now(), 'notes' => 'Count before picking resumes', 'meta' => ['blind' => true, 'source' => 'unblock']]);
            foreach ($here as $row) {
                CycleCountItem::create(['company_uuid' => session('company'), 'cycle_count_uuid' => $count->uuid, 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'bin_location_uuid' => $row->bin_location_uuid, 'expected_quantity' => (int) $row->quantity, 'counted_quantity' => 0, 'variance' => 0 - (int) $row->quantity, 'status' => 'pending', 'lot_number' => $row->lot_number]);
                $made[$row->bin_location_uuid] = $count;
            }
        }

        return $made;
    }

    /** Picking resumes in the locations that waited for this count. Called when it is approved. */
    public static function counted(CycleCount $count): void
    {
        $uuids = CycleCountItem::where('cycle_count_uuid', $count->uuid)->whereNotNull('bin_location_uuid')->pluck('bin_location_uuid');
        BinLocation::whereIn('uuid', $uuids)->whereNotNull('blocked_at')->get()->each(function ($location) use ($count) {
            if (data_get($location->meta, 'waits_for_count') === $count->uuid) {
                self::open($location);
                self::log($location, 'Location Unblocked', 'unblocked', null, [], [], ['count' => $count->count_number]);
            }
        });
    }

    /* ── Retire and restore ─────────────────────────────────────────────── */

    /** What must be dealt with before a location can be retired, each with its own fix. */
    public static function blockers(BinLocation $location): array
    {
        $rows = Inventory::with('product')->where('bin_location_uuid', $location->uuid)->where('quantity', '>', 0)->get();
        $uuid = Inventory::withTrashed()->where('bin_location_uuid', $location->uuid)->pluck('uuid');
        $list = [];
        if ($rows->isNotEmpty()) {
            $list[] = ['kind' => 'stock', 'units' => $rows->sum('quantity'), 'skus' => $rows->pluck('product_uuid')->unique()->count(), 'names' => $rows->pluck('product.name')->filter()->unique()->take(3)->values()->all()];
        }
        $holds = InventoryReservation::with('salesOrder')->whereIn('inventory_uuid', $uuid)->where('status', 'active')->get();
        if ($holds->isNotEmpty()) {
            $list[] = ['kind' => 'reservations', 'units' => $holds->sum('quantity'), 'orders' => $holds->pluck('salesOrder.order_number')->filter()->unique()->values()->all()];
        }
        $picks = PickListItem::with('pickList')->where('bin_location_uuid', $location->uuid)->where('status', 'pending')->whereHas('pickList', fn ($query) => $query->whereIn('status', Warehouses::OPEN_PICKING))->get();
        if ($picks->isNotEmpty()) {
            $list[] = ['kind' => 'picks', 'lines' => $picks->count(), 'lists' => $picks->map(fn ($item) => ['id' => $item->pickList->public_id, 'number' => $item->pickList->pick_list_number])->unique('id')->values()->all()];
        }
        foreach (array_filter(self::rulesTo(collect([$location])), fn ($rule) => $rule['direct']) as $rule) {
            $list[] = ['kind' => 'rule'] + $rule;
        }
        foreach (self::defaults($location) as $path) {
            $list[] = ['kind' => 'default', 'path' => $path];
        }
        $counts = CycleCountItem::with('cycleCount')->where('bin_location_uuid', $location->uuid)->where('status', 'pending')->whereHas('cycleCount', fn ($query) => $query->whereIn('status', Warehouses::OPEN_COUNTS))->get();
        foreach ($counts->groupBy('cycle_count_uuid') as $items) {
            $list[] = ['kind' => 'count', 'id' => $items->first()->cycleCount->public_id, 'number' => $items->first()->cycleCount->count_number, 'lines' => $items->count()];
        }

        return $list;
    }

    /** Where the warehouse's own settings name this location, as paths into them. */
    private static function defaults(BinLocation $location): array
    {
        return array_keys(array_filter(Arr::dot((array) $location->warehouse?->meta), fn ($value) => is_string($value) && ($value === $location->uuid || $value === $location->public_id)));
    }

    /** Stop the warehouse's settings and put-away rules sending stock here, or send it to another location. */
    public static function redirect(BinLocation $location, ?string $toId): array
    {
        return DB::transaction(function () use ($location, $toId) {
            $to = $toId ? Locations::find($toId, $location->warehouse_uuid) : null;
            if ($toId && (!$to || $to->uuid === $location->uuid)) {
                throw new \RuntimeException('Choose another location of the same warehouse.');
            }
            if ($to && ($closed = Locations::stop($to, 'putaway'))) {
                throw new \RuntimeException($closed);
            }
            $warehouse = $location->warehouse;
            $meta      = (array) $warehouse->meta;
            foreach (self::defaults($location) as $path) {
                data_set($meta, $path, $to ? (data_get($meta, $path) === $location->uuid ? $to->uuid : $to->public_id) : null);
            }
            $warehouse->forceFill(['meta' => $meta])->save();
            foreach (array_filter(self::rulesTo(collect([$location])), fn ($rule) => $rule['direct']) as $entry) {
                $rule = WarehouseRule::where('uuid', $entry['uuid'])->first();
                $to ? $rule->forceFill(['target_value' => $rule->target_value === $location->uuid ? $to->uuid : ($rule->target_value === $location->public_id ? $to->public_id : $to->bin_number)])->save() : $rule->forceFill(['is_on' => false])->save();
            }
            self::log($location, 'No Longer a Default', 'default', null, [], [], ['to' => $to?->bin_number]);

            return ['blockers' => self::blockers($location->fresh())];
        });
    }

    /** Take a location out of the counts that have not reached it yet. */
    public static function uncount(BinLocation $location): array
    {
        $items = CycleCountItem::with('cycleCount')->where('bin_location_uuid', $location->uuid)->where('status', 'pending')->whereHas('cycleCount', fn ($query) => $query->whereIn('status', Warehouses::OPEN_COUNTS))->get();
        if ($items->isNotEmpty()) {
            $items->each->delete();
            self::log($location, 'Removed From Count', 'count', null, [], [], ['counts' => $items->pluck('cycleCount.count_number')->unique()->values()->all()]);
        }

        return ['removed' => $items->count(), 'blockers' => self::blockers($location)];
    }

    public static function retire(array $ids, array $input, bool $dryRun): array
    {
        return DB::transaction(function () use ($ids, $input, $dryRun) {
            $locations = self::pick($ids, true)->filter(fn ($location) => !$location->retired_at)->values();
            if ($locations->isEmpty()) {
                throw new \RuntimeException('These are retired already.');
            }
            $told = $locations->map(function ($location) {
                $rows = Inventory::withTrashed()->where('bin_location_uuid', $location->uuid)->pluck('uuid');

                return ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'blockers' => self::blockers($location), 'history' => DB::table('pallet_stock_transactions')->where(fn ($query) => $query->where('bin_location_uuid', $location->uuid)->orWhere(fn ($old) => $old->whereNull('bin_location_uuid')->whereIn('inventory_uuid', $rows)))->count()];
            });
            if ($dryRun) {
                return ['dry_run' => true, 'locations' => $told->all()];
            }
            $held = $told->filter(fn ($row) => $row['blockers']);
            if ($held->isNotEmpty()) {
                throw new \RuntimeException($held->count() === 1 ? "{$held->first()['name']} cannot be retired yet: " . self::says($held->first()['blockers']) . '.' : "{$held->count()} of these are still in use: {$held->pluck('name')->take(5)->implode(', ')}.");
            }

            $written = $locations->map(fn ($location) => self::close($location, $input))->all();
            $label   = $locations->count() === 1 ? "Retired {$locations->first()->bin_number}" : "Retired {$locations->count()} locations";

            return ['dry_run' => false, 'retired' => count($written), 'locations' => $told->all(), 'change_set' => self::told(self::keep('location_retire', $label, $written, ['reason' => data_get($input, 'reason')]))];
        });
    }

    private static function close(BinLocation $location, array $input): array
    {
        $before = $location->only(self::RETIRE);
        $location->forceFill(['retired_at' => now(), 'retired_by_uuid' => session('user'), 'retired_reason' => data_get($input, 'reason') ?: null, 'keeps_code' => (bool) data_get($input, 'keep_code', true)])->save();
        self::log($location, 'Location Retired', 'retired', data_get($input, 'reason'), [], [], ['keeps_code' => $location->keeps_code]);

        return ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => $location->only(self::RETIRE)];
    }

    private static function says(array $blockers): string
    {
        $words = ['reservations' => 'it has reservations', 'picks' => 'it is on an open pick list', 'rule' => 'a put-away rule sends stock to it', 'default' => 'it is a default of the warehouse', 'count' => 'it is in an open count'];

        return collect($blockers)->map(fn ($entry) => $entry['kind'] === 'stock' ? "it holds {$entry['units']} units" : $words[$entry['kind']])->unique()->implode(', ');
    }

    /** Back in use, but blocked until someone has looked at it. */
    public static function restore(array $ids): array
    {
        return DB::transaction(function () use ($ids) {
            $written = [];
            foreach (self::pick($ids, true)->filter(fn ($location) => $location->retired_at) as $location) {
                self::free($location->bin_number, $location->barcode, $location->warehouse_uuid, $location->uuid);
                $before = $location->only([...self::RETIRE, ...self::BLOCK]);
                $location->forceFill(['retired_at' => null, 'retired_by_uuid' => null, 'retired_reason' => null, 'keeps_code' => true]);
                self::put($location, 'Restored, not checked yet', Locations::STOPS, null, null);
                self::log($location, 'Location Restored', 'restored');
                $written[] = ['uuid' => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'outcome' => 'changed', 'before' => $before, 'after' => $location->only(array_keys($before))];
            }
            if (!$written) {
                throw new \RuntimeException('None of these are retired.');
            }

            return ['restored' => count($written), 'change_set' => self::told(self::keep('location_restore', count($written) === 1 ? "Restored {$written[0]['name']}" : 'Restored ' . count($written) . ' locations', $written))];
        });
    }

    /* ── Moving what is in it ───────────────────────────────────────────── */

    /**
     * Move stock out of a location, then retire or block it if asked, as one thing that is
     * undone as one. A dry run also says what points at the stock and follows it.
     *
     * @param array{rows: array, finish?: ?array, reason?: ?string, note?: ?string, move_reservations?: bool, allow?: array} $input
     */
    public static function moveOut(BinLocation $location, array $input, bool $dryRun): array
    {
        return DB::transaction(function () use ($location, $input, $dryRun) {
            $rows   = (array) data_get($input, 'rows', []);
            $ids    = array_column($rows, 'inventory');
            $moving = Inventory::where('bin_location_uuid', $location->uuid)->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))->get();
            if ($moving->count() < count(array_unique($ids))) {
                throw new \RuntimeException("Some of that stock is no longer in {$location->bin_number}. Look again before moving.");
            }
            $follows = LocationViews::follows($moving);
            $result  = StockMoves::move($rows, ['reason' => data_get($input, 'reason'), 'note' => data_get($input, 'note'), 'move_reservations' => (bool) data_get($input, 'move_reservations', true), 'allow' => (array) data_get($input, 'allow', []), 'dry_run' => $dryRun]);
            $told    = ['follows' => $follows, 'warehouse_on_hand' => (int) Inventory::where('warehouse_uuid', $location->warehouse_uuid)->sum('quantity')];
            if ($dryRun) {
                return $result + $told;
            }
            $finish = (array) data_get($input, 'finish', []);
            if (data_get($finish, 'action')) {
                $done = self::finish(['location' => $location->uuid] + $finish);
                $set  = ChangeSet::where('company_uuid', session('company'))->where('public_id', data_get($result, 'change_set.id'))->first();
                $set?->forceFill(['meta' => array_merge((array) $set->meta, ['finished' => array_values(array_filter([$done]))])])->save();
            }

            return $result + $told + ['finished' => data_get($finish, 'action')];
        });
    }

    /* ── After a move ───────────────────────────────────────────────────── */

    /** Retire or block the location a move emptied, in the same transaction as the move. */
    public static function finish(array $finish): ?array
    {
        $location = self::pick([data_get($finish, 'location')], true)->first();
        if (data_get($finish, 'action') === 'block') {
            $before = $location->only(self::BLOCK);
            self::put($location, (string) (data_get($finish, 'reason') ?: 'Other'), array_values(array_intersect(Locations::STOPS, (array) data_get($finish, 'stops', Locations::STOPS))), data_get($finish, 'until') ? Carbon::parse(data_get($finish, 'until')) : null, data_get($finish, 'note'));
            self::log($location, 'Location Blocked', 'blocked', $location->blocked_reason);

            return ['uuid' => $location->uuid, 'before' => $before];
        }
        if (data_get($finish, 'action') === 'retire') {
            self::uncount($location);
            if ($blockers = self::blockers($location)) {
                throw new \RuntimeException("{$location->bin_number} cannot be retired: " . self::says($blockers) . '.');
            }

            return Arr::only(self::close($location, $finish), ['uuid', 'before']);
        }

        return null;
    }

    public static function unfinish(array $done): void
    {
        BinLocation::where('company_uuid', session('company'))->where('uuid', data_get($done, 'uuid'))->first()?->forceFill((array) data_get($done, 'before', []))->save();
    }

    /** @return array{undone: int, kept: array<int, array{name: string, reason: string}>} */
    public static function undo(ChangeSet $set): array
    {
        return DB::transaction(function () use ($set) {
            $undone = 0;
            $kept   = [];
            foreach ((array) $set->rows as $row) {
                $location = BinLocation::where('company_uuid', $set->company_uuid)->where('uuid', data_get($row, 'uuid'))->lockForUpdate()->first();
                if (!$location) {
                    continue;
                }
                if (data_get($row, 'outcome') === 'created') {
                    if (Inventory::withTrashed()->where('bin_location_uuid', $location->uuid)->exists()) {
                        $kept[] = ['name' => $location->bin_number, 'reason' => 'it has had stock since'];
                        continue;
                    }
                    self::log($location, 'Creation Undone', 'undone');
                    $location->delete();
                    $undone++;
                    continue;
                }
                $after   = (array) data_get($row, 'after', []);
                $compare = Arr::except($after, ['meta', 'blocked_at', 'blocked_until', 'retired_at']);
                if (collect($compare)->contains(fn ($value, $key) => json_encode(ChangeSet::plain($value)) !== json_encode(ChangeSet::plain($location->$key)))) {
                    $kept[] = ['name' => $location->bin_number, 'reason' => 'it was changed since'];
                    continue;
                }
                $before = (array) data_get($row, 'before', []);
                if (isset($before['capacity']) && (float) $before['capacity'] > 0 && Locations::load($location->uuid) > (float) $before['capacity'] && (float) $before['capacity'] < (float) $location->capacity) {
                    $kept[] = ['name' => $location->bin_number, 'reason' => 'it holds more than that now'];
                    continue;
                }
                $location->forceFill($before)->save();
                if (array_key_exists('zone_uuid', $before)) {
                    self::stockFollows($location);
                }
                self::log($location, 'Change Undone', 'undone', null, $compare, Arr::only($before, array_keys($compare)));
                $undone++;
            }
            $set->forceFill(['status' => 'undone', 'undone_at' => now()])->save();

            return ['undone' => $undone, 'kept' => $kept];
        });
    }

    /* ── Zones ──────────────────────────────────────────────────────────── */

    public static function saveZone(array $input): array
    {
        return DB::transaction(function () use ($input) {
            $zone      = data_get($input, 'id') ? self::zone(data_get($input, 'id')) : null;
            $isNew     = !$zone;
            $warehouse = $zone?->warehouse ?? self::warehouse(data_get($input, 'warehouse'));
            $values    = Arr::only($input, ['name', 'code', 'type', 'status', 'temperature_controlled', 'temperature_range', 'capacity']);
            foreach (['name', 'code'] as $field) {
                if (array_key_exists($field, $values)) {
                    $values[$field] = trim((string) $values[$field]) ?: null;
                }
            }
            if (!($values['name'] ?? $zone?->name)) {
                throw new \RuntimeException('Give the zone a name.');
            }
            $code = $values['code'] ?? null;
            if ($code && WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->where('code', $code)->when($zone, fn ($query) => $query->where('uuid', '!=', $zone->uuid))->exists()) {
                throw new \RuntimeException("Another zone in {$warehouse->name} has the code {$code}.");
            }
            $range = array_filter((array) data_get($values, 'temperature_range'), fn ($value) => $value !== null && $value !== '');
            if (data_get($values, 'temperature_controlled') && isset($range['min'], $range['max']) && (float) $range['min'] >= (float) $range['max']) {
                throw new \RuntimeException('The lowest temperature has to be below the highest.');
            }
            if (array_key_exists('temperature_range', $values)) {
                $values['temperature_range'] = $range ? array_map('floatval', $range) : null;
            }
            $zone ??= new WarehouseZone(['company_uuid' => session('company'), 'warehouse_uuid' => $warehouse->uuid, 'type' => 'storage', 'status' => 'active']);
            $before = $zone->only(array_keys($values));
            $zone->fill($values)->save();
            $zone->logAuditEvent(AuditEventType::LOCATION, $isNew ? 'Zone Created' : 'Zone Updated', $isNew ? 'created' : 'updated', null, ['name' => $zone->name, 'code' => $zone->code, 'warehouse_uuid' => $warehouse->uuid], $isNew ? [] : $before, $isNew ? [] : $zone->only(array_keys($values)));

            return ['id' => $zone->public_id, 'uuid' => $zone->uuid, 'name' => $zone->name, 'code' => $zone->code];
        });
    }

    public static function removeZone(string $id): array
    {
        $zone  = self::zone($id);
        $holds = BinLocation::where('zone_uuid', $zone->uuid)->whereNull('retired_at')->count();
        if ($holds > 0) {
            throw new \RuntimeException("{$zone->name} still has {$holds} " . ($holds === 1 ? 'location' : 'locations') . '. Move them to another zone or retire them first.');
        }
        $zone->logAuditEvent(AuditEventType::LOCATION, 'Zone Deleted', 'deleted', null, ['name' => $zone->name, 'code' => $zone->code]);
        $zone->delete();

        return ['deleted' => true];
    }

    /* ── Shared ─────────────────────────────────────────────────────────── */

    private static function warehouse(?string $id): Warehouse
    {
        $warehouse = $id ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
        if (!$warehouse) {
            throw new \RuntimeException('Choose a warehouse.');
        }

        return $warehouse;
    }

    public static function zone(string $id, ?string $warehouseUuid = null): WarehouseZone
    {
        $zone = WarehouseZone::where('company_uuid', session('company'))->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first();
        if (!$zone) {
            throw new \RuntimeException($warehouseUuid ? 'That zone is not in this warehouse.' : 'That zone is not there any more.');
        }

        return $zone;
    }

    /** The values as they are stored; anything that cannot be one is refused. */
    private static function clean(array $input, ?string $warehouseUuid): array
    {
        $values = [];
        foreach ($input as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            switch (self::FIELDS[$field]) {
                case 'number':
                    if ($value !== null && $value !== '' && (!is_numeric($value) || $value < 0)) {
                        throw new \RuntimeException('Give ' . str_replace('_', ' ', $field) . ' as a number, 0 or more.');
                    }
                    $value = $value === null || $value === '' ? ($field === 'capacity' ? 0 : ($field === 'priority' ? 5 : null)) : +$value;
                    break;
                case 'flag':
                    $value = $value === null && $field === 'allow_mixed' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
                    break;
                case 'code':
                    $value = $value === null || $value === '' ? null : strtoupper((string) $value);
                    break;
                case 'zone':
                    $value = $value ? self::zone($value, $warehouseUuid)->uuid : null;
                    break;
                case 'size':
                    $value = is_array($value) && array_filter($value) ? Arr::only($value, ['length', 'width', 'height', 'unit']) : null;
                    break;
                default:
                    $value = $value === '' ? null : $value;
            }
            $values[$field] = $value;
        }
        if (isset($values['topup_min'], $values['topup_max']) && $values['topup_min'] > $values['topup_max']) {
            throw new \RuntimeException('Top up below has to be less than what it is filled up to.');
        }

        return $values;
    }

    private static function fits(BinLocation $location, array $values): void
    {
        $load = Locations::load($location->uuid);
        // An over-full location may be given more room without reaching what it holds.
        if (isset($values['capacity']) && $values['capacity'] < $load && $values['capacity'] < (float) $location->capacity) {
            throw new \RuntimeException("{$location->bin_number} holds {$load}. Set its capacity to at least that, or move stock out first.");
        }
        if (isset($values['topup_max'], $values['capacity']) && $values['capacity'] > 0 && $values['topup_max'] > $values['capacity']) {
            throw new \RuntimeException("{$location->bin_number} is topped up to more than it holds.");
        }
    }

    private static function typeSuits(BinLocation $location, array $values): void
    {
        if (($values['allow_mixed'] ?? null) === false && Inventory::where('bin_location_uuid', $location->uuid)->where('quantity', '>', 0)->distinct()->count('product_uuid') > 1) {
            throw new \RuntimeException("{$location->bin_number} holds more than one SKU now. Move the others out before limiting it to one.");
        }
    }

    /** A code is unique in its warehouse and a barcode in the company, retired ones that keep theirs included. */
    private static function free(string $name, ?string $barcode, string $warehouseUuid, ?string $except): void
    {
        $others = fn () => BinLocation::where('company_uuid', session('company'))->when($except, fn ($query) => $query->where('uuid', '!=', $except))->where(fn ($query) => $query->whereNull('retired_at')->orWhere('keeps_code', true));
        if ($found = $others()->where('warehouse_uuid', $warehouseUuid)->where('bin_number', $name)->first()) {
            throw new \RuntimeException($found->retired_at ? "{$name} is kept for a retired location. Restore that one, or use another code." : "There is a location {$name} in this warehouse already.");
        }
        if ($barcode && ($found = $others()->where('barcode', $barcode)->first())) {
            throw new \RuntimeException("The barcode {$barcode} is on {$found->bin_number} already.");
        }
    }

    /** Stock rows name the zone too; they go with their location. */
    private static function stockFollows(BinLocation $location): void
    {
        Inventory::where('bin_location_uuid', $location->uuid)->update(['zone_uuid' => $location->zone_uuid]);
    }

    private static function log(BinLocation $location, string $action, string $type, ?string $reason = null, array $before = [], array $after = [], array $meta = []): void
    {
        $location->logAuditEvent(AuditEventType::LOCATION, $action, $type, $reason, array_filter(['location' => $location->bin_number, 'warehouse_uuid' => $location->warehouse_uuid] + $meta, fn ($value) => $value !== null), $before, $after);
    }

    private static function keep(string $type, string $label, array $rows, array $meta = []): ChangeSet
    {
        return ChangeSet::create([
            'company_uuid'    => session('company'),
            'created_by_uuid' => session('user'),
            'type'            => $type,
            'label'           => mb_substr($label, 0, 190),
            'status'          => 'applied',
            'summary'         => ['changed' => count($rows)],
            'rows'            => $rows,
            'meta'            => array_filter($meta),
            'undo_until'      => now()->addHours(ChangeSet::UNDO_HOURS),
        ]);
    }

    private static function told(ChangeSet $set): array
    {
        return ['id' => $set->uuid, 'label' => $set->label, 'undo_until' => $set->undo_until->toIso8601String()];
    }
}
