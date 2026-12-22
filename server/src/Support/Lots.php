<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\LotInspection;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\StockTransferItem;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lots: what may be done with one (released, quarantine, hold, recalled), the order its
 * product's lots are picked in, quality control, and where a lot went.
 */
class Lots
{
    public const STATUSES  = ['released', 'quarantine', 'hold', 'recalled'];
    public const ORDERS    = ['fefo', 'fifo', 'lifo'];
    public const ON_EXPIRY = ['block', 'quarantine', 'allow'];
    public const WARN_DAYS = 30;

    public static function find(string $id): Batch
    {
        return Batch::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id)->orWhere('batch_number', $id))->firstOrFail();
    }

    /* ── Which lot goes first ─────────────────────────────────────────── */

    /**
     * Puts a product's rows in the order they are picked for an order. The product's own
     * rules come first; what it does not say is up to the warehouse.
     */
    public static function order($query, ?string $productUuid, ?string $warehouseUuid, string $table = 'pallet_inventories')
    {
        $product = $productUuid ? Product::withOnly([])->where('uuid', $productUuid)->first(['uuid', 'pick_order', 'min_ship_days', 'on_expiry']) : null;
        $query->where(fn ($where) => $where->whereNull("{$table}.batch_uuid")->orWhereNotIn("{$table}.batch_uuid", self::stopped()));
        if ($product && ($until = self::keepsUntil($product))) {
            $query->where(fn ($where) => $where->whereNull("{$table}.expiry_date_at")->orWhere("{$table}.expiry_date_at", '>=', $until));
        }
        match ($product?->pick_order) {
            'fefo'  => $query->orderByRaw("{$table}.expiry_date_at is null, {$table}.expiry_date_at asc")->orderBy("{$table}.received_at"),
            'fifo'  => $query->orderBy("{$table}.received_at"),
            'lifo'  => $query->orderByDesc("{$table}.received_at"),
            default => Warehouses::rotate($query, $warehouseUuid, $table),
        };

        return $query->orderBy("{$table}.id");
    }

    /** What happens to a product's lots when they expire. Unless it says they may still ship, they may not. */
    public static function onExpiry(Product $product): string
    {
        return in_array($product->on_expiry, self::ON_EXPIRY, true) ? $product->on_expiry : 'block';
    }

    /** The earliest expiry that may still ship, or null when any may. */
    public static function keepsUntil(Product $product): ?Carbon
    {
        $days = (int) $product->min_ship_days;

        return $days > 0 || self::onExpiry($product) !== 'allow' ? now()->startOfDay()->addDays(max(0, $days)) : null;
    }

    /** Where a row's lot stands against its product's rules. */
    public static function shelf(?Carbon $expires, Product $product): array
    {
        if (!$expires) {
            return ['state' => 'none', 'days' => null];
        }
        $days = (int) now()->startOfDay()->diffInDays($expires->copy()->startOfDay(), false);

        return ['days' => $days, 'state' => match (true) {
            $days < 0                                                      => 'expired',
            $days < (int) $product->min_ship_days                          => 'short',
            $days <= (int) ($product->expiry_warn_days ?? self::WARN_DAYS) => 'soon',
            default                                                        => 'ok',
        }];
    }

    /** What an order for this many would take, and why each lot is taken or passed over. */
    public static function nextAllocation(Product $product, ?string $warehouseUuid, int $quantity): array
    {
        $base    = fn () => Inventory::with(['binLocation', 'batch'])->where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->when($warehouseUuid, fn ($query) => $query->where('warehouse_uuid', $warehouseUuid))->where('quantity', '>', 0);
        $usable  = $base()->whereIn('status', StockControl::USABLE)->tap(fn ($query) => Locations::allowing($query, 'picking'))->tap(fn ($query) => self::order($query, $product->uuid, $warehouseUuid))->get();
        $left    = $quantity;
        $lines   = $usable->values()->map(function ($row, $index) use (&$left, $product) {
            $take = min($left, (int) $row->available_quantity);
            $left -= $take;

            return self::line($row, $take, $index === 0 ? 'first' : 'next', $product);
        });
        $passed = $base()->whereNotIn('uuid', $usable->pluck('uuid'))->get()->map(function ($row) use ($product) {
            $shelf = self::shelf($row->expiry_date_at ? Carbon::parse($row->expiry_date_at) : null, $product);

            return self::line($row, 0, match (true) {
                !in_array($row->status, StockControl::USABLE) => 'held',
                $shelf['state'] === 'expired'                 => 'expired',
                $shelf['state'] === 'short'                   => 'short',
                default                                       => 'place',
            }, $product);
        });

        return ['quantity' => $quantity, 'short' => max(0, $left), 'lines' => $lines->concat($passed)->values()];
    }

    private static function line(Inventory $row, int $take, string $why, Product $product): array
    {
        return ['lot' => StockControl::lot($row), 'location' => $row->binLocation?->bin_number, 'take' => $take, 'why' => $why, 'reserved' => (int) $row->reserved_quantity, 'expires' => StockControl::at($row->expiry_date_at), 'inventory_uuid' => $row->uuid];
    }

    /* ── Status ───────────────────────────────────────────────────────── */

    public static function statusOf(Batch $batch): string
    {
        return in_array($batch->status, self::STATUSES) ? $batch->status : 'released';
    }

    /**
     * Change what may be done with a lot. Anything but released takes its units out of
     * available in every warehouse; releasing gives back only what this took out, so units
     * held for their own damage stay held.
     *
     * @param array<int, string> $with rows without a lot number to include (a recall)
     */
    public static function status(Batch $batch, string $status, ?string $reason, array $with = [], bool $dryRun = false): array
    {
        return DB::transaction(function () use ($batch, $status, $reason, $with, $dryRun) {
            $batch = Batch::where('uuid', $batch->uuid)->lockForUpdate()->firstOrFail();
            $was   = self::statusOf($batch);
            $rows  = self::rows($batch)->lockForUpdate()->get();
            $extra = $with ? Inventory::where('company_uuid', session('company'))->where('product_uuid', $batch->product_uuid)->whereNull('batch_uuid')->whereNull('lot_number')->whereIn('uuid', $with)->lockForUpdate()->get() : collect();
            $stop  = $status !== 'released';
            $moved = $stop ? $rows->concat($extra)->whereIn('status', StockControl::USABLE) : $rows->concat(Inventory::where('company_uuid', session('company'))->where('meta->held_by_lot', $batch->uuid)->lockForUpdate()->get())->unique('uuid')->filter(fn ($row) => $row->status === StockControl::HELD && data_get($row->meta, 'held_by_lot') === $batch->uuid);
            $picks = $stop ? PickListItem::with('pickList')->whereIn('inventory_uuid', $moved->pluck('uuid'))->whereNull('picked_at')->whereHas('pickList', fn ($query) => $query->whereNotIn('status', Holds::CLOSED_LISTS))->get() : collect();
            $told  = [
                'from'       => $was, 'to' => $status, 'units' => (int) $moved->sum('quantity'), 'available' => (int) $moved->sum($stop ? 'available_quantity' : 'quantity'), 'reserved' => (int) $moved->sum('reserved_quantity'),
                'warehouses' => $moved->pluck('warehouse_uuid')->unique()->count(), 'picks' => $picks->map(fn ($line) => $line->pickList?->pick_list_number)->filter()->unique()->values(), 'stays' => $stop ? 0 : (int) $rows->where('status', StockControl::HELD)->whereNotIn('uuid', $moved->pluck('uuid'))->sum('quantity'),
            ];
            if ($dryRun) {
                return $told + ['dry_run' => true];
            }
            if ($was === $status && !$extra->count()) {
                throw new \RuntimeException('The lot already has that status.');
            }
            if ($stop && !trim((string) $reason)) {
                throw new \RuntimeException('Say why, so whoever finds the units held can tell.');
            }
            foreach ($moved as $row) {
                $meta        = (array) $row->meta;
                $row->meta   = $stop ? array_merge($meta, ['held_by_lot' => $batch->uuid]) : array_diff_key($meta, ['held_by_lot' => 1]);
                $row->status = $stop ? StockControl::HELD : 'active';
                $row->save();
            }
            $batch->fill(['status' => $status, 'status_reason' => $stop ? $reason : null])->save();
            self::log($batch, ['released' => 'Lot Released', 'quarantine' => 'Lot Quarantined', 'hold' => 'Lot Put On Hold', 'recalled' => 'Recall Started'][$status], $status, $reason, array_diff_key($told, ['picks' => 1]) + ['untagged' => (int) $extra->sum('quantity')]);

            return $told;
        });
    }

    /** Lots nothing may be picked from, as a subquery. */
    public static function stopped()
    {
        return Batch::query()->withoutGlobalScopes()->select('uuid')->whereNotNull('uuid')->whereIn('status', ['quarantine', 'hold', 'recalled']);
    }

    public static function rows(Batch $batch)
    {
        return Inventory::with(['warehouse', 'binLocation'])->where('company_uuid', session('company'))->where(fn ($query) => $query->where('batch_uuid', $batch->uuid)->orWhere(fn ($loose) => $loose->whereNull('batch_uuid')->where('product_uuid', $batch->product_uuid)->where('lot_number', $batch->batch_number)));
    }

    public static function log(Batch $batch, string $action, string $type, ?string $reason = null, array $meta = []): void
    {
        $batch->logAuditEvent(AuditEventType::LOT, $action, $type, $reason, $meta);
    }

    /* ── Tagging, splitting, dates ────────────────────────────────────── */

    /** Rows of the product that carry no lot and probably came from this one, by the transfers that took it. */
    public static function untagged(Batch $batch): Collection
    {
        $to = StockTransferItem::query()->join('pallet_stock_transfers as t', 't.uuid', '=', 'pallet_stock_transfer_items.stock_transfer_uuid')
            ->where('pallet_stock_transfer_items.product_uuid', $batch->product_uuid)->whereNull('t.deleted_at')->whereNotNull('t.shipped_at')->where('t.company_uuid', session('company'))
            ->whereIn('t.from_warehouse_uuid', StockTransaction::where('batch_uuid', $batch->uuid)->where('transaction_type', 'transferred')->where('quantity', '<', 0)->select('destination_uuid'))
            ->where(fn ($query) => $query->whereNull('pallet_stock_transfer_items.lot_number')->orWhere('pallet_stock_transfer_items.lot_number', $batch->batch_number))
            ->toBase()->distinct()->pluck('t.to_warehouse_uuid');

        return Inventory::with(['warehouse', 'binLocation'])->where('company_uuid', session('company'))->where('product_uuid', $batch->product_uuid)->whereNull('batch_uuid')->whereNull('lot_number')->where('quantity', '>', 0)->whereIn('warehouse_uuid', $to)->get();
    }

    /** Put the lot on units that arrived without it. The ledger gets a pair: off the row without a lot, onto the row with it. */
    public static function retag(Batch $batch, array $rows): int
    {
        return DB::transaction(function () use ($batch, $rows) {
            $found = Inventory::where('company_uuid', session('company'))->where('product_uuid', $batch->product_uuid)->whereNull('batch_uuid')->whereNull('lot_number')->whereIn('uuid', $rows)->where('quantity', '>', 0)->lockForUpdate()->get();
            if ($found->isEmpty()) {
                throw new \RuntimeException('Those units already carry a lot, or are no longer there.');
            }
            $units = 0;
            foreach ($found as $row) {
                $units += (int) $row->quantity;
                self::shift($row, $batch, (int) $row->quantity, 'Lot added');
            }
            self::log($batch, 'Units Tagged With The Lot', 'retag', null, ['units' => $units]);

            return $units;
        });
    }

    /** Part of a lot becomes a lot of its own: another date, another supplier number, another decision. */
    public static function split(Batch $batch, string $rowId, int $units, array $new): Batch
    {
        return DB::transaction(function () use ($batch, $rowId, $units, $new) {
            $row    = self::rows($batch)->where('uuid', $rowId)->lockForUpdate()->first();
            $number = trim((string) ($new['batch_number'] ?? ''));
            if (!$row || $units < 1 || $units > (int) $row?->available_quantity) {
                throw new \RuntimeException($row ? "{$row->available_quantity} of those units are free to split off." : 'Choose where the units are.');
            }
            if ($number === '') {
                throw new \RuntimeException('Give the new lot a number.');
            }
            if (Batch::where('company_uuid', session('company'))->where('product_uuid', $batch->product_uuid)->where('batch_number', $number)->exists()) {
                throw new \RuntimeException("This product already has a lot {$number}.");
            }
            $made = Batch::create([
                'company_uuid'        => session('company'), 'created_by_uuid' => session('user'), 'product_uuid' => $batch->product_uuid, 'variant_uuid' => $batch->variant_uuid, 'batch_number' => $number, 'quantity' => 0,
                'manufacture_date_at' => $batch->manufacture_date_at, 'expiry_date_at' => $new['expiry_date_at'] ?? $batch->expiry_date_at, 'supplier_lot' => $new['supplier_lot'] ?? $batch->supplier_lot, 'status' => $batch->status, 'status_reason' => $batch->status_reason, 'meta' => ['split_from' => $batch->uuid],
            ]);
            self::shift($row, $made, $units, 'Lot split');
            self::log($batch, 'Lot Split', 'split', null, ['units' => $units, 'into' => $number]);
            self::log($made, 'Lot Created By A Split', 'split', null, ['units' => $units, 'from' => $batch->batch_number]);

            return $made;
        });
    }

    /** Move units from one row to the same place under another lot, as a pair of movements. */
    private static function shift(Inventory $row, Batch $to, int $units, string $reason): void
    {
        $pair = ['pair_uuid' => (string) Str::uuid(), 'reason' => $reason];
        $held = $units === (int) $row->quantity ? (int) $row->reserved_quantity : 0;
        if ($held > 0) {
            // everything goes, so what was set aside goes with it
            throw new \RuntimeException("{$held} of these units are reserved. Release the hold first, then give them the lot.");
        }
        StockControl::change($row, -$units, 'moved', $pair);
        $onto = StockControl::place(['product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'bin_location_uuid' => $row->bin_location_uuid, 'batch_uuid' => $to->uuid, 'lot_number' => $to->batch_number, 'status' => $row->status], ['expiry_date_at' => $to->expiry_date_at, 'unit_cost' => $row->unit_cost, 'received_at' => $row->received_at]);
        StockControl::change($onto, $units, 'moved', $pair);
        Batch::where('uuid', $to->uuid)->update(['quantity' => DB::raw('COALESCE(quantity, 0) + ' . $units)]);
        if ($row->batch_uuid) {
            Batch::where('uuid', $row->batch_uuid)->update(['quantity' => DB::raw("CASE WHEN COALESCE(quantity, 0) > {$units} THEN quantity - {$units} ELSE 0 END")]);
        }
    }

    /** Dates and the supplier's number. A new expiry reaches every row of the lot. */
    public static function edit(Batch $batch, array $values): Batch
    {
        return DB::transaction(function () use ($batch, $values) {
            $values = array_intersect_key($values, array_flip(['expiry_date_at', 'manufacture_date_at', 'supplier_lot']));
            $was    = array_intersect_key($batch->getAttributes(), $values);
            if (!empty($values['expiry_date_at']) && !empty($values['manufacture_date_at'] ?? $batch->manufacture_date_at) && Carbon::parse($values['expiry_date_at'])->lt(Carbon::parse($values['manufacture_date_at'] ?? $batch->manufacture_date_at)->startOfDay())) {
                throw new \RuntimeException('It cannot expire before it was made.');
            }
            $batch->fill($values)->save();
            if (array_key_exists('expiry_date_at', $values)) {
                self::rows($batch)->get()->each(fn ($row) => $row->update(['expiry_date_at' => $values['expiry_date_at']]));
            }
            $batch->logAuditEvent(AuditEventType::LOT, 'Lot Details Changed', 'edit', null, [], $was, $values);

            return $batch->refresh();
        });
    }

    /* ── Quality control ──────────────────────────────────────────────── */

    /** The checks to start from: what was looked at last time for this product, else for its category, else the general ones. */
    public static function template(Product $product): array
    {
        $last = LotInspection::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->where('status', 'posted')->orderByDesc('id')->first()
            ?? ($product->category_uuid ? LotInspection::where('company_uuid', session('company'))->where('status', 'posted')->whereHas('product', fn ($query) => $query->where('category_uuid', $product->category_uuid))->orderByDesc('id')->first() : null);
        $names = collect((array) $last?->checks)->pluck('name')->filter();

        return ['from' => $last ? ($last->product_uuid === $product->uuid ? 'product' : 'category') : 'general', 'checks' => $names->isEmpty() ? null : $names->map(fn ($name) => ['name' => $name, 'result' => null, 'note' => null])->values()->all()];
    }

    /** What posting an inspection would write, and why it cannot, when it cannot. */
    public static function inspectionWrites(Inventory $row, array $with): array
    {
        $held     = (int) $row->quantity;
        $release  = match ($with['decision'] ?? null) {
            'release' => $held,
            'partial' => max(0, (int) ($with['released'] ?? 0)),
            default   => 0,
        };
        $reject   = in_array($with['decision'] ?? null, ['partial', 'reject']) ? $held - $release : 0;
        $bin      = !empty($with['release_to']) ? Locations::find($with['release_to'], $row->warehouse_uuid) : null;
        $lot      = StockControl::lot($row);
        $writes   = [];
        if ($release > 0) {
            $there    = (int) Inventory::where('warehouse_uuid', $row->warehouse_uuid)->where('product_uuid', $row->product_uuid)->where('bin_location_uuid', $bin?->uuid)->where('batch_uuid', $row->batch_uuid)->whereIn('status', StockControl::USABLE)->sum('quantity');
            $writes[] = ['kind' => 'release', 'location' => $row->binLocation?->bin_number, 'lot' => $lot, 'change' => -$release, 'balance' => $held - $release];
            $writes[] = ['kind' => 'release', 'location' => $bin?->bin_number, 'lot' => $lot, 'change' => $release, 'balance' => $there + $release];
        }
        if ($reject > 0) {
            $off      = ($with['reject_to'] ?? 'return') === 'write_off';
            $writes[] = ['kind' => 'reject', 'location' => $row->binLocation?->bin_number, 'lot' => $lot, 'change' => $off ? -$reject : 0, 'held' => $off ? 0 : $reject, 'balance' => $off ? 0 : $reject];
        }

        return ['release' => $release, 'reject' => $reject, 'writes' => $writes, 'bin' => $bin, 'refusal' => match (true) {
            empty($with['decision'])                                                                                                    => 'Choose what to do with the units.',
            $with['decision'] === 'partial' && ($release < 1 || $release >= $held)                                                      => 'Enter between 1 and ' . ($held - 1) . ' to release, or release or reject them all.',
            !empty($with['release_to']) && !$bin                                                                                        => 'That location is not in this warehouse.',
            $bin && ($why = Locations::stop($bin, 'putaway')) !== null                                                                  => $why,
            $release > 0 && $row->batch_uuid && in_array(Batch::where('uuid', $row->batch_uuid)->value('status'), ['hold', 'recalled']) => 'The whole lot is on hold or recalled. Change the lot first.',
            (int) $row->reserved_quantity > 0                                                                                           => "{$row->reserved_quantity} of these are reserved. Release the hold first.",
            default                                                                                                                     => null,
        }];
    }

    /**
     * Put some of a row in quality control: the units leave available and wait in the queue.
     * The ledger gets a pair, off the row and onto the one that holds them.
     */
    public static function quarantine(Inventory $row, int $units, ?string $reason, ?string $to = null): Inventory
    {
        return DB::transaction(function () use ($row, $units, $reason, $to) {
            $row = Inventory::where('uuid', $row->uuid)->lockForUpdate()->firstOrFail();
            if (!in_array($row->status, StockControl::USABLE)) {
                throw new \RuntimeException('These units are in quality control already.');
            }
            if ($units < 1 || $units > (int) $row->available_quantity) {
                throw new \RuntimeException($row->available_quantity > 0 ? "Enter between 1 and {$row->available_quantity}. Reserved units have to be released first." : 'None of these are free. Release what is reserved first.');
            }
            if (!trim((string) $reason)) {
                throw new \RuntimeException('Say why, so whoever finds the units held can tell.');
            }
            $bin = $to ? Locations::find($to, $row->warehouse_uuid) : $row->binLocation;
            if ($to && !$bin) {
                throw new \RuntimeException('That location is not in this warehouse.');
            }
            if ($bin && $bin->uuid !== $row->bin_location_uuid && ($why = Locations::stop($bin, 'putaway'))) {
                throw new \RuntimeException($why);
            }
            $ref  = ['pair_uuid' => (string) Str::uuid(), 'reason' => $reason];
            $kept = StockControl::place(['product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'bin_location_uuid' => $bin?->uuid, 'batch_uuid' => $row->batch_uuid, 'lot_number' => $row->lot_number, 'serial_number' => $row->serial_number, 'status' => StockControl::HELD], ['expiry_date_at' => $row->expiry_date_at, 'unit_cost' => $row->unit_cost, 'received_at' => $row->received_at]);
            StockControl::change($row, -$units, 'moved', $ref);
            StockControl::change($kept, $units, 'moved', $ref);
            $kept->meta = array_merge((array) $kept->meta, ['held_for' => $reason]);
            $kept->save();
            if ($row->batch_uuid && ($batch = Batch::where('uuid', $row->batch_uuid)->first())) {
                self::log($batch, 'Units Quarantined', 'held_units', $reason, ['units' => $units]);
            }

            return $kept;
        });
    }

    /** Keep an inspection that is not finished, or post it. */
    public static function inspect(Inventory $row, array $with, bool $post): LotInspection
    {
        return DB::transaction(function () use ($row, $with, $post) {
            $row = Inventory::where('uuid', $row->uuid)->lockForUpdate()->firstOrFail();
            if ($row->status !== StockControl::HELD) {
                throw new \RuntimeException('These units are no longer in quality control.');
            }
            $look = LotInspection::where('inventory_uuid', $row->uuid)->where('status', 'inspecting')->first() ?? new LotInspection(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'inventory_uuid' => $row->uuid, 'status' => 'inspecting']);
            $look->fill(['batch_uuid' => $row->batch_uuid, 'product_uuid' => $row->product_uuid, 'quantity' => (int) $row->quantity] + array_intersect_key($with, array_flip(['checks', 'sample', 'failed', 'decision', 'note', 'reject_to'])));
            $look->release_to_uuid = !empty($with['release_to']) ? Locations::find($with['release_to'], $row->warehouse_uuid)?->uuid : null;
            $look->meta            = array_merge((array) $look->meta, ['released' => $with['released'] ?? null]);
            if ((int) $look->failed > (int) $look->sample) {
                throw new \RuntimeException("{$look->failed} failed is more than the sample of " . (int) $look->sample . '.');
            }
            $look->save();
            if (!$post) {
                return $look;
            }
            $plan = self::inspectionWrites($row, $with);
            if ($plan['refusal']) {
                throw new \RuntimeException($plan['refusal']);
            }
            $ref = ['pair_uuid' => (string) Str::uuid(), 'reason' => 'QC release', 'inspection' => $look->public_id];
            if ($plan['release'] > 0) {
                StockControl::change($row, -$plan['release'], 'moved', $ref);
                $onto = StockControl::place(['product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'bin_location_uuid' => $plan['bin']?->uuid, 'batch_uuid' => $row->batch_uuid, 'lot_number' => $row->lot_number], ['expiry_date_at' => $row->expiry_date_at, 'unit_cost' => $row->unit_cost, 'received_at' => $row->received_at]);
                StockControl::change($onto, $plan['release'], 'moved', $ref);
            }
            if ($plan['reject'] > 0 && ($with['reject_to'] ?? 'return') === 'write_off') {
                StockAdjustments::make(['inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'variant_uuid' => $row->variant_uuid, 'reason' => 'Rejected by quality control', 'reason_code' => 'Damaged', 'note' => $with['note'] ?? "Inspection {$look->public_id}", 'reference' => $look->public_id], 'damage', $plan['reject'], $row->product);
            } elseif ($plan['reject'] > 0) {
                $row->meta = array_merge((array) $row->meta, ['return_to_supplier' => ['units' => $plan['reject'], 'inspection' => $look->public_id, 'at' => now()->toIso8601String()]]);
                $row->save();
            }
            $look->fill(['status' => 'posted', 'released' => $plan['release'], 'rejected' => $plan['reject'], 'posted_by_uuid' => session('user'), 'posted_at' => now()])->save();
            if ($row->batch_uuid && ($batch = Batch::where('uuid', $row->batch_uuid)->first())) {
                self::log($batch, 'Inspection Posted', 'inspected', $with['note'] ?? null, ['released' => $plan['release'], 'rejected' => $plan['reject'], 'sample' => $look->sample, 'failed' => $look->failed]);
                if ($plan['release'] > 0 && $batch->status === 'quarantine') {
                    // the lot passed: it may be picked again, and its other units wait for their own inspection
                    self::rows($batch)->where('status', StockControl::HELD)->get()->each(fn ($other) => $other->fill(['meta' => array_diff_key((array) $other->meta, ['held_by_lot' => 1])])->save());
                    $batch->fill(['status' => 'released', 'status_reason' => null])->save();
                }
            }

            return $look;
        });
    }

    /* ── Where a lot went ─────────────────────────────────────────────── */

    /** Every movement that carried the lot. */
    public static function ledger(Batch $batch)
    {
        return ProductTimeline::ledger(Product::withTrashed()->where('uuid', $batch->product_uuid)->firstOrFail())->where(fn ($query) => $query->where('t.batch_uuid', $batch->uuid)->orWhere(fn ($loose) => $loose->whereNull('t.batch_uuid')->where('t.lot_number', $batch->batch_number)));
    }

    /** What came in, went out and was counted off, from the ledger. */
    public static function figures(Batch $batch): array
    {
        $sums = self::ledger($batch)->whereNotIn('t.transaction_type', ['reserved', 'released', 'moved', 'put_away'])->groupBy('t.transaction_type')->selectRaw('t.transaction_type as type, sum(t.quantity) as units, count(*) as movements')->get()->keyBy('type');
        $of   = fn (array $types, string $what = 'units') => (int) $sums->only($types)->sum($what);
        $in   = ProductTimeline::GROUPS['receipts'];
        $out  = ProductTimeline::GROUPS['fulfilment'];
        $over = ['transferred', 'transfer_in', 'transfer_out', 'transfer_cancelled'];
        $rest = $sums->keys()->diff([...$in, ...$out, ...$over])->values()->all();

        return [
            'received'    => ['units' => $of($in), 'movements' => $of($in, 'movements')], 'fulfilled' => ['units' => abs($of($out)), 'movements' => $of($out, 'movements')],
            'adjusted'    => ['units' => $of($rest), 'movements' => $of($rest, 'movements')], 'transferred' => ['units' => -1 * $of($over), 'movements' => $of($over, 'movements')],
            'on_hand'     => (int) self::rows($batch)->sum('quantity'),
        ];
    }

    /**
     * The whole path of a lot: who it came from, where it is, what was counted off, which
     * transfers took it, and who received it.
     */
    public static function trace(Batch $batch): array
    {
        $moves = ProductTimeline::movements(self::ledger($batch)->whereNotIn('t.transaction_type', ['reserved', 'released', 'moved', 'put_away']), 5000);
        $link  = fn ($move, string $kind) => ($move['link']['kind'] ?? null) === $kind;
        $group = fn (Collection $rows) => $rows->groupBy(fn ($move) => $move['reference'] ?? '')->map(fn ($set, $reference) => ['reference' => $reference ?: null, 'link' => $set->first()['link'], 'units' => abs((int) $set->sum('quantity')), 'at' => $set->first()['at'], 'movements' => $set->count(), 'warehouse' => $set->first()['warehouse']])->values();
        $in    = $moves->filter(fn ($move) => $move['group'] === 'receipts');
        $out   = $moves->filter(fn ($move) => $move['group'] === 'fulfilment');
        $sent  = $moves->filter(fn ($move) => $move['group'] === 'transfers' && $move['quantity'] < 0);
        $off   = $moves->filter(fn ($move) => $move['group'] === 'adjustments');

        $orders = DB::table('pallet_sales_orders as o')->leftJoin('contacts as c', 'c.uuid', '=', 'o.customer_uuid')->whereIn('o.public_id', $out->filter(fn ($move) => $link($move, 'sales-order'))->pluck('link.id')->unique())->where('o.company_uuid', session('company'))
            ->get(['o.public_id', 'o.uuid', 'o.order_number', 'o.status', 'o.meta', 'c.name as customer', 'c.email', 'c.phone'])->keyBy('public_id');
        $transfers = DB::table('pallet_stock_transfers as t')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.to_warehouse_uuid')->whereIn('t.public_id', $sent->pluck('link.id')->filter()->unique())->get(['t.public_id', 'w.name as to'])->keyBy('public_id');
        $suppliers = DB::table('pallet_purchase_orders as o')->leftJoin('vendors as s', 's.uuid', '=', 'o.supplier_uuid')->whereIn('o.public_id', $in->filter(fn ($move) => $link($move, 'purchase-order'))->pluck('link.id')->unique())->pluck('s.name', 'o.public_id');

        return [
            'supplier'  => $suppliers->filter()->first(), 'receipts' => $group($in),
            'places'    => self::rows($batch)->where('quantity', '>', 0)->get()->map(fn ($row) => ['warehouse' => $row->warehouse?->name, 'warehouse_id' => $row->warehouse?->public_id, 'warehouse_uuid' => $row->warehouse_uuid, 'location' => $row->binLocation?->bin_number, 'units' => (int) $row->quantity, 'status' => $row->status])->values(),
            'counted'   => $group($off->filter(fn ($move) => $move['quantity'] < 0)), 'found' => (int) $off->filter(fn ($move) => $move['quantity'] > 0)->sum('quantity'),
            'transfers' => $group($sent)->map(fn ($row) => $row + ['to' => $transfers->get($row['link']['id'] ?? '')?->to])->values(),
            'orders'    => $group($out->filter(fn ($move) => $link($move, 'sales-order')))->map(function ($row) use ($orders) {
                $order = $orders->get($row['link']['id']);

                return $row + ['customer' => $order?->customer, 'email' => $order?->email, 'phone' => $order?->phone, 'status' => $order?->status, 'delivery' => data_get(json_decode($order?->meta ?? 'null', true), 'fleetops_order')];
            })->values(),
            'unknown'    => ['units' => abs((int) $out->reject(fn ($move) => $link($move, 'sales-order'))->sum('quantity')), 'movements' => $out->reject(fn ($move) => $link($move, 'sales-order'))->count()],
            'untagged'   => self::untagged($batch)->map(fn ($row) => ['uuid' => $row->uuid, 'warehouse' => $row->warehouse?->name, 'warehouse_uuid' => $row->warehouse_uuid, 'location' => $row->binLocation?->bin_number, 'units' => (int) $row->quantity])->values(),
            'warehouses' => Warehouse::whereIn('uuid', $moves->pluck('warehouse')->isEmpty() ? [] : StockTransaction::where('batch_uuid', $batch->uuid)->distinct()->pluck('destination_uuid')->concat(self::untagged($batch)->pluck('warehouse_uuid'))->unique())->get()->map(fn ($warehouse) => ['uuid' => $warehouse->uuid, 'name' => $warehouse->name, 'point' => Warehouses::point($warehouse)])->values(),
            'relatives'  => Batch::where('company_uuid', session('company'))->where(fn ($query) => $query->where('meta->split_from', $batch->uuid)->orWhere('uuid', data_get($batch->meta, 'split_from') ?? ''))->get()
                ->map(fn ($lot) => ['id' => $lot->public_id, 'number' => $lot->batch_number, 'is_parent' => $lot->uuid === data_get($batch->meta, 'split_from'), 'status' => self::statusOf($lot), 'units' => (int) self::rows($lot)->sum('quantity')])->values(),
            'figures'    => self::figures($batch),
        ];
    }
}
