<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A count from its plan to what it posts. The stored status stays pending, in_progress,
 * completed, approved or rejected; `stage` says whether an in_progress one is being
 * recounted. While it is in progress nobody is sent what is expected.
 */
class Counts
{
    public const STATES = ['planned', 'assigned', 'counting', 'recount', 'review', 'posted', 'rejected'];

    public static function find(string $id): CycleCount
    {
        return CycleCount::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    public static function state(CycleCount $count): string
    {
        return match ($count->status) {
            'pending', 'scheduled' => $count->assigned_to_uuid || $count->items->contains(fn ($item) => $item->assigned_to_uuid) ? 'assigned' : 'planned',
            'in_progress'          => $count->stage ? 'recount' : 'counting',
            'completed', 'review'  => 'review',
            'approved'             => 'posted',
            default                => $count->status,
        };
    }

    /** The statuses behind a tab of the list. */
    public static function only($query, ?string $view)
    {
        return match ($view) {
            'planned'  => $query->whereIn('pallet_cycle_counts.status', ['pending', 'scheduled']),
            'counting' => $query->where('pallet_cycle_counts.status', 'in_progress'),
            'review'   => $query->whereIn('pallet_cycle_counts.status', ['completed', 'review']),
            'posted'   => $query->where('pallet_cycle_counts.status', 'approved'),
            'rejected' => $query->where('pallet_cycle_counts.status', 'rejected'),
            default    => $query,
        };
    }

    public static function isBlind(CycleCount $count): bool
    {
        return (bool) data_get($count->rules, 'blind', PalletSettings::get('counts.blind', true));
    }

    /** What a line ended at: the decided figure, else the last recount, else the first count. */
    public static function final(CycleCountItem $item): int
    {
        return (int) ($item->final_quantity ?? $item->recount_quantity ?? $item->counted_quantity);
    }

    public static function variance(CycleCountItem $item): int
    {
        return self::final($item) - (int) $item->expected_quantity;
    }

    /* ── Plan and assign ──────────────────────────────────────────────── */

    public static function plan(Warehouse $warehouse, array $scope, array $rules, array $with = []): CycleCount
    {
        return DB::transaction(function () use ($warehouse, $scope, $rules, $with) {
            $rules = CountPlans::rules($rules);
            $lines = CountPlans::lines($warehouse, $scope, $rules);
            if ($lines->isEmpty()) {
                throw new \RuntimeException('There is nothing to count there. Choose another scope.');
            }
            $kind  = $scope['kind'] ?? 'all';
            $count = CycleCount::create([
                'company_uuid' => $warehouse->company_uuid, 'created_by_uuid' => session('user'), 'warehouse_uuid' => $warehouse->uuid, 'zone_uuid' => $kind === 'zone' && count($scope['zones']) === 1 ? $scope['zones'][0] : null,
                'type'         => $with['type'] ?? ['zone' => 'zone', 'class' => 'abc', 'all' => 'standard'][$kind] ?? 'spot', 'status' => 'pending', 'scope' => $scope, 'rules' => $rules, 'assigned_to_uuid' => $with['assigned_to_uuid'] ?? null,
                'scheduled_at' => $with['scheduled_at'] ?? null, 'due_at' => $with['due_at'] ?? null, 'notes' => $with['notes'] ?? null, 'meta' => array_filter(['repeat' => $with['repeat'] ?? null]),
            ]);
            self::write($count, $lines, $count->assigned_to_uuid ? $lines->pluck('task')->unique()->mapWithKeys(fn ($task) => [$task => $count->assigned_to_uuid])->all() : []);
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Cycle Count Planned', 'planned', null, ['lines' => $lines->count(), 'source' => $scope['source'] ?? null]);

            return $count->refresh();
        });
    }

    protected static function write(CycleCount $count, Collection $lines, array $people): void
    {
        foreach ($lines as $line) {
            CycleCountItem::create([
                'company_uuid' => $count->company_uuid, 'cycle_count_uuid' => $count->uuid, 'product_uuid' => $line['product']?->uuid, 'variant_uuid' => $line['variant']?->uuid, 'inventory_uuid' => $line['inventory_uuid'], 'bin_location_uuid' => $line['bin']?->uuid,
                'batch_uuid'   => $line['batch_uuid'], 'lot_number' => $line['lot'], 'serial_number' => $line['serial'], 'expected_quantity' => $line['expected'], 'counted_quantity' => 0, 'status' => 'pending', 'task' => $line['task'], 'sequence' => $line['sequence'], 'assigned_to_uuid' => $people[$line['task']] ?? null,
            ]);
        }
    }

    /** @param array<string, ?string> $people task to person */
    public static function assign(CycleCount $count, array $people): CycleCount
    {
        return DB::transaction(function () use ($count, $people) {
            $count = self::locked($count);
            if (!in_array($count->status, ['pending', 'scheduled', 'in_progress']) || $count->stage) {
                throw new \RuntimeException('Counting is over, so there is nobody to assign.');
            }
            $staff = StockControl::staff()->keyBy('uuid');
            foreach ($people as $task => $person) {
                if ($person && !$staff->has($person)) {
                    throw new \RuntimeException('Choose somebody who works here.');
                }
                $count->items()->where('task', $task)->where('status', 'pending')->update(['assigned_to_uuid' => $person ?: null]);
            }
            $one                     = $count->items()->whereNotNull('assigned_to_uuid')->distinct()->pluck('assigned_to_uuid');
            $count->assigned_to_uuid = $one->count() === 1 ? $one->first() : ($one->isEmpty() ? null : ($one->contains($count->assigned_to_uuid) ? $count->assigned_to_uuid : $one->first()));
            $count->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Counters Assigned', 'assigned', null, ['people' => $one->map(fn ($uuid) => StockControl::person($uuid)['name'] ?? null)->filter()->values()->all()]);

            return $count->refresh();
        });
    }

    /* ── Counting ─────────────────────────────────────────────────────── */

    /** Begin: what is expected is read again now, and the locations stop moving if the rules say so. */
    public static function start(CycleCount $count): CycleCount
    {
        return DB::transaction(function () use ($count) {
            $count = self::locked($count);
            if ($count->status !== 'pending') {
                throw new \RuntimeException('This count was already started.');
            }
            if ($why = Warehouses::refusal($count->warehouse, 'count')) {
                throw new \RuntimeException($why);
            }
            $rules  = CountPlans::rules((array) $count->rules);
            $people = $count->items->whereNotNull('assigned_to_uuid')->pluck('assigned_to_uuid', 'task')->all();
            $lines  = CountPlans::lines($count->warehouse, (array) $count->scope, $rules);
            if ($lines->isEmpty()) {
                throw new \RuntimeException('There is nothing left to count in this scope.');
            }
            $bins = $lines->map(fn ($line) => $line['bin']?->uuid)->filter()->unique()->values()->all();
            if ($rules['freeze'] && ($lists = CountPlans::picking($bins, $lines->pluck('inventory_uuid')->filter()->all()))->isNotEmpty()) {
                throw new \RuntimeException($lists->pluck('number')->join(', ', ' and ') . ' still ' . ($lists->count() === 1 ? 'has' : 'have') . ' to pick there. Finish picking first, or plan the count without freezing.');
            }
            $count->items()->get()->each->forceDelete();
            self::write($count, $lines, $people);
            $count->fill(['status' => 'in_progress', 'started_at' => now(), 'stage' => null]);
            $count->meta = array_merge((array) $count->meta, ['frozen' => $rules['freeze'] ? self::freeze($count, $bins) : []]);
            $count->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Counting Started', 'started', null, ['lines' => $lines->count(), 'frozen' => count($count->meta['frozen'])]);

            return $count->refresh();
        });
    }

    /** Stop put-away and picking in locations nobody blocked already. Receipts still land. @return array<int, string> */
    protected static function freeze(CycleCount $count, array $bins): array
    {
        $fresh = BinLocation::whereIn('uuid', $bins)->whereNull('blocked_at')->lockForUpdate()->get();
        foreach ($fresh as $bin) {
            $bin->forceFill(['blocked_at' => now(), 'blocked_until' => null, 'blocked_by_uuid' => session('user'), 'blocked_reason' => "Counting {$count->count_number}", 'stops_putaway' => true, 'stops_picking' => true, 'stops_counting' => false])->save();
        }

        return $fresh->pluck('uuid')->all();
    }

    /** Let locations this count froze go again, all or all but some. */
    public static function thaw(CycleCount $count, array $keep = []): void
    {
        $mine = array_diff((array) data_get($count->meta, 'frozen', []), $keep);
        foreach (BinLocation::whereIn('uuid', $mine)->where('blocked_reason', "Counting {$count->count_number}")->get() as $bin) {
            $bin->forceFill(['blocked_at' => null, 'blocked_until' => null, 'blocked_by_uuid' => null, 'blocked_reason' => null, 'stops_putaway' => false, 'stops_picking' => false, 'stops_counting' => false])->save();
        }
        $count->meta = array_merge((array) $count->meta, ['frozen' => array_values(array_intersect((array) data_get($count->meta, 'frozen', []), $keep))]);
    }

    /** Lines the person counts now: the recount ones when there is a recount, else the ones not counted. */
    public static function work(CycleCount $count): Collection
    {
        $items = $count->items->sortBy(fn ($item) => [$item->sequence ?? PHP_INT_MAX, $item->id])->values();

        return $count->stage === 'recount' ? $items->filter(fn ($item) => $item->is_over) : $items;
    }

    public static function isDone(CycleCount $count, CycleCountItem $item): bool
    {
        return $count->stage === 'recount' ? $item->recounted_at !== null : $item->status === 'counted';
    }

    /**
     * Write what was found in one location: every line listed there, and anything that was
     * not listed. Leaving a listed line out is refused, so nobody forgets one by accident.
     *
     * @param array<int, array{item?: string, product?: string, variant?: ?string, lot?: ?string, quantity: mixed}> $lines
     */
    public static function record(CycleCount $count, ?string $bin, array $lines): CycleCount
    {
        return DB::transaction(function () use ($count, $bin, $lines) {
            $count = self::locked($count);
            if ($count->status !== 'in_progress' || $count->stage === 'recount_pending') {
                throw new \RuntimeException('Counting is not open on this count.');
            }
            $here    = self::work($count)->filter(fn ($item) => ($item->bin_location_uuid ?: null) === ($bin ?: null));
            $again   = $count->stage === 'recount';
            if ($here->isEmpty()) {
                throw new \RuntimeException('That location is not in this count.');
            }
            if ($again && $here->contains(fn ($item) => $item->recount_by_uuid && $item->recount_by_uuid !== session('user') && !Warehouses::runsEverything())) {
                throw new \RuntimeException('Somebody else was asked to recount this location.');
            }
            $given = collect($lines)->filter(fn ($line) => ($line['quantity'] ?? null) !== null && $line['quantity'] !== '');
            if ($given->contains(fn ($line) => !is_numeric($line['quantity']) || (int) $line['quantity'] < 0)) {
                throw new \RuntimeException('Enter whole units, 0 or more.');
            }
            $by     = $given->whereNotNull('item')->keyBy('item');
            $empty  = $here->filter(fn ($item) => !$item->product_uuid);
            $listed = $here->filter(fn ($item) => $item->product_uuid);
            if ($listed->contains(fn ($item) => !$by->has($item->uuid))) {
                throw new \RuntimeException('Enter a figure for every item listed here; 0 when it is not there.');
            }
            foreach ($listed as $item) {
                self::count($item, (int) $by[$item->uuid]['quantity'], $again);
            }
            foreach ($given->whereNull('item')->filter(fn ($line) => !empty($line['product'])) as $line) {
                self::found($count, $bin, $line, $here->first(), $again);
            }
            // an empty location is counted by having been looked at
            $empty->each(fn ($item) => self::count($item, 0, $again));

            $count->refresh();
            if (self::work($count)->every(fn ($item) => self::isDone($count, $item))) {
                self::finish($count);
            }

            return $count->refresh();
        });
    }

    protected static function count(CycleCountItem $item, int $units, bool $again): void
    {
        if ($again) {
            $item->meta = array_merge((array) $item->meta, ['recounts' => array_merge((array) data_get($item->meta, 'recounts', []), [['units' => $units, 'by' => session('user'), 'at' => now()->toIso8601String()]])]);
            $item->fill(['recount_quantity' => $units, 'recounted_at' => now(), 'recount_by_uuid' => session('user')])->save();

            return;
        }
        $item->fill(['counted_quantity' => $units, 'status' => 'counted', 'counted_at' => now(), 'counted_by_uuid' => session('user')])->save();
    }

    /** Something the system did not expect there. It starts from what is recorded there, which is usually nothing. */
    protected static function found(CycleCount $count, ?string $bin, array $line, CycleCountItem $beside, bool $again): void
    {
        $product = Product::where('company_uuid', $count->company_uuid)->where(fn ($query) => $query->where('uuid', $line['product'])->orWhere('public_id', $line['product']))->first();
        if (!$product) {
            throw new \RuntimeException('That item is not in the catalog. Add the product first, then count it.');
        }
        $variant = !empty($line['variant']) ? ProductVariant::where('product_uuid', $product->uuid)->where('uuid', $line['variant'])->first() : null;
        $lot     = trim((string) ($line['lot'] ?? '')) ?: null;
        $batch   = $lot ? Batch::where('company_uuid', $count->company_uuid)->where('product_uuid', $product->uuid)->where('batch_number', $lot)->first() : null;
        $same    = $count->items()->where('bin_location_uuid', $bin)->where('product_uuid', $product->uuid)->where('variant_uuid', $variant?->uuid)->where('lot_number', $lot)->first();
        if ($same) {
            self::count($same, (int) $line['quantity'], $again);

            return;
        }
        $row  = Inventory::where('company_uuid', $count->company_uuid)->where('warehouse_uuid', $count->warehouse_uuid)->where('bin_location_uuid', $bin)->where('product_uuid', $product->uuid)->where('variant_uuid', $variant?->uuid)->whereIn('status', StockControl::USABLE)
            ->where(fn ($query) => $lot ? $query->where('lot_number', $lot)->orWhere('batch_uuid', $batch?->uuid ?? '-') : $query->whereNull('lot_number')->whereNull('batch_uuid'))->first();
        $item = CycleCountItem::create([
            'company_uuid'      => $count->company_uuid, 'cycle_count_uuid' => $count->uuid, 'product_uuid' => $product->uuid, 'variant_uuid' => $variant?->uuid, 'inventory_uuid' => $row?->uuid, 'bin_location_uuid' => $bin, 'batch_uuid' => $batch?->uuid, 'lot_number' => $lot,
            'expected_quantity' => (int) ($row?->quantity ?? 0), 'counted_quantity' => (int) $line['quantity'], 'status' => 'counted', 'counted_at' => now(), 'counted_by_uuid' => session('user'), 'task' => $beside->task, 'sequence' => $beside->sequence, 'assigned_to_uuid' => $beside->assigned_to_uuid, 'is_found' => true,
        ]);
        if ($again) {
            $item->update(['is_over' => true, 'recount_by_uuid' => session('user'), 'recounted_at' => now(), 'recount_quantity' => (int) $line['quantity']]);
        }
    }

    /** Keep a location for later. It goes to the end of the walk. */
    public static function skip(CycleCount $count, ?string $bin): void
    {
        $last = (int) $count->items()->max('sequence');
        $count->items()->where('bin_location_uuid', $bin)->update(['sequence' => $last + 1]);
    }

    /** Whether a figure is further off than the count's rules allow. Both limits count. */
    public static function isOver(CycleCount $count, int $expected, int $found): bool
    {
        $rules = CountPlans::rules((array) $count->rules);
        $off   = abs($found - $expected);

        return $off > 0 && ($off > (int) $rules['units'] || ($expected === 0 ? true : $off / $expected * 100 > (float) $rules['percent']));
    }

    /** Every line has a figure: either some are too far off and need another look, or it is ready to review. */
    protected static function finish(CycleCount $count): void
    {
        $rules = CountPlans::rules((array) $count->rules);
        $over  = collect();
        foreach ($count->items as $item) {
            $tries = count((array) data_get($item->meta, 'recounts', []));
            $seen  = $tries ? (int) $item->recount_quantity : (int) $item->counted_quantity;
            // two people who found the same have settled it, however far off it is
            $agreed = $tries > 0 && in_array($seen, [(int) $item->counted_quantity, ...array_column(array_slice((array) data_get($item->meta, 'recounts', []), 0, -1), 'units')]);
            $isOver = self::isOver($count, (int) $item->expected_quantity, $seen) && !$agreed && $tries < (int) $rules['recounts'];
            $item->update(['is_over' => $isOver]);
            $isOver && $over->push($item);
        }
        if ($over->isNotEmpty() && (int) $rules['recounts'] > 0) {
            self::thaw($count, $over->pluck('bin_location_uuid')->filter()->unique()->all());
            $count->stage = 'recount_pending';
            $count->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Recount Needed', 'recount', null, ['lines' => $over->count()]);

            return;
        }
        $count->fill(['status' => 'completed', 'stage' => null, 'completed_at' => now()])->save();
        $off = $count->items->filter(fn ($item) => self::variance($item) !== 0)->count();
        $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Cycle Count Completed', 'completed', null, ['count_number' => $count->count_number, 'total_items' => $count->items->count(), 'discrepancies_count' => $off]);
    }

    /** Finish a count that has every figure. The old count sheet ends this way. */
    public static function close(CycleCount $count): CycleCount
    {
        return DB::transaction(function () use ($count) {
            $count = self::locked($count);
            if ($count->status !== 'in_progress' || !self::work($count)->every(fn ($item) => self::isDone($count, $item))) {
                throw new \RuntimeException('All cycle count items must be counted before completing the cycle count.');
            }
            self::finish($count);

            return $count->refresh();
        });
    }

    /**
     * Send lines back to be counted again, still blind.
     *
     * @param array<string, ?string> $people line to person
     */
    public static function recount(CycleCount $count, array $people): CycleCount
    {
        return DB::transaction(function () use ($count, $people) {
            $count    = self::locked($count);
            $isReview = $count->status === 'completed';
            if (!$isReview && $count->stage !== 'recount_pending') {
                throw new \RuntimeException('Nothing is waiting for a recount.');
            }
            $items = $isReview ? $count->items->whereIn('uuid', array_keys($people)) : $count->items->where('is_over', true);
            if ($items->isEmpty()) {
                throw new \RuntimeException('Choose the lines to count again.');
            }
            foreach ($items as $item) {
                $who = $people[$item->uuid] ?? null;
                if ($who && $who === $item->counted_by_uuid && StockControl::staff()->count() > 1) {
                    throw new \RuntimeException('A recount goes to someone other than the person who counted first.');
                }
                $item->update(['is_over' => true, 'recount_by_uuid' => $who, 'recounted_at' => null, 'final_quantity' => null, 'decision' => null]);
            }
            $count->fill(['status' => 'in_progress', 'stage' => 'recount', 'completed_at' => null])->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Sent To Recount', 'recount', null, ['lines' => $items->count()]);

            return $count->refresh();
        });
    }

    /** Go on with the first figures when nobody can recount. */
    public static function skipRecount(CycleCount $count): CycleCount
    {
        return DB::transaction(function () use ($count) {
            $count = self::locked($count);
            if ($count->stage !== 'recount_pending') {
                throw new \RuntimeException('Nothing is waiting for a recount.');
            }
            $count->fill(['status' => 'completed', 'stage' => null, 'completed_at' => now()])->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Recount Skipped', 'recount_skipped');

            return $count->refresh();
        });
    }

    /** Show one person what is expected. It is written down with their reason, and the approver sees it. */
    public static function reveal(CycleCount $count, ?string $bin, string $reason): void
    {
        if (!trim($reason)) {
            throw new \RuntimeException('Give a reason; it is kept with the count.');
        }
        $count->meta = array_merge((array) $count->meta, ['reveals' => array_merge((array) data_get($count->meta, 'reveals', []), [['by' => session('user'), 'bin' => $bin, 'location' => $bin ? BinLocation::where('uuid', $bin)->value('bin_number') : null, 'reason' => $reason, 'at' => now()->toIso8601String()]])]);
        $count->save();
        $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Expected Quantities Revealed', 'revealed', $reason);
    }

    public static function sees(CycleCount $count, ?string $bin): bool
    {
        return !self::isBlind($count) || collect((array) data_get($count->meta, 'reveals', []))->contains(fn ($reveal) => $reveal['by'] === session('user') && ($reveal['bin'] ?? null) === $bin);
    }

    /* ── Review and post ──────────────────────────────────────────────── */

    /** How far off the count is as a whole, in percent of what was expected. */
    public static function off(CycleCount $count): float
    {
        $expected = (int) $count->items->sum('expected_quantity');
        $off      = (int) $count->items->sum(fn ($item) => abs(self::variance($item)));

        return $expected > 0 ? round($off / $expected * 100, 2) : ($off > 0 ? 100.0 : 0.0);
    }

    /** Why this person may not post it, or null. */
    public static function approvalRefusal(CycleCount $count): ?string
    {
        if ($why = Warehouses::refusal($count->warehouse, 'approve_counts')) {
            return $why;
        }
        if ($why = Warehouses::approvalRefusal($count->warehouse, 'count', self::off($count))) {
            return $why;
        }
        $counted = $count->items->contains(fn ($item) => in_array(session('user'), array_filter([$item->counted_by_uuid, $item->recounted_at ? $item->recount_by_uuid : null])));

        return $counted && session('user') && !Warehouses::runsEverything() ? 'You counted some of it, so someone else has to approve it.' : null;
    }

    /** Lines that change stock when the count is posted, with the balance each leaves. */
    public static function writes(CycleCount $count, array $leave = []): Collection
    {
        return $count->items->filter(fn ($item) => $item->product_uuid && self::variance($item) !== 0 && !in_array($item->uuid, $leave))->map(function ($item) {
            $row = $item->inventory_uuid ? Inventory::where('uuid', $item->inventory_uuid)->first() : null;
            $now = (int) ($row?->quantity ?? 0);

            return ['item' => $item, 'row' => $row, 'change' => self::variance($item), 'now' => $now, 'after' => $now + self::variance($item), 'moved' => $now !== (int) $item->expected_quantity];
        })->values();
    }

    /**
     * Post the count: one adjustment per line that is off. What was found off is applied to
     * what is there now, so stock that moved since is not undone.
     *
     * @param array<int, string> $leave lines to leave as the system has them
     */
    public static function post(CycleCount $count, array $leave = []): CycleCount
    {
        return DB::transaction(function () use ($count, $leave) {
            $count = self::locked($count);
            if ($count->status !== 'completed') {
                throw new \RuntimeException('Only a count in review can be posted.');
            }
            if ($why = self::approvalRefusal($count)) {
                throw new \RuntimeException($why);
            }
            $count->load('items');
            $writes = self::writes($count, $leave);
            foreach ($writes as $write) {
                $item = $write['item'];
                $row  = $item->inventory_uuid ? Inventory::where('uuid', $item->inventory_uuid)->lockForUpdate()->first() : null;
                if ($row && $write['after'] < (int) $row->reserved_quantity) {
                    throw new \RuntimeException("{$item->product?->name} at " . ($item->binLocation?->bin_number ?? 'no location') . " has {$row->reserved_quantity} reserved, so it cannot go to {$write['after']}. Release the hold or leave this line out.");
                }
                $made = StockAdjustments::make([
                    'inventory_uuid' => $row?->uuid, 'new_row' => $row ? null : ['bin_location_uuid' => $item->bin_location_uuid, 'lot_number' => $item->lot_number], 'warehouse_uuid' => $count->warehouse_uuid, 'variant_uuid' => $item->variant_uuid,
                    'reason'         => "Cycle count {$count->count_number}", 'reason_code' => 'Correction', 'note' => "Cycle count {$count->count_number}", 'reference' => $count->count_number,
                    // approving the count is the approval; it must not wait for another
                    'is_undo' => true,
                ], 'count', max(0, $write['after']), $item->product);
                $item->update(['stock_adjustment_uuid' => $made->uuid, 'inventory_uuid' => $made->inventory_uuid]);
            }
            foreach ($count->items as $item) {
                $item->update(['final_quantity' => in_array($item->uuid, $leave) ? (int) $item->expected_quantity : self::final($item), 'decision' => in_array($item->uuid, $leave) ? 'left' : ($item->stock_adjustment_uuid ? 'accepted' : 'matched')]);
            }
            Inventory::whereIn('uuid', $count->items()->whereNotNull('inventory_uuid')->pluck('inventory_uuid'))->update(['last_counted_at' => now()]);
            self::thaw($count);
            $count->fill(['status' => 'approved', 'approved_by_uuid' => session('user'), 'posted_at' => now()])->save();
            LocationChanges::counted($count);
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Cycle Count Approved', 'approved', null, ['count_number' => $count->count_number, 'discrepancies_count' => $writes->count(), 'left' => count($leave)]);
            self::repeat($count);

            return $count->refresh();
        });
    }

    /** Close it without touching stock. */
    public static function reject(CycleCount $count, ?string $reason): CycleCount
    {
        return DB::transaction(function () use ($count, $reason) {
            $count = self::locked($count);
            if (in_array($count->status, ['approved', 'rejected'])) {
                throw new \RuntimeException('This count is already closed.');
            }
            if (!trim((string) $reason)) {
                throw new \RuntimeException('Say why, so the count can be looked back on.');
            }
            self::thaw($count);
            $count->fill(['status' => 'rejected', 'stage' => null]);
            $count->meta = array_merge((array) $count->meta, ['rejected' => ['why' => $reason, 'by' => session('user'), 'at' => now()->toIso8601String()]]);
            $count->save();
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Cycle Count Rejected', 'rejected', $reason);

            return $count->refresh();
        });
    }

    /** A count planned to repeat plans its next one when it is posted. */
    protected static function repeat(CycleCount $count): void
    {
        $days = (int) data_get($count->meta, 'repeat', 0);
        if ($days < 1) {
            return;
        }
        $next = ($count->scheduled_at ?? now())->copy()->addDays($days);
        while ($next->isPast()) {
            $next->addDays($days);
        }
        try {
            self::plan($count->warehouse, (array) $count->scope, (array) $count->rules, ['scheduled_at' => $next, 'repeat' => $days, 'type' => $count->type, 'assigned_to_uuid' => null]);
        } catch (\RuntimeException $nothing) {
            // the scope holds nothing now; what was counted still posts
            $count->logAuditEvent(AuditEventType::CYCLE_COUNT, 'Next Count Not Planned', 'repeat', $nothing->getMessage());
        }
    }

    protected static function locked(CycleCount $count): CycleCount
    {
        return CycleCount::where('uuid', $count->uuid)->lockForUpdate()->firstOrFail();
    }
}
