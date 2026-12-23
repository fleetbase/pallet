<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\StockTransaction;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stock changing location inside one warehouse: putting away, moving a row, emptying a
 * location. A move writes a minus where the stock was and a plus where it went, sharing a
 * pair id, so on hand never changes and the ledger says where it is. Another warehouse is
 * a transfer, never a move.
 */
class StockMoves
{
    public const PUT_AWAY = 'put_away';
    public const MOVED    = 'moved';
    /** What has to be the same for two lots of units to share a stock row. */
    private const SAME  = ['company_uuid', 'warehouse_uuid', 'product_uuid', 'variant_uuid', 'batch_uuid', 'lot_number', 'serial_number', 'status'];
    private const CARRY = ['supplier_uuid', 'uom', 'unit_cost', 'manufactured_date_at', 'expiry_date_at', 'received_at'];

    public static function row(?string $id): ?Inventory
    {
        return $id ? Inventory::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
    }

    /**
     * What stands in the way of putting units in a location: `stop` never goes through,
     * `ask` goes through once the person has said yes to that kind.
     *
     * @return array<int, array{kind: string, level: string, message: string}>
     */
    public static function check(Inventory $row, BinLocation $to, int $quantity, int $alsoHere = 0): array
    {
        $name = $to->bin_number;
        if ($to->warehouse_uuid !== $row->warehouse_uuid) {
            return [['kind' => 'warehouse', 'level' => 'stop', 'message' => "{$name} is in another warehouse. Move stock between warehouses with a transfer."]];
        }
        if ($to->uuid === $row->bin_location_uuid) {
            return [['kind' => 'same', 'level' => 'stop', 'message' => "The stock is already in {$name}."]];
        }
        if ($stop = Locations::stop($to, 'putaway')) {
            return [['kind' => 'blocked', 'level' => 'stop', 'message' => $stop]];
        }
        $missing = array_filter([$to->zone_uuid ? null : 'no zone', (float) $to->capacity > 0 ? null : 'a capacity of 0']);
        if ($missing) {
            return [['kind' => 'setup', 'level' => 'stop', 'message' => "{$name} has " . implode(' and ', $missing) . '. Give it a zone and a capacity in Locations, or choose another location.']];
        }

        $issues = [];
        $free   = Locations::free($to) - $alsoHere;
        $rule   = Locations::whenFull($to->warehouse);
        if ($quantity > $free && $rule !== 'allow') {
            $room     = max(0, (int) $free);
            $issues[] = ['kind' => 'full', 'level' => $rule === 'block' ? 'stop' : 'ask', 'message' => $room ? "{$name} has room for {$room}; this puts {$quantity} in it." : "{$name} is full."];
        }
        $others = Inventory::where('bin_location_uuid', $to->uuid)->where('quantity', '>', 0)->where('product_uuid', '!=', $row->product_uuid)->get()->pluck('product.name')->filter()->unique()->values();
        if ($others->isNotEmpty()) {
            $zone     = $to->zone?->code ?: $to->zone?->name;
            $holds    = $others->first() . ($others->count() > 1 ? ' and ' . ($others->count() - 1) . ' more' : '');
            $alone    = data_get($to->zone?->meta, 'mixed_products') === false && $to->allow_mixed === null;
            $issues[] = ['kind' => 'mixed', 'level' => $alone ? 'stop' : 'ask', 'message' => "{$name} already holds {$holds}. " . ($alone ? "{$zone} keeps one product per location." : "Mixed locations are allowed in {$zone}; pickers see both on the label.")];
        }
        $refused = $to->warehouse && $row->product ? PutAway::mixRefusal($to->warehouse, $to, $row->product, $row->batch_uuid, $row->lot_number) : null;
        if ($refused) {
            $issues = array_merge(array_filter($issues, fn ($issue) => $issue['kind'] !== 'mixed'), [['kind' => 'mixed', 'level' => 'stop', 'message' => $refused]]);
        }

        return array_values($issues);
    }

