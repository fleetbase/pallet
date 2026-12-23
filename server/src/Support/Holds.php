<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Units kept for somebody. Both kinds of hold take units out of available. The only
 * difference between them is in `giveWay()`: a soft hold makes room when something firm
 * needs the units and nothing else is free; a hard one never does.
 */
class Holds
{
    public const STATES = ['active', 'expiring', 'stale', 'allocated', 'released', 'fulfilled'];
    /** Picking is over or was given up: nothing is pinned by these lists any more. */
    public const CLOSED_LISTS = ['completed', 'cancelled', 'canceled', 'picked', 'packed', 'shipped'];

    /* ── Soft and hard ────────────────────────────────────────────────── */

    /** Lets soft holds go, newest first, until `$need` units are free again. Returns how many that freed. */
    public static function giveWay(string $product, ?string $variant, string $warehouse, int $need, string $for): int
    {
        $freed = 0;
        foreach (self::soft($product, $variant, $warehouse)->orderByDesc('id')->lockForUpdate()->get() as $hold) {
            if ($freed >= $need) {
                break;
            }
            $take = min($need - $freed, (int) $hold->quantity);
            self::release($hold, $take, "Gave way to {$for}");
            $freed += $take;
        }

        return $freed;
    }

    /** Units that would make room. */
    public static function couldGive(string $product, ?string $variant, string $warehouse): int
    {
        return (int) self::soft($product, $variant, $warehouse)->sum('quantity');
    }

    protected static function soft(string $product, ?string $variant, string $warehouse)
    {
        return InventoryReservation::where('company_uuid', session('company'))->where('product_uuid', $product)->where('variant_uuid', $variant)->where('warehouse_uuid', $warehouse)
            ->where('status', 'active')->where('type', 'soft')->whereNull('allocated_at')->whereNull('pick_list_uuid');
    }

    /* ── Taking and letting go ────────────────────────────────────────── */

    /** Put units of one row aside, with the movement that says so. */
    public static function reserve(Inventory $row, int $units, array $meta = []): void
    {
        if ($units <= 0 || $units > (int) $row->available_quantity) {
            $name = $row->product?->name ?? 'this stock';
            throw new \RuntimeException("Only {$row->available_quantity} of {$name} are free there.");
        }
        $row->reserved_quantity += $units;
        $row->syncAvailableQuantity();
        $row->save();
        $row->recordStockTransaction('reserved', $units, $meta);
    }

    /**
     * Let a hold go, all of it or part. Units return to available only if the row still has
     * them set aside for it: an old hold can outlive what it reserved.
     *
     * @return array{units: int, freed: int, left: int}
     */
    public static function release(InventoryReservation $hold, ?int $units = null, ?string $reason = null): array
    {
        return DB::transaction(function () use ($hold, $units, $reason) {
            $hold = InventoryReservation::whereKey($hold->getKey())->lockForUpdate()->firstOrFail();
            if ($hold->status !== 'active') {
                throw new \RuntimeException('This hold was already ' . $hold->status . '.');
            }
            $units ??= (int) $hold->quantity;
            if ($units < 1 || $units > (int) $hold->quantity) {
                throw new \RuntimeException("Enter between 1 and {$hold->quantity}.");
            }
            $row   = $hold->inventory_uuid ? Inventory::where('uuid', $hold->inventory_uuid)->lockForUpdate()->first() : null;
            $freed = $row ? min($units, self::backing($hold, $row)) : 0;
            if ($freed > 0) {
                $row->reserved_quantity -= $freed;
                $row->syncAvailableQuantity();
                $row->save();
                $row->recordStockTransaction('released', $freed, self::reference($hold) + ['reason' => $reason, 'available_after' => (int) $row->available_quantity]);
            }
            $left = (int) $hold->quantity - $units;
            if ($hold->pick_list_uuid) {
                self::unpin($hold, $units);
            }
            if ($left > 0) {
                $hold->quantity = $left;
            } else {
                $hold->fill(['status' => 'released', 'released_at' => now(), 'released_by_uuid' => session('user'), 'release_reason' => $reason]);
            }
            $hold->save();
            $hold->logAuditEvent(AuditEventType::RESERVATION, $left > 0 ? 'Hold Reduced' : 'Hold Released', 'released', $reason, ['units' => $units, 'freed' => $freed, 'left' => $left]);

            return ['units' => $units, 'freed' => $freed, 'left' => $left];
        });
    }

    /** Why nobody lets this one go by hand: the transfer or adjustment it belongs to still needs it. */
    public static function owned(InventoryReservation $hold): ?string
    {
        if ($hold->stock_transfer_uuid && ($transfer = StockTransfer::withOnly([])->where('uuid', $hold->stock_transfer_uuid)->where('status', 'approved')->first())) {
            return "{$transfer->transfer_number} is waiting to ship these units. Cancel the transfer to free them.";
        }
        if (($uuid = data_get($hold->meta, 'adjustment_uuid')) && ($adjustment = StockAdjustment::where('uuid', $uuid)->where('status', 'pending')->first())) {
            return "{$adjustment->number} is waiting for approval and keeps these units until then.";
        }

        return null;
    }

    /**
     * Units the row really keeps for this hold: what it has reserved, less what other holds
     * on it claim. When they claim more than there is, a stale hold is the one left without.
     */
    public static function backing(InventoryReservation $hold, ?Inventory $row = null): int
    {
        $row ??= $hold->inventory;
        if (!$row) {
            return 0;
        }
        $others = InventoryReservation::with('salesOrder')->where('inventory_uuid', $row->uuid)->where('status', 'active')->where('uuid', '!=', $hold->uuid)->get();
        $others = (int) (self::state($hold) === 'stale' ? $others : $others->reject(fn ($other) => self::state($other) === 'stale'))->sum('quantity');

        return max(0, min((int) $hold->quantity, (int) $row->reserved_quantity - $others));
    }

    /** Take units off the open line a hold was put on. */
    protected static function unpin(InventoryReservation $hold, int $units): void
    {
        $line = PickListItem::where('pick_list_uuid', $hold->pick_list_uuid)->where('inventory_uuid', $hold->inventory_uuid)->whereNull('picked_at')->where('meta->reservation_uuid', $hold->uuid)->lockForUpdate()->first();
        if (!$line) {
            return;
        }
        $left = (int) $line->quantity_requested - $units;
        $left > 0 ? $line->update(['quantity_requested' => $left]) : $line->delete();
    }

    public static function reference(InventoryReservation $hold): array
    {
        return array_filter(['reservation_uuid' => $hold->uuid, 'reservation' => $hold->number ?: $hold->public_id, 'sales_order_uuid' => $hold->sales_order_uuid, 'transfer_uuid' => $hold->stock_transfer_uuid]);
    }

    /* ── Holding ──────────────────────────────────────────────────────── */