    /**
     * What stands in the way of these rows, worked out together and before any of them is
     * written: rows going to one location share its room, and what it may hold.
     */
    protected static function problems(array $rows): array
    {
        $issues = [];
        $placed = [];
        $coming = [];
        foreach ($rows as $index => $line) {
            $source = self::row($line['inventory'] ?? null);
            $to     = Locations::find($line['to'] ?? null);
            if (!$source || !$to) {
                continue;
            }
            $quantity = (int) ($line['quantity'] ?? 0);
            $found    = self::check($source, $to, $quantity, $placed[$to->uuid] ?? 0);
            $others   = array_filter($coming[$to->uuid] ?? [], fn ($product) => $product !== $source->product_uuid);
            if ($others && !in_array('mixed', array_column($found, 'kind'))) {
                $alone = $to->warehouse && PutAway::keepsOneProduct($to->warehouse, $to);
                if ($alone || (data_get($to->zone?->meta, 'mixed_products') === false && $to->allow_mixed === null)) {
                    $found[] = ['kind' => 'mixed', 'level' => 'stop', 'message' => "{$to->bin_number} keeps one product at a time, and this sends it more than one."];
                }
            }
            foreach ($found as $issue) {
                $issues[] = $issue + ['line' => $index, 'location' => $to->bin_number];
            }
            $placed[$to->uuid]   = ($placed[$to->uuid] ?? 0) + $quantity;
            $coming[$to->uuid][] = $source->product_uuid;
        }

        return $issues;
    }