    /** The rows a hold would take, in the order the warehouse picks them. */
    public static function rows(string $product, ?string $variant, string $warehouse, ?string $batch = null, bool $lock = false)
    {
        $query = Inventory::where('company_uuid', session('company'))->where('product_uuid', $product)->where('variant_uuid', $variant)->where('warehouse_uuid', $warehouse)
            ->whereIn('status', StockControl::USABLE)->where('available_quantity', '>', 0)
            ->when($batch, fn ($where) => $where->where('batch_uuid', $batch))
            ->tap(fn ($where) => Locations::allowing($where, 'picking'))
            ->tap(fn ($where) => Lots::order($where, $product, $warehouse));

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * Keep units. They are taken from the first rows that have them, one reservation per
     * row, so each can be let go or picked on its own.
     *
     * @return array<int, InventoryReservation>
     */
    public static function hold(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $need = (int) $data['quantity'];
            $rows = self::rows($data['product_uuid'], $data['variant_uuid'] ?? null, $data['warehouse_uuid'], $data['batch_uuid'] ?? null, true);
            $free = (int) $rows->sum('available_quantity');
            if ($free < $need && ($data['type'] ?? 'hard') === 'hard' && empty($data['batch_uuid'])) {
                $free += self::giveWay($data['product_uuid'], $data['variant_uuid'] ?? null, $data['warehouse_uuid'], $need - $free, $data['label'] ?? 'a hard hold');
                $rows = self::rows($data['product_uuid'], $data['variant_uuid'] ?? null, $data['warehouse_uuid'], null, true);
            }
            if ($free < $need) {
                throw new \RuntimeException("Only {$free} are free to hold.");
            }
            $made = [];
            foreach ($rows as $row) {
                if ($need <= 0) {
                    break;
                }
                $take   = min($need, (int) $row->available_quantity);
                $hold   = InventoryReservation::create(array_merge(array_intersect_key($data, array_flip(['sales_order_uuid', 'customer_uuid', 'customer_type', 'held_for', 'note', 'expires_at', 'stock_transfer_uuid'])), [
                    'company_uuid'   => session('company'), 'created_by_uuid' => session('user'), 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid,
                    'warehouse_uuid' => $row->warehouse_uuid, 'batch_uuid' => $data['batch_uuid'] ?? null, 'quantity' => $take, 'status' => 'active', 'type' => $data['type'] ?? 'hard',
                    'meta'           => array_filter(['source' => 'pallet', 'never_expires' => empty($data['expires_at'])] + (array) ($data['meta'] ?? [])),
                ]));
                self::reserve($row, $take, self::reference($hold) + ['reason' => $data['note'] ?? null]);
                $hold->logAuditEvent(AuditEventType::RESERVATION, 'Hold Created', 'created', $data['note'] ?? null, ['units' => $take, 'type' => $hold->type, 'expires_at' => $hold->expires_at?->toIso8601String()]);
                $made[] = $hold;
                $need -= $take;
            }

            return $made;
        });
    }

    public static function nextNumber(?string $company): string
    {
        $last = (int) substr((string) InventoryReservation::withTrashed()->where('company_uuid', $company)->whereNotNull('number')->orderByRaw('length(number) desc')->orderByDesc('number')->value('number'), 4);

        return 'RES-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /* ── States ───────────────────────────────────────────────────────── */

    /** Holds that end at a time. One that is on an open pick list does not: its picker is already sent for those units. */
    public static function ending($query)
    {
        return $query->where('pallet_inventory_reservations.status', 'active')->whereNotNull('expires_at')->whereDoesntHave('pickList', fn ($list) => $list->whereNotIn('status', self::CLOSED_LISTS))->orderBy('expires_at');
    }

    /** Keep the holds that are in one state. Every hold is in exactly one, but `expiring` is part of `active`. */
    public static function only($query, ?string $state)
    {
        $table = 'pallet_inventory_reservations';
        $over  = fn ($where) => $where->selectRaw('1')->from('pallet_sales_orders as o')->whereColumn('o.uuid', "{$table}.sales_order_uuid")->where(fn ($order) => $order->whereIn('o.status', SalesOrder::ENDED)->orWhereNotNull('o.deleted_at'));
        $lists = fn ($where) => $where->selectRaw('1')->from('pallet_pick_lists as l')->whereColumn('l.uuid', "{$table}.pick_list_uuid")->whereNull('l.deleted_at')->whereNotIn('l.status', self::CLOSED_LISTS);

        return match ($state) {
            'released', 'fulfilled' => $query->where("{$table}.status", $state),
            'stale'                 => $query->where("{$table}.status", 'active')->whereExists($over),
            'allocated'             => $query->where("{$table}.status", 'active')->whereNotExists($over)->whereExists($lists),
            'active'                => $query->where("{$table}.status", 'active')->whereNotExists($over)->whereNotExists($lists),
            'expiring'              => $query->where("{$table}.status", 'active')->whereNotExists($over)->whereNotExists($lists)->whereNotNull("{$table}.expires_at")->where("{$table}.expires_at", '<=', now()->addDay()),
            default                 => $query,
        };
    }

    public static function state(InventoryReservation $hold): string
    {
        if ($hold->status !== 'active') {
            return $hold->status;
        }
        if ($hold->sales_order_uuid && (!$hold->salesOrder || in_array($hold->salesOrder->status, SalesOrder::ENDED))) {
            return 'stale';
        }
        if ($hold->pickList && !in_array($hold->pickList->status, self::CLOSED_LISTS)) {
            return 'allocated';
        }

        return $hold->expires_at && $hold->expires_at->lte(now()->addDay()) ? 'expiring' : 'active';
    }

    /* ── Onto a pick list ─────────────────────────────────────────────── */

    /**
     * Pin a hold to the rows its units will be picked from and put them on a pick list. The
     * units stay reserved throughout; the hold moves row with them.
     *
     * @param array<int, array{inventory: string, quantity: int}> $from
     */
    public static function allocate(InventoryReservation $hold, array $from, array $options = []): PickList
    {
        return DB::transaction(function () use ($hold, $from, $options) {
            $hold  = InventoryReservation::whereKey($hold->getKey())->lockForUpdate()->firstOrFail();
            $state = self::state($hold);
            if (!in_array($state, ['active', 'expiring'])) {
                throw new \RuntimeException($state === 'stale' ? 'Its order is over, so there is nothing to pick. Release it instead.' : "A hold that is {$state} cannot be allocated.");
            }
            $from  = array_values(array_filter($from, fn ($line) => (int) ($line['quantity'] ?? 0) > 0));
            $total = array_sum(array_map(fn ($line) => (int) $line['quantity'], $from));
            if ($total !== (int) $hold->quantity) {
                throw new \RuntimeException("The hold is for {$hold->quantity}; {$total} are allocated.");
            }
            $home = Inventory::where('uuid', $hold->inventory_uuid)->lockForUpdate()->first();
            if (!$home || self::backing($hold, $home) < (int) $hold->quantity) {
                throw new \RuntimeException('The stock this hold was for is no longer set aside. Release it and hold the units again.');
            }
            $order = $hold->sales_order_uuid ? SalesOrder::with('items')->where('uuid', $hold->sales_order_uuid)->first() : null;
            $list  = self::pickList($hold, $order, $options);

            // Give the units back on their own row first, then set them aside where they will be picked.
            $home->reserved_quantity -= (int) $hold->quantity;
            $home->syncAvailableQuantity();
            $home->save();
            $sequence = (int) PickListItem::where('pick_list_uuid', $list->uuid)->max('sequence_number');
            foreach ($from as $index => $line) {
                $row = Inventory::where('company_uuid', session('company'))->where('uuid', $line['inventory'])->lockForUpdate()->first();
                if (!$row || $row->product_uuid !== $hold->product_uuid || $row->variant_uuid !== $hold->variant_uuid || $row->warehouse_uuid !== $hold->warehouse_uuid || !in_array($row->status, StockControl::USABLE)) {
                    throw new \RuntimeException('One of those rows cannot be used for this hold. Look again before allocating.');
                }
                $units = (int) $line['quantity'];
                if ($units > (int) $row->available_quantity) {
                    throw new \RuntimeException("Only {$row->available_quantity} are free at " . ($row->binLocation?->bin_number ?? 'that row') . '.');
                }
                $row->reserved_quantity += $units;
                $row->syncAvailableQuantity();
                $row->save();
                $pinned = $index === 0 ? $hold : $hold->replicate(['uuid', 'public_id', 'number', 'id']);
                $pinned->fill(['inventory_uuid' => $row->uuid, 'batch_uuid' => $row->batch_uuid, 'quantity' => $units, 'pick_list_uuid' => $list->uuid, 'allocated_at' => now()])->save();
                if ($row->uuid !== $home->uuid) {
                    $home->recordStockTransaction('released', $units, self::reference($pinned) + ['reason' => 'Allocated elsewhere']);
                    $row->recordStockTransaction('reserved', $units, self::reference($pinned) + ['reason' => 'Allocated']);
                }
                PickListItem::create([
                    'company_uuid'          => session('company'), 'pick_list_uuid' => $list->uuid, 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'bin_location_uuid' => $row->bin_location_uuid,
                    'sales_order_item_uuid' => $order?->items->first(fn ($item) => $item->product_uuid === $row->product_uuid && $item->variant_uuid === $row->variant_uuid)?->uuid,
                    'quantity_requested'    => $units, 'sequence_number' => ++$sequence, 'lot_number' => StockControl::lot($row), 'status' => 'pending', 'meta' => ['reservation_uuid' => $pinned->uuid],
                ]);
                $pinned->logAuditEvent(AuditEventType::RESERVATION, 'Hold Allocated', 'allocated', null, ['units' => $units, 'pick_list' => $list->pick_list_number, 'location' => $row->binLocation?->bin_number]);
            }

            return $list;
        });
    }

    protected static function pickList(InventoryReservation $hold, ?SalesOrder $order, array $options): PickList
    {
        if (!empty($options['pick_list'])) {
            $list = self::openLists($hold)->first(fn ($list) => in_array($options['pick_list'], [$list->uuid, $list->public_id]));
            if (!$list) {
                throw new \RuntimeException('That pick list is no longer open. Choose another, or start a new one.');
            }

            return $list;
        }

        return PickList::create([
            'company_uuid' => session('company'), 'warehouse_uuid' => $hold->warehouse_uuid, 'sales_order_uuid' => $order?->uuid, 'type' => 'discrete', 'priority' => 5, 'status' => 'pending',
            'meta'         => array_filter(['pick_by' => $options['pick_by'] ?? null, 'from' => 'reservation']),
        ]);
    }

    /** Open lists at the hold's warehouse it can be added to: its own order's, or ones for no order. */
    public static function openLists(InventoryReservation $hold)
    {
        return PickList::where('company_uuid', session('company'))->where('warehouse_uuid', $hold->warehouse_uuid)->whereIn('status', ['pending', 'released', 'assigned'])
            ->where(fn ($query) => $query->whereNull('sales_order_uuid')->when($hold->sales_order_uuid, fn ($where, $order) => $where->orWhere('sales_order_uuid', $order)))
            ->orderByDesc('created_at')->limit(50)->get();
    }

    /* ── The expiry job ───────────────────────────────────────────────── */

    private const RUN = 'pallet:reservation-sweep';

    public static function ran(int $released, int $failed): void
    {
        Cache::put(self::RUN, ['at' => now()->toIso8601String(), 'released' => $released, 'failed' => $failed], now()->addDays(7));
    }

    /** When the job last ran, if it has in the last week. */
    public static function lastRun(): ?array
    {
        return Cache::get(self::RUN);
    }

    /** The lot a hold is on, or the one its row carries. */
    public static function lotOf(InventoryReservation $hold): ?array
    {
        $batch = $hold->batch_uuid ? Batch::where('uuid', $hold->batch_uuid)->first() : $hold->inventory?->batch;

        return $batch ? ['id' => $batch->public_id, 'number' => $batch->batch_number] : ($hold->inventory?->lot_number ? ['id' => null, 'number' => $hold->inventory->lot_number] : null);
    }
}