    /**
     * Move units. Each row names the stock row, the location and how many; several rows may
     * share a source (a split). Everything is written, or nothing is.
     *
     * @param array<int, array{inventory: string, to: string, quantity: int}>                                     $rows
     * @param array{reason?: ?string, note?: ?string, move_reservations?: bool, allow?: string[], dry_run?: bool} $options
     */
    public static function move(array $rows, array $options = []): array
    {
        if (!$rows) {
            throw new \RuntimeException('Nothing was chosen to move.');
        }
        $allow = (array) ($options['allow'] ?? []);

        return DB::transaction(function () use ($rows, $options, $allow) {
            $written = [];
            $issues  = [];
            $sources = [];
            foreach (self::problems($rows) as $issue) {
                if ($issue['level'] === 'stop' || !in_array($issue['kind'], $allow)) {
                    $issues[] = $issue;
                }
            }
            foreach ($rows as $line) {
                $source = Inventory::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $line['inventory'] ?? null)->orWhere('public_id', $line['inventory'] ?? null))->lockForUpdate()->first();
                if (!$source) {
                    throw new \RuntimeException('That stock row is no longer there. Look again before moving.');
                }
                if ($source->warehouse && ($refused = Warehouses::refusal($source->warehouse, 'move'))) {
                    throw new \RuntimeException($refused);
                }
                $to       = Locations::find($line['to'] ?? null);
                $quantity = (int) ($line['quantity'] ?? 0);
                $name     = $source->product?->name ?? 'This stock';
                if (!$to) {
                    throw new \RuntimeException('Choose a location to put the stock in.');
                }
                if ($quantity <= 0) {
                    throw new \RuntimeException("Enter how many of {$name} to move.");
                }
                [$holds, $heldUnits] = empty($options['move_reservations']) ? [collect(), 0] : self::holdsFor($source, $quantity);
                if ($quantity - $heldUnits > (int) $source->available_quantity) {
                    $free = (int) $source->available_quantity;
                    throw new \RuntimeException($source->reserved_quantity > 0 ? "{$free} of {$name} are free to move here; {$source->reserved_quantity} are reserved." : "{$free} of {$name} are free to move here.");
                }
                $before = ['from' => (int) $source->quantity, 'to' => (int) Inventory::where('bin_location_uuid', $to->uuid)->sum('quantity')];
                if (empty($options['dry_run']) && !$issues) {
                    $written[] = self::shift($source, self::target($source, $to), $quantity, $holds, [
                        'pair_uuid' => $sources[$source->uuid] ??= (string) Str::uuid(),
                        'reason'    => $options['reason'] ?? null,
                        'note'      => $options['note'] ?? null,
                    ]);
                } else {
                    $written[] = ['product' => $name, 'from' => $source->binLocation?->bin_number, 'to' => $to->bin_number, 'quantity' => $quantity, 'before' => $before['from'], 'after' => $before['from'] - $quantity, 'reserved' => $heldUnits, 'to_before' => $before['to'], 'to_after' => $before['to'] + $quantity, 'capacity' => (float) $to->capacity ?: null];
                }
            }
            if ($issues && empty($options['dry_run'])) {
                throw new StockMoveRefused($issues);
            }

            $units = array_sum(array_column($written, 'quantity'));
            $set   = $sources ? ChangeSet::create([
                'company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'type' => 'stock_move', 'status' => 'applied',
                'label'        => "{$units} moved", 'summary' => ['moved' => $units], 'rows' => array_values(array_map(fn ($pair) => ['pair' => $pair], $sources)), 'undo_until' => now()->addHours(ChangeSet::UNDO_HOURS),
            ]) : null;

            return [
                'dry_run'    => (bool) ($options['dry_run'] ?? false),
                'moved'      => $units,
                'change_set' => $set ? ['id' => $set->public_id, 'undo_until' => $set->undo_until->toIso8601String()] : null,
                'rows'       => $written,
                'issues'     => $issues,
                'pairs'      => array_values($sources),
                'ledger'     => $sources ? self::ledger(array_values($sources)) : [],
                'counts'     => self::openCounts(array_column($rows, 'inventory')),
            ];
        });
    }

    /**
     * Everything in a location to one other location, then optionally block or retire the
     * one it left.
     */
    public static function emptyLocation(BinLocation $from, BinLocation $to, array $options = []): array
    {
        return DB::transaction(function () use ($from, $to, $options) {
            $rows = Inventory::where('bin_location_uuid', $from->uuid)->where('quantity', '>', 0)->get();
            if ($rows->isEmpty()) {
                throw new \RuntimeException("{$from->bin_number} is already empty.");
            }
            $result = self::move($rows->map(fn ($row) => ['inventory' => $row->uuid, 'to' => $to->uuid, 'quantity' => (int) $row->quantity])->all(), ['move_reservations' => true] + $options);
            if (!empty($options['dry_run'])) {
                return $result;
            }
            $done = [];
            if (!empty($options['block'])) {
                $done[] = LocationChanges::finish(['action' => 'block', 'location' => $from->uuid, 'reason' => Str::limit($options['reason'] ?? 'Emptied', 100, ''), 'note' => $options['note'] ?? null]);
            }
            if (!empty($options['retire'])) {
                $done[] = LocationChanges::finish(['action' => 'retire', 'location' => $from->uuid, 'reason' => $options['reason'] ?? 'Emptied']);
            }
            if ($done) {
                $set = ChangeSet::where('company_uuid', session('company'))->where('public_id', $result['change_set']['id'])->first();
                $set?->forceFill(['meta' => array_merge((array) $set->meta, ['finished' => array_reverse($done)])])->save();
            }

            return $result + ['blocked' => !empty($options['block']), 'retired' => !empty($options['retire'])];
        });
    }

    /** Put a move back where it was, while the units are still where it left them. */
    public static function undo(ChangeSet $set): array
    {
        return DB::transaction(function () use ($set) {
            $pairs = array_filter(array_column((array) $set->rows, 'pair'));
            $rows  = StockTransaction::where('company_uuid', session('company'))->whereIn('pair_uuid', $pairs)->orderBy('id')->get();
            $ins   = $rows->where('quantity', '>', 0);
            if ($ins->isEmpty()) {
                throw new \RuntimeException('That move could not be found.');
            }
            if ($rows->contains(fn ($row) => data_get($row->meta, 'undoes')) || StockTransaction::whereIn('meta->undoes', $pairs)->exists()) {
                throw new \RuntimeException('That move was already undone.');
            }
            $written = [];
            foreach ($ins as $in) {
                $out    = $rows->first(fn ($row) => $row->pair_uuid === $in->pair_uuid && $row->quantity < 0);
                $source = Inventory::withTrashed()->where('uuid', $out?->inventory_uuid)->lockForUpdate()->first();
                $now    = Inventory::where('uuid', $in->inventory_uuid)->lockForUpdate()->first();
                $holds  = InventoryReservation::whereIn('uuid', (array) data_get($in->meta, 'reservations', []))->where('status', 'active')->where('inventory_uuid', $in->inventory_uuid)->get();
                if (!$source || !$now || (int) $now->available_quantity + (int) $holds->sum('quantity') < (int) $in->quantity) {
                    throw new \RuntimeException('Some of that stock has moved on since, so it cannot be put back in one step. Move what is left instead.');
                }
                if ($source->trashed()) {
                    $source->restore();
                }
                $written[] = self::shift($now, $source, (int) $in->quantity, $holds, ['pair_uuid' => (string) Str::uuid(), 'undoes' => $in->pair_uuid, 'reason' => 'Undone']);
            }

            $set->forceFill(['status' => 'undone', 'undone_at' => now()])->save();

            return ['undone' => count($written), 'kept' => [], 'moved' => array_sum(array_column($written, 'quantity')), 'rows' => $written];
        });
    }

    /** Units waiting for a location, oldest first. */
    public static function queue(?string $warehouse = null): Collection
    {
        return Inventory::where('company_uuid', session('company'))->whereNull('bin_location_uuid')->where('quantity', '>', 0)
            ->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))
            ->orderByRaw('coalesce(received_at, created_at)')->get();
    }

    /**
     * Where these units could go, best first, each with why; then what was passed over
     * and the reason. Stock of the same product wins, then an empty location, then room.
     */
    public static function suggest(Inventory $row, int $quantity, int $limit = 4): array
    {
        $load      = Locations::LOAD;
        $locations = BinLocation::query()->select('pallet_bin_locations.*')->selectRaw("{$load} as load_now")
            ->selectRaw('(select count(*) from pallet_inventories s where s.bin_location_uuid = pallet_bin_locations.uuid and s.deleted_at is null and s.quantity > 0 and s.product_uuid = ?) as same_product', [$row->product_uuid])
            ->where('company_uuid', session('company'))->where('warehouse_uuid', $row->warehouse_uuid)->whereNull('retired_at')
            ->when($row->bin_location_uuid, fn ($query) => $query->where('uuid', '!=', $row->bin_location_uuid))
            ->orderByRaw('case when zone_uuid is null or capacity <= 0 then 1 else 0 end')->orderByDesc('same_product')->orderBy('priority')->orderBy('bin_number')
            ->limit(400)->get();
        $family  = self::family($row);
        $choices = $locations->map(function ($location) use ($row, $quantity, $family) {
            $free    = (float) $location->capacity - (int) $location->load_now;
            $holds   = (int) $location->load_now > 0 ? self::holding($location->uuid) : null;
            $issues  = self::check($row, $location, $quantity);
            $stop    = collect($issues)->firstWhere('level', 'stop');
            $ask     = collect($issues)->firstWhere('level', 'ask');
            $related = $holds && $family && collect($holds['categories'])->contains($family);
            $passing = in_array($location->type, Locations::PASSING) || in_array($location->zone?->type, ['receiving', 'shipping', 'staging', 'returns']);
            $zone    = $location->zone?->code ?: $location->zone?->name;
            $rank    = $stop ? 9 : (($location->same_product ? 0 : ($related ? 1 : (!$holds ? 2 : 3))) + ($free < $quantity ? 4 : 0) + ($passing ? 2 : 0));
            $why     = $location->same_product ? 'holds the same product' : ($related ? 'same product category' : (!$holds ? 'empty' : null));

            return [
                'uuid'     => $location->uuid, 'id' => $location->public_id, 'name' => $location->bin_number, 'zone' => $zone, 'type' => $location->type,
                'capacity' => (float) $location->capacity, 'load' => (int) $location->load_now, 'free' => max(0, $free), 'holds' => $holds['name'] ?? null,
                'why'      => $why, 'usable' => !$stop, 'rank' => $rank,
                'but'      => $stop ? rtrim(str_replace($location->bin_number . ' ', '', $stop['message']), '.') : ($ask ? ($ask['kind'] === 'mixed' ? 'Mixed products' : 'Not enough room') : ($passing ? 'Stock only passes through it' : ($why ? ucfirst($why) : 'Fits'))),
            ];
        })->sortBy([['rank', 'asc'], ['free', 'asc']])->values();

        // the warehouse's own put-away rules come before the general order here
        $ruled = $row->warehouse && $row->product ? PutAway::suggest($row->warehouse, $row->product, $quantity, $row->expiry_date_at ? Carbon::parse($row->expiry_date_at) : null) : null;
        if (($ruled['rule'] ?? null) && ($found = $choices->first(fn ($choice) => $choice['uuid'] === $ruled['location']['uuid'] && $choice['usable']))) {
            $choices = $choices->reject(fn ($choice) => $choice['uuid'] === $found['uuid'])->prepend(['why' => "put-away rule {$ruled['rule']['number']}"] + $found)->values();
        }

        return ['best' => $choices->first(fn ($choice) => $choice['usable'] && $choice['free'] >= $quantity), 'others' => $choices->take($limit + 1)->values()->all()];
    }

    /** Open counts these stock rows are in: moving them changes what the count will find. */
    public static function openCounts(array $rows): array
    {
        $ids = Inventory::withTrashed()->where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $rows)->orWhereIn('public_id', $rows))->pluck('uuid');

        return CycleCountItem::with('cycleCount')->whereIn('inventory_uuid', $ids)->whereNull('counted_at')->get()
            ->filter(fn ($item) => $item->cycleCount && !in_array($item->cycleCount->status, ['completed', 'approved', 'cancelled', 'rejected', 'closed']))
            ->unique('cycle_count_uuid')->map(fn ($item) => ['id' => $item->cycleCount->public_id, 'number' => $item->cycleCount->count_number, 'date' => $item->cycleCount->scheduled_at?->toIso8601String()])->values()->all();
    }

    /** Ledger rows of a set of moves, as the screens show them. */
    public static function ledger(array $pairs): array
    {
        return StockTransaction::with(['product', 'warehouse', 'binLocation'])->where('company_uuid', session('company'))->whereIn('pair_uuid', $pairs)->orderBy('id')->get()->map(fn ($row) => [
            'id'        => $row->public_id, 'type' => $row->transaction_type, 'product' => $row->product?->name, 'warehouse' => $row->warehouse?->name ?? $row->destination?->name,
            'location'  => $row->binLocation?->bin_number, 'lot' => $row->lot_number, 'quantity' => (int) $row->quantity, 'balance' => $row->balance_after,
        ])->all();
    }

    /** The row for the same product, lot and state in a location, made empty when there is none. */
    protected static function target(Inventory $source, BinLocation $to): Inventory
    {
        $same   = Arr::only($source->getAttributes(), self::SAME) + array_fill_keys(self::SAME, null);
        $target = Inventory::where('bin_location_uuid', $to->uuid)->where($same)->orderBy('id')->lockForUpdate()->first();
        if ($target) {
            return $target;
        }
        $target = new Inventory();
        $target->forceFill($same + Arr::only($source->getAttributes(), self::CARRY) + [
            'bin_location_uuid' => $to->uuid, 'zone_uuid' => $to->zone_uuid, 'created_by_uuid' => session('user'),
            'quantity'          => 0, 'reserved_quantity' => 0, 'available_quantity' => 0,
        ])->save();

        return $target;
    }

    /** @return array{0: Collection, 1: int} the holds that go with a quantity, oldest first, and their units */
    protected static function holdsFor(Inventory $source, int $quantity): array
    {
        $left  = min($quantity, (int) $source->reserved_quantity);
        $holds = InventoryReservation::where('inventory_uuid', $source->uuid)->where('status', 'active')->orderBy('reserved_at')->orderBy('id')->lockForUpdate()->get()
            ->filter(function ($hold) use (&$left) {
                if ((int) $hold->quantity > $left) {
                    return false;
                }
                $left -= (int) $hold->quantity;

                return true;
            })->values();

        return [$holds, (int) $holds->sum('quantity')];
    }

    /** Both sides of one move, written together. */
    protected static function shift(Inventory $from, Inventory $to, int $quantity, Collection $holds, array $meta): array
    {
        $held   = (int) $holds->sum('quantity');
        $before = ['from' => (int) $from->quantity, 'to' => (int) $to->quantity];
        if ($quantity > $before['from'] || $held > (int) $from->reserved_quantity) {
            throw new \RuntimeException('The stock row changed while moving; nothing was moved.');
        }
        $type = !$from->bin_location_uuid ? self::PUT_AWAY : self::MOVED;
        $meta = array_filter($meta + ['from_location' => $from->binLocation?->bin_number, 'to_location' => $to->binLocation?->bin_number, 'reservations' => $holds->pluck('uuid')->all() ?: null]);

        // Units of different cost sharing a row are carried at their average.
        if ($before['to'] > 0 && $from->unit_cost !== null && $to->unit_cost !== null && (float) $from->unit_cost !== (float) $to->unit_cost) {
            $to->unit_cost = round(((float) $from->unit_cost * $quantity + (float) $to->unit_cost * $before['to']) / ($quantity + $before['to']), 4);
        }
        $from->quantity -= $quantity;
        $from->reserved_quantity -= $held;
        $from->syncAvailableQuantity();
        $from->save();
        $from->recordStockTransaction($type, -$quantity, $meta);
        $to->quantity += $quantity;
        $to->reserved_quantity += $held;
        $to->syncAvailableQuantity();
        $to->save();
        $to->recordStockTransaction($type, $quantity, $meta);

        foreach ($holds as $hold) {
            $hold->forceFill(['inventory_uuid' => $to->uuid])->save();
            if ($hold->pick_list_uuid || $hold->sales_order_uuid) {
                PickListItem::where('inventory_uuid', $from->uuid)->whereNull('picked_at')
                    ->when($hold->pick_list_uuid, fn ($query, $list) => $query->where('pick_list_uuid', $list), fn ($query) => $query->whereHas('pickList', fn ($list) => $list->where('sales_order_uuid', $hold->sales_order_uuid)))
                    ->update(['inventory_uuid' => $to->uuid, 'bin_location_uuid' => $to->bin_location_uuid]);
            }
        }

        $from->logAuditEvent(AuditEventType::STOCK_MOVED, $type === self::PUT_AWAY ? 'Stock Put Away' : 'Stock Moved', $type, $meta['reason'] ?? null,
            ['inventory_uuid' => $to->uuid, 'public_id' => $from->product?->sku ?: $from->public_id, 'quantity' => $quantity, 'pair_uuid' => $meta['pair_uuid'] ?? null],
            ['location'       => $from->binLocation?->bin_number ?? 'Unbinned'], ['location' => $to->binLocation?->bin_number ?? 'Unbinned']);

        if ((int) $from->quantity === 0 && (int) $from->reserved_quantity === 0) {
            // Nothing left to count here; what was already counted stays in the count.
            CycleCountItem::where('inventory_uuid', $from->uuid)->whereNull('counted_at')->whereHas('cycleCount', fn ($count) => $count->whereNotIn('status', ['completed', 'approved', 'cancelled', 'rejected', 'closed']))->get()->each->delete();
            // Nor can an open pick list take anything from here: its lines go where the stock went.
            PickListItem::where('inventory_uuid', $from->uuid)->where('status', 'pending')->whereHas('pickList', fn ($list) => $list->whereIn('status', Warehouses::OPEN_PICKING))->update(['inventory_uuid' => $to->uuid, 'bin_location_uuid' => $to->bin_location_uuid]);
            // An unbinned row emptied by putting it all away is not stock anywhere. The
            // ledger keeps its movements: the row is put aside, not removed.
            if (!$from->bin_location_uuid) {
                $from->delete();
            }
        }

        return ['product' => $from->product?->name, 'lot' => $from->lot_number ?: $from->batch?->batch_number, 'from' => $from->binLocation?->bin_number, 'to' => $to->binLocation?->bin_number, 'quantity' => $quantity, 'reserved' => $held, 'before' => $before['from'], 'after' => (int) $from->quantity, 'to_before' => $before['to'], 'to_after' => (int) $to->quantity, 'inventory' => ['uuid' => $to->uuid, 'id' => $to->public_id]];
    }

    private static function family(Inventory $row): ?string
    {
        return $row->product?->category_uuid;
    }

    private static function holding(string $location): array
    {
        $rows = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->where('i.bin_location_uuid', $location)->whereNull('i.deleted_at')->where('i.quantity', '>', 0)->distinct()->get(['p.name', 'p.category_uuid']);

        return ['name' => $rows->count() > 1 ? $rows->first()->name . ' +' . ($rows->count() - 1) : $rows->first()?->name, 'categories' => $rows->pluck('category_uuid')->filter()->all()];
    }
}
