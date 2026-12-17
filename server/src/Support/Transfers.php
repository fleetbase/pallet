<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductWarehouseSetting;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\StockTransferItem;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock on its way between two warehouses: a draft is approved, which sets the units
 * aside; they are picked, shipped, received, and any difference is settled before the
 * transfer closes. Units are always in one place: at the source, in transit, or at the
 * destination. What was lost on the way is written off with an adjustment.
 */
class Transfers
{
    public const STATES = ['draft', 'pending', 'approved', 'in_transit', 'discrepancy', 'completed', 'cancelled'];
    public const TYPES  = ['standard', 'replenishment', 'emergency'];
    /** What can be done about each kind of difference, the usual answer first. */
    public const ANSWERS = [
        'short'   => ['loss', 'return', 'open', 'claim'],
        'over'    => ['correct', 'found', 'back'],
        'damaged' => ['quarantine', 'write_off', 'supplier'],
        'old'     => ['link', 'receive', 'loss'],
    ];

    /* ── States ───────────────────────────────────────────────────────── */

    /**
     * Keep the transfers in one state. A completed one that received less than it shipped,
     * with nobody having said what became of the rest, is a discrepancy too: transfers made
     * before receiving could record a difference ended that way.
     */
    public static function only($query, ?string $state)
    {
        $table = 'pallet_stock_transfers';
        $short = fn ($where) => $where->selectRaw('1')->from('pallet_stock_transfer_items as i')->whereColumn('i.stock_transfer_uuid', "{$table}.uuid")->whereNull('i.deleted_at')->whereRaw('coalesce(i.quantity_received, 0) < coalesce(i.quantity_shipped, i.quantity)');
        $old   = fn ($where) => $where->where("{$table}.status", 'completed')->whereNull("{$table}.meta->resolution")->whereExists($short);

        return match (true) {
            $state === 'discrepancy'        => $query->where(fn ($where) => $where->where("{$table}.status", 'discrepancy')->orWhere($old)),
            $state === 'completed'          => $query->where("{$table}.status", 'completed')->whereNot($old),
            in_array($state, self::STATES)  => $query->where("{$table}.status", $state),
            default                         => $query,
        };
    }

    /** Completed short before differences were recorded, and still unexplained. */
    public static function isOld(StockTransfer $transfer): bool
    {
        return $transfer->status === 'completed' && !data_get($transfer->meta, 'resolution') && $transfer->items->contains(fn ($item) => (int) $item->quantity_received < $item->shipped());
    }

    public static function state(StockTransfer $transfer): string
    {
        return self::isOld($transfer) ? 'discrepancy' : $transfer->status;
    }

    public static function holds(StockTransfer $transfer)
    {
        return InventoryReservation::where('stock_transfer_uuid', $transfer->uuid)->where('status', 'active');
    }

    /* ── Planning ─────────────────────────────────────────────────────── */

    /** Rows a line can come from: the one it names, else those of its lot, else any, in picking order. */
    protected static function rows(string $warehouse, array $line, bool $lock = false): Collection
    {
        $query = Inventory::with('binLocation')->where('company_uuid', session('company'))->where('product_uuid', $line['product_uuid'])->where('variant_uuid', $line['variant_uuid'] ?? null)->where('warehouse_uuid', $warehouse)
            ->whereIn('status', StockControl::USABLE)->where('quantity', '>', 0)
            ->when($line['inventory_uuid'] ?? null, fn ($where, $row) => $where->where('uuid', $row))
            ->when(empty($line['inventory_uuid']) ? ($line['lot_number'] ?? null) : null, fn ($where, $lot) => $where->where(fn ($either) => $either->where('lot_number', $lot)->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', $lot))))
            ->tap(fn ($where) => Locations::allowing($where, 'picking'));
        // a transfer may carry old stock, so expiry rules about shipping to customers do not apply
        $query->orderByRaw('expiry_date_at is null, expiry_date_at asc')->orderBy('received_at')->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * Which rows each line takes its units from. Lines for the same product share what is
     * free, in order.
     *
     * @return array<int, array{free: int, reserved: int, picks: array, short: int}>
     */
    public static function plan(string $warehouse, iterable $lines, bool $lock = false): array
    {
        $taken = [];
        $plan  = [];
        foreach ($lines as $key => $line) {
            $rows  = self::rows($warehouse, $line, $lock);
            $left  = (int) $line['quantity'];
            $free  = 0;
            $picks = [];
            foreach ($rows as $row) {
                $here = max(0, (int) $row->available_quantity - ($taken[$row->uuid] ?? 0));
                $free += $here;
                $take = min($left, $here);
                if ($take > 0) {
                    $picks[]            = ['row' => $row, 'quantity' => $take, 'after' => $here - $take];
                    $taken[$row->uuid]  = ($taken[$row->uuid] ?? 0) + $take;
                    $left -= $take;
                }
            }
            $plan[$key] = ['free' => $free, 'reserved' => (int) $rows->sum('reserved_quantity'), 'on_hand' => (int) $rows->sum('quantity'), 'picks' => $picks, 'short' => $left];
        }

        return $plan;
    }

    /**
     * Whether somebody has to approve a transfer worth this much, who may, and why. The
     * warehouse's own limit decides; one that set none has every transfer looked at, and so
     * has a transfer whose worth nobody knows.
     */
    public static function approval(Warehouse $from, ?float $value): array
    {
        $over = Warehouses::limit($from->uuid, 'transfer');
        $role = data_get(Warehouses::settings($from, 'access'), 'approvals.transfer.role') ?: 'manager';
        $why  = match (true) {
            $over === null  => 'no_limit',
            $value === null => 'unknown',
            $value > $over  => 'over',
            default         => null,
        };

        return ['required' => $why !== null, 'why' => $why, 'over' => $over, 'role' => $role, 'person' => StockControl::person($from->manager_uuid), 'warehouse' => $from->name];
    }

    /** What the units on a transfer cost, or null when the cost of some is not known. */
    public static function worth(StockTransfer $transfer): ?float
    {
        $worth = 0.0;
        foreach ($transfer->items as $item) {
            $parts = data_get($item->meta, 'allocations') ?: [['unit_cost' => null, 'quantity' => $item->quantity]];
            foreach ($parts as $part) {
                $cost = (float) ($part['unit_cost'] ?? 0) ?: StockControl::cost($item->inventory_uuid ? Inventory::where('uuid', $item->inventory_uuid)->first() : null, $item->product);
                if (!$cost) {
                    return null;
                }
                $worth += $cost * (int) $part['quantity'];
            }
        }

        return $worth;
    }

    /** Why the person asking may not approve it, or null. */
    public static function approvalRefusal(StockTransfer $transfer): ?string
    {
        $from = $transfer->fromWarehouse;

        return Warehouses::refusal($from, 'transfer') ?? Warehouses::approvalRefusal($from, 'transfer', self::worth($transfer) ?? INF);
    }

    /**
     * What a transfer as written would do, with each line's problem said in words.
     *
     * @param array{from: Warehouse, to: ?Warehouse, type: string, lines: array} $draft
     */
    public static function preview(array $draft): array
    {
        $from     = $draft['from'];
        $to       = $draft['to'];
        $lines    = collect($draft['lines'])->filter(fn ($line) => !empty($line['product_uuid']))->values();
        $products = Product::where('company_uuid', session('company'))->whereIn('uuid', $lines->pluck('product_uuid'))->get()->keyBy('uuid');
        $lines    = $lines->filter(fn ($line) => $products->has($line['product_uuid']))->values();
        $plan     = self::plan($from->uuid, $lines);
        $points   = ProductWarehouseSetting::where('warehouse_uuid', $from->uuid)->whereIn('product_uuid', $products->keys())->pluck('reorder_point', 'product_uuid');
        $there    = $to ? Inventory::where('warehouse_uuid', $to->uuid)->whereIn('product_uuid', $products->keys())->selectRaw('product_uuid, sum(quantity) as units')->groupBy('product_uuid')->toBase()->pluck('units', 'product_uuid') : collect();
        $value    = 0;
        $weight   = 0.0;
        $unknown  = 0;

        $rows = $lines->map(function ($line, $index) use ($products, $plan, $from, $to, $there, &$value, &$weight, &$unknown) {
            $product  = $products[$line['product_uuid']];
            $quantity = (int) ($line['quantity'] ?? 0);
            $got      = $plan[$index];
            foreach ($got['picks'] as $pick) {
                $cost = StockControl::cost($pick['row'], $product);
                $cost === null ? $unknown++ : $value += $cost * $pick['quantity'];
                $kilos = Locations::kilos($pick['row'], $pick['quantity']);
                $weight += $kilos ?? 0;
            }
            $soft  = $got['short'] > 0 && empty($line['inventory_uuid']) ? min($got['short'], Holds::couldGive($product->uuid, $line['variant_uuid'] ?? null, $from->uuid)) : 0;
            $short = $got['short'] - $soft;
            $error = match (true) {
                $quantity < 1                               => ['kind' => 'none', 'message' => "Enter how many {$product->name} to send."],
                $short > 0                                  => ['kind' => 'short', 'free' => $got['free'] + $soft, 'message' => "Only {$got['free']} {$product->name} " . ($got['free'] === 1 ? 'is' : 'are') . " free at {$from->name}" . ($got['reserved'] > 0 ? " ({$got['reserved']} of {$got['on_hand']} are reserved)." : '.')],
                $to && !$product->mayBeStockedIn($to->uuid) => ['kind' => 'place', 'message' => "{$product->name} may not be stocked in {$to->name}."],
                default                                     => null,
            };

            return [
                'product'  => StockControl::product($product), 'variant_uuid' => $line['variant_uuid'] ?? null, 'inventory_uuid' => $line['inventory_uuid'] ?? null, 'lot_number' => $line['lot_number'] ?? null,
                'quantity' => $quantity, 'free' => $got['free'], 'reserved' => $got['reserved'], 'there' => (int) ($there[$product->uuid] ?? 0), 'gives_way' => $soft, 'error' => $error,
                'picks'    => array_map(fn ($pick) => ['inventory_uuid' => $pick['row']->uuid, 'location' => $pick['row']->binLocation?->bin_number, 'lot' => StockControl::lot($pick['row']), 'expires' => StockControl::at($pick['row']->expiry_date_at), 'quantity' => $pick['quantity'], 'after' => $pick['after']], $got['picks']),
                'choices'  => self::rows($from->uuid, ['product_uuid' => $product->uuid, 'variant_uuid' => $line['variant_uuid'] ?? null])->map(fn ($row) => ['inventory_uuid' => $row->uuid, 'location' => $row->binLocation?->bin_number, 'lot' => StockControl::lot($row), 'free' => (int) $row->available_quantity, 'expires' => StockControl::at($row->expiry_date_at)])->values(),
            ];
        });

        $source = $rows->groupBy('product.uuid')->map(function ($group, $uuid) use ($products, $points, $from) {
            $free  = (int) Inventory::where('warehouse_uuid', $from->uuid)->where('product_uuid', $uuid)->whereIn('status', StockControl::USABLE)->sum('available_quantity');
            $after = max(0, $free - (int) $group->sum('quantity'));
            $point = $points[$uuid] ?? $products[$uuid]->reorder_point;

            return ['name' => $products[$uuid]->name, 'before' => $free, 'after' => $after, 'below' => $point !== null && (int) $point > 0 && $after < (int) $point];
        })->values();
        $units = (int) $rows->sum('quantity');

        return [
            'lines'  => $rows, 'issues' => $rows->whereNotNull('error')->count(), 'units' => $units, 'value' => $unknown && !$value ? null : round($value), 'value_partial' => $unknown > 0 && $value > 0, 'weight' => $weight > 0 ? round($weight, 1) : null,
            'source' => $source, 'approval' => self::approval($from, $unknown ? null : (float) $value), 'currency' => $products->first()?->currency,
        ];
    }

    /** What is under its reorder point at the destination and free at the source, with how many to send. */
    public static function lowAt(Warehouse $from, Warehouse $to): array
    {
        $points = ProductWarehouseSetting::where('warehouse_uuid', $to->uuid)->get()->keyBy('product_uuid');
        $held   = fn (string $warehouse, string $column) => Inventory::where('warehouse_uuid', $warehouse)->whereIn('status', StockControl::USABLE)->selectRaw("product_uuid, sum({$column}) as units")->groupBy('product_uuid')->toBase()->pluck('units', 'product_uuid');
        $here   = $held($from->uuid, 'available_quantity');
        $there  = $held($to->uuid, 'available_quantity');

        return Product::where('company_uuid', session('company'))->whereIn('uuid', $here->filter(fn ($units) => $units > 0)->keys())->get()->map(function ($product) use ($points, $here, $there) {
            $setting = $points->get($product->uuid);
            $point   = (int) ($setting?->reorder_point ?? $product->reorder_point ?? 0);
            $now     = (int) ($there[$product->uuid] ?? 0);
            if ($point <= 0 || $now >= $point) {
                return null;
            }
            $want = (int) ($setting?->max_quantity ?: 0) > $now ? (int) $setting->max_quantity - $now : max($point - $now, (int) ($setting?->reorder_quantity ?? $product->reorder_quantity ?? 0));

            return ['product_uuid' => $product->uuid, 'quantity' => min($want, (int) $here[$product->uuid])];
        })->filter()->values()->all();
    }

    /* ── Draft to approved ────────────────────────────────────────────── */

    /** Write a draft, or change one that nobody has approved yet. */
    public static function save(?StockTransfer $transfer, array $data): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $data) {
            if ($transfer) {
                $transfer = self::locked($transfer);
                if (!in_array($transfer->status, ['draft', 'pending'])) {
                    throw new \RuntimeException('This transfer was already approved, so its lines cannot change. Cancel it and start again.');
                }
            }
            $isNew = !$transfer;
            $transfer ??= new StockTransfer(['company_uuid' => session('company'), 'status' => 'draft', 'requested_by_uuid' => session('user'), 'meta' => []]);
            $before = $isNew ? collect() : $transfer->items->keyBy('uuid');
            $transfer->fill([
                'from_warehouse_uuid' => $data['from']->uuid, 'to_warehouse_uuid' => $data['to']->uuid, 'type' => in_array($data['type'] ?? '', self::TYPES) ? $data['type'] : 'standard',
                'needed_by_at'        => $data['needed_by_at'] ?? null, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'return_of_uuid' => $data['return_of_uuid'] ?? $transfer->return_of_uuid,
            ])->save();

            $kept = [];
            foreach ($data['lines'] as $line) {
                $row  = !empty($line['inventory_uuid']) ? Inventory::where('company_uuid', session('company'))->where('uuid', $line['inventory_uuid'])->first() : null;
                $item = $before->get($line['uuid'] ?? '') ?? new StockTransferItem(['company_uuid' => session('company'), 'stock_transfer_uuid' => $transfer->uuid, 'quantity_received' => 0]);
                $was  = (int) $item->quantity;
                $item->fill([
                    'product_uuid'   => $line['product_uuid'], 'variant_uuid' => $line['variant_uuid'] ?? null, 'quantity' => (int) $line['quantity'],
                    'inventory_uuid' => $row?->uuid, 'bin_location_uuid' => $row?->bin_location_uuid, 'batch_uuid' => $row?->batch_uuid, 'lot_number' => $row ? StockControl::lot($row) : ($line['lot_number'] ?? null),
                ])->save();
                $kept[] = $item->uuid;
                if (!$isNew && $was && $was !== (int) $item->quantity) {
                    $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Line Changed', 'line', null, ['product' => $item->product?->name, 'from' => $was, 'to' => (int) $item->quantity]);
                }
            }
            StockTransferItem::where('stock_transfer_uuid', $transfer->uuid)->whereNotIn('uuid', $kept)->get()->each->delete();
            if ($isNew) {
                $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Draft Created', 'draft');
            }

            return $transfer->refresh();
        });
    }

    /** Ask for approval. One under the limit needs none and is approved at once. */
    public static function submit(StockTransfer $transfer): StockTransfer
    {
        return DB::transaction(function () use ($transfer) {
            $transfer = self::locked($transfer);
            if ($transfer->status !== 'draft') {
                throw new \RuntimeException('Only a draft can be submitted.');
            }
            self::check($transfer);
            $transfer->fill(['status' => 'pending', 'submitted_at' => now()]);
            $transfer->meta = array_diff_key((array) $transfer->meta, ['rejected' => 1]);
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Submitted For Approval', 'submitted', null, ['units' => (int) $transfer->items->sum('quantity')]);
            $needs = self::approval($transfer->fromWarehouse, self::worth($transfer));

            return $needs['required'] ? $transfer : self::approve($transfer, true);
        });
    }

    /** Refuse a transfer whose lines cannot be sent as written. */
    protected static function check(StockTransfer $transfer): void
    {
        if ($transfer->items->isEmpty()) {
            throw new \RuntimeException('Add a line first: a transfer needs something to send.');
        }
        $preview = self::preview(['from' => $transfer->fromWarehouse, 'to' => $transfer->toWarehouse, 'type' => $transfer->type, 'lines' => self::lines($transfer)]);
        $wrong   = collect($preview['lines'])->search(fn ($line) => $line['error'] !== null);
        if ($wrong !== false) {
            throw new \RuntimeException('Line ' . ($wrong + 1) . ': ' . $preview['lines'][$wrong]['error']['message']);
        }
    }

    public static function lines(StockTransfer $transfer): array
    {
        return $transfer->items->sortBy('id')->values()->map(fn ($item) => ['uuid' => $item->uuid] + $item->only(['product_uuid', 'variant_uuid', 'inventory_uuid', 'lot_number', 'quantity']))->all();
    }

    /** Approve and set the units aside at the source. On hand does not move until they ship. */
    public static function approve(StockTransfer $transfer, bool $automatic = false): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $automatic) {
            $transfer = self::locked($transfer);
            if ($transfer->status !== 'pending') {
                throw new \RuntimeException('Only a transfer waiting for approval can be approved.');
            }
            if (!$automatic && ($why = self::approvalRefusal($transfer))) {
                throw new \RuntimeException($why);
            }
            self::setAside($transfer);
            $transfer->fill(['status' => 'approved', 'approved_by_uuid' => $automatic ? null : session('user'), 'approved_at' => now()]);
            $transfer->meta = array_merge((array) $transfer->meta, array_filter(['approved_automatically' => $automatic]));
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, $automatic ? 'Approved Automatically' : 'Stock Transfer Approved', 'approved', null, ['units' => (int) $transfer->items->sum('quantity')]);

            return $transfer;
        });
    }

    /** Reserve every line's units, or none of them. */
    protected static function setAside(StockTransfer $transfer): void
    {
        $items = $transfer->items->sortBy('id')->values();
        $lines = $items->map(fn ($item) => $item->only(['product_uuid', 'variant_uuid', 'inventory_uuid', 'lot_number', 'quantity']));
        $plan  = self::plan($transfer->from_warehouse_uuid, $lines, true);
        foreach ($plan as $index => $line) {
            if ($line['short'] > 0 && !$items[$index]->inventory_uuid) {
                Holds::giveWay($items[$index]->product_uuid, $items[$index]->variant_uuid, $transfer->from_warehouse_uuid, $line['short'], $transfer->transfer_number);
            }
        }
        $plan = self::plan($transfer->from_warehouse_uuid, $lines, true);
        foreach ($plan as $index => $line) {
            if ($line['short'] > 0) {
                throw new \RuntimeException('Line ' . ($index + 1) . ": only {$line['free']} " . ($items[$index]->product?->name ?? 'units') . " are free at {$transfer->fromWarehouse->name} now.");
            }
        }
        foreach ($plan as $index => $line) {
            $item        = $items[$index];
            $allocations = [];
            foreach ($line['picks'] as $pick) {
                $row  = Inventory::where('uuid', $pick['row']->uuid)->lockForUpdate()->first();
                $hold = InventoryReservation::create([
                    'company_uuid' => $transfer->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid,
                    'batch_uuid'   => $row->batch_uuid, 'stock_transfer_uuid' => $transfer->uuid, 'quantity' => $pick['quantity'], 'status' => 'active', 'type' => 'hard', 'held_for' => 'transfer', 'meta' => ['never_expires' => true, 'transfer_item' => $item->uuid],
                ]);
                Holds::reserve($row, $pick['quantity'], $transfer->movementReference($item) + ['reservation_uuid' => $hold->uuid]);
                $allocations[] = self::allocation($row, $pick['quantity']);
            }
            $first = $line['picks'][0]['row'];
            $item->fill(['bin_location_uuid' => $first->bin_location_uuid, 'batch_uuid' => count($line['picks']) === 1 ? $first->batch_uuid : null]);
            if (!$item->lot_number && collect($allocations)->pluck('lot')->unique()->count() === 1) {
                $item->lot_number = $allocations[0]['lot'];
            }
            $item->meta = array_merge((array) $item->meta, ['allocations' => $allocations]);
            $item->save();
        }
    }

    protected static function allocation(Inventory $row, int $quantity): array
    {
        return ['inventory_uuid' => $row->uuid, 'batch_uuid' => $row->batch_uuid, 'lot' => StockControl::lot($row), 'location' => $row->binLocation?->bin_number, 'expiry_date_at' => $row->expiry_date_at?->toDateTimeString(), 'unit_cost' => $row->unit_cost, 'quantity' => $quantity];
    }

    /** Send it back to whoever wrote it. Nothing was held, so nothing is let go. */
    public static function reject(StockTransfer $transfer, ?string $why): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $why) {
            $transfer = self::locked($transfer);
            if ($transfer->status !== 'pending') {
                throw new \RuntimeException('Only a transfer waiting for approval can be rejected.');
            }
            if ($refusal = self::approvalRefusal($transfer)) {
                throw new \RuntimeException($refusal);
            }
            if (!trim((string) $why)) {
                throw new \RuntimeException('Say what to change, so it can be submitted again.');
            }
            $transfer->fill(['status' => 'draft', 'submitted_at' => null]);
            $transfer->meta = array_merge((array) $transfer->meta, ['rejected' => ['why' => $why, 'by' => session('user'), 'at' => now()->toIso8601String()]]);
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Stock Transfer Rejected', 'rejected', $why);

            return $transfer;
        });
    }

    /* ── Picked and shipped ───────────────────────────────────────────── */

    /** @param array<int, array{uuid: string, picked: ?int}> $lines */
    public static function pick(StockTransfer $transfer, array $lines): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $lines) {
            $transfer = self::locked($transfer);
            if ($transfer->status !== 'approved') {
                throw new \RuntimeException('This transfer is not ready to pick.');
            }
            foreach ($lines as $line) {
                $item   = $transfer->items->firstWhere('uuid', $line['uuid'] ?? null);
                $picked = $line['picked'] ?? null;
                if (!$item || ($picked !== null && ((int) $picked < 0 || (int) $picked > (int) $item->quantity))) {
                    throw new \RuntimeException($item ? "Line {$item->product?->name} is for {$item->quantity}; {$picked} cannot be picked." : 'That line is no longer on the transfer.');
                }
                $item->update(['quantity_picked' => $picked === null ? null : (int) $picked]);
            }
            if (!data_get($transfer->meta, 'picking')) {
                $transfer->meta = array_merge((array) $transfer->meta, ['picking' => ['by' => session('user'), 'at' => now()->toIso8601String()]]);
                $transfer->save();
                $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Picking Started', 'picking');
            }

            return $transfer;
        });
    }

    /** How many units leave if it ships now: what was picked, or everything when nobody counted the pick. */
    public static function ready(StockTransfer $transfer): int
    {
        $counted = $transfer->items->contains(fn ($item) => $item->quantity_picked !== null);

        return (int) $transfer->items->sum(fn ($item) => $counted ? (int) $item->quantity_picked : (int) $item->quantity);
    }

    public static function ship(StockTransfer $transfer, array $details = []): StockTransfer
    {
        $transfer = DB::transaction(function () use ($transfer, $details) {
            $transfer = self::locked($transfer);
            if ($transfer->status !== 'approved') {
                throw new \RuntimeException('Only an approved transfer can be shipped.');
            }
            if (!self::holds($transfer)->exists()) {
                self::setAside($transfer);
                $transfer->load('items');
            }
            $units = self::ready($transfer);
            if ($units < 1) {
                throw new \RuntimeException('Nothing is picked yet, so there is nothing to ship.');
            }
            $counted = $transfer->items->contains(fn ($item) => $item->quantity_picked !== null);
            $holds   = self::holds($transfer)->lockForUpdate()->get();
            foreach ($transfer->items as $item) {
                $left                   = $counted ? (int) $item->quantity_picked : (int) $item->quantity;
                $item->quantity_shipped = $left;
                $sent                   = [];
                foreach ($holds->filter(fn ($hold) => data_get($hold->meta, 'transfer_item') === $item->uuid) as $hold) {
                    $row  = Inventory::where('uuid', $hold->inventory_uuid)->lockForUpdate()->first();
                    $take = min($left, (int) $hold->quantity);
                    if (!$row || (int) $row->reserved_quantity < (int) $hold->quantity) {
                        throw new \RuntimeException("What was set aside of {$item->product?->name} is no longer there. Look at the stock row before shipping.");
                    }
                    $meta = $transfer->movementReference($item);
                    $row->reserved_quantity -= (int) $hold->quantity;
                    if ($take > 0) {
                        StockControl::change($row, -$take, 'transferred', $meta);
                        $sent[] = self::allocation($row, $take);
                    } else {
                        $row->syncAvailableQuantity();
                        $row->save();
                    }
                    if ($back = (int) $hold->quantity - $take) {
                        $row->recordStockTransaction('released', $back, $meta + ['reason' => 'Shipped short']);
                    }
                    $hold->fill($take > 0 ? ['status' => 'fulfilled', 'quantity' => $take] : ['status' => 'released', 'released_at' => now(), 'release_reason' => 'Shipped short'])->save();
                    $left -= $take;
                }
                $item->meta = array_merge((array) $item->meta, ['allocations' => $sent]);
                $item->save();
            }
            $transfer->fill(array_filter(array_intersect_key($details, array_flip(['carrier', 'tracking_number', 'eta_at'])), fn ($value) => $value !== null && $value !== '') + ['status' => 'in_transit', 'shipped_at' => now(), 'shipped_by_uuid' => session('user')]);
            $transfer->meta = array_merge((array) $transfer->meta, array_filter(['packages' => $details['packages'] ?? null, 'package_type' => $details['package_type'] ?? null]));
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Stock Transfer Shipped', 'shipped', null, ['transfer_number' => $transfer->transfer_number, 'units' => $units, 'short' => (int) $transfer->items->sum('quantity') - $units, 'carrier' => $transfer->carrier, 'tracking' => $transfer->tracking_number]);

            return $transfer;
        });

        return $transfer;
    }

    /* ── Received ─────────────────────────────────────────────────────── */

    /** Units of a line still on their way. */
    public static function outstanding(StockTransferItem $item): int
    {
        return max(0, $item->shipped() - (int) $item->quantity_received + (int) data_get($item->meta, 'over', 0) - (int) data_get($item->meta, 'settled', 0));
    }

    /** Keep what was typed so far without moving anything. */
    public static function saveReceipt(StockTransfer $transfer, array $receipt): StockTransfer
    {
        $transfer->meta = array_merge((array) $transfer->meta, ['receipt' => array_intersect_key($receipt, array_flip(['lines', 'condition', 'photos'])) + ['by' => session('user'), 'at' => now()->toIso8601String()]]);
        $transfer->save();

        return $transfer;
    }

    /**
     * Take in what arrived. Good units go to their location, damaged ones are kept apart.
     * What differs from what was shipped stays on the transfer until somebody settles it.
     *
     * @param array{lines: array, condition?: ?string, photos?: array} $receipt
     */
    public static function receive(StockTransfer $transfer, array $receipt): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $receipt) {
            $transfer = self::locked($transfer);
            if (!in_array($transfer->status, ['in_transit', 'discrepancy'])) {
                throw new \RuntimeException('Only a transfer on its way can be received.');
            }
            $lines = collect($receipt['lines'] ?? [])->keyBy('uuid');
            $to    = $transfer->toWarehouse;
            if ($why = Warehouses::refusal($to, 'receive')) {
                throw new \RuntimeException($why);
            }
            $total = 0;
            $apart = Warehouses::defaultLocation($to, 'damaged') ?? Warehouses::defaultLocation($to, 'quarantine');
            foreach ($transfer->items as $item) {
                $line     = $lines->get($item->uuid);
                $waiting  = self::outstanding($item);
                $received = max(0, (int) ($line['received'] ?? 0));
                $damaged  = max(0, (int) ($line['damaged'] ?? 0));
                if (!$line || ($waiting === 0 && $received === 0)) {
                    continue;
                }
                if ($damaged > $received) {
                    throw new \RuntimeException("{$item->product?->name}: {$damaged} damaged is more than the {$received} received.");
                }
                $total += $received;
                $bin    = !empty($line['to']) ? Locations::find($line['to'], $to->uuid) : null;
                if (!empty($line['to']) && !$bin) {
                    throw new \RuntimeException("{$item->product?->name}: that location is not in {$to->name}.");
                }
                if ($bin && ($why = Locations::stop($bin, 'putaway'))) {
                    throw new \RuntimeException($why);
                }
                $over = max(0, $received - $waiting);
                $meta = (array) $item->meta;
                self::takeIn($transfer, $item, $received - $damaged, $damaged, $bin, $apart, $meta);

                $item->quantity_received    = (int) $item->quantity_received + $received;
                $item->quantity_damaged     = (int) $item->quantity_damaged + $damaged;
                $item->to_bin_location_uuid = $bin?->uuid;
                $meta['over']               = (int) ($meta['over'] ?? 0) + $over;
                $meta['open']               = array_filter([
                    'short' => max(0, $waiting - $received), 'over' => (int) data_get($meta, 'open.over', 0) + $over, 'damaged' => (int) data_get($meta, 'open.damaged', 0) + $damaged,
                ]);
                $item->meta = $meta;
                $item->save();
            }
            if ($total === 0) {
                throw new \RuntimeException('Nothing was entered as arrived. If none of it came, keep the transfer in transit until you know where it is.');
            }
            $open = self::differences($transfer);
            $transfer->fill(['status' => $open ? 'discrepancy' : 'completed', 'received_at' => now(), 'received_by_uuid' => session('user'), 'closed_at' => $open ? null : now()]);
            $missing        = array_sum(array_column(array_filter($open, fn ($difference) => $difference['kind'] === 'short'), 'quantity'));
            $transfer->meta = array_merge(array_diff_key((array) $transfer->meta, ['receipt' => 1]), ['condition' => $receipt['condition'] ?? null, 'photos' => $receipt['photos'] ?? [], 'missing' => $missing]);
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Stock Transfer Received', 'received', null, ['transfer_number' => $transfer->transfer_number, 'units' => $total, 'differences' => count($open)]);

            return $transfer;
        });
    }

    /** Post the units of one line at the destination, on the lots they left with. */
    protected static function takeIn(StockTransfer $transfer, StockTransferItem $item, int $good, int $damaged, ?BinLocation $bin, ?BinLocation $apart, array &$meta): void
    {
        $sent  = $transfer->spread($item, max(0, (int) $item->quantity_received - (int) data_get($item->meta, 'over', 0)), $item->shipped());
        $parts = fn (int $units) => self::portion($sent, $units, $item);
        $from  = self::bare($sent);
        foreach ([['units' => $good, 'bin' => $bin, 'status' => 'active'], ['units' => $damaged, 'bin' => $apart, 'status' => StockControl::HELD]] as $half) {
            foreach ($parts($half['units']) as $part) {
                $row = StockControl::place([
                    'product_uuid'      => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $transfer->to_warehouse_uuid, 'batch_uuid' => $part['batch_uuid'] ?? null, 'lot_number' => $part['lot'] ?? null,
                    'bin_location_uuid' => $half['bin']?->uuid, 'status' => $half['status'],
                ], ['expiry_date_at' => $part['expiry_date_at'] ?? null, 'unit_cost' => $part['unit_cost'] ?? null, 'received_at' => now()]);
                StockControl::change($row, $part['quantity'], 'transferred', $transfer->movementReference($item) + ['reason' => $half['status'] === 'active' ? null : 'Arrived damaged']);
                $meta['rows'][] = ['inventory_uuid' => $row->uuid, 'quantity' => $part['quantity'], 'damaged' => $half['status'] !== 'active'];
            }
            $sent = $from($half['units']);
        }
    }

    /** The first units of what was sent, by lot; more than was sent goes on the last lot. */
    protected static function portion(array $sent, int $units, StockTransferItem $item): array
    {
        $parts = [];
        foreach ($sent as $allocation) {
            $take = min($units, (int) $allocation['quantity']);
            if ($take > 0) {
                $parts[] = array_merge($allocation, ['quantity' => $take]);
                $units -= $take;
            }
        }
        if ($units > 0) {
            $last    = array_pop($parts);
            $carrier = $last ?? collect((array) data_get($item->meta, 'allocations'))->last() ?? ['lot' => $item->lot_number, 'batch_uuid' => $item->batch_uuid];
            $parts[] = array_merge($carrier, ['quantity' => (int) ($last['quantity'] ?? 0) + $units]);
        }

        return $parts;
    }

    /** What is left of what was sent once the first units are taken. */
    protected static function bare(array $sent): \Closure
    {
        return function (int $units) use ($sent) {
            foreach ($sent as $index => $allocation) {
                $take = min($units, (int) $allocation['quantity']);
                $sent[$index]['quantity'] -= $take;
                $units -= $take;
            }

            return array_values(array_filter($sent, fn ($allocation) => $allocation['quantity'] > 0));
        };
    }

    /* ── Differences ──────────────────────────────────────────────────── */

    /** What has not been settled: one entry per line and kind. @return array<int, array> */
    public static function differences(StockTransfer $transfer): array
    {
        $list = [];
        foreach ($transfer->items->sortBy('id')->values() as $index => $item) {
            if (self::isOld($transfer)) {
                $gap = $item->shipped() - (int) $item->quantity_received;
                if ($gap > 0) {
                    $list[] = ['key' => "{$item->uuid}:old", 'kind' => 'old', 'line' => $index + 1, 'item' => $item->uuid, 'quantity' => $gap];
                }
                continue;
            }
            foreach ((array) data_get($item->meta, 'open', []) as $kind => $quantity) {
                if ((int) $quantity > 0) {
                    $list[] = ['key' => "{$item->uuid}:{$kind}", 'kind' => $kind, 'line' => $index + 1, 'item' => $item->uuid, 'quantity' => (int) $quantity];
                }
            }
        }

        return $list;
    }

    /** Adjustments that may already have put an old transfer's units right at the destination. */
    public static function likely(StockTransfer $transfer, StockTransferItem $item, int $missing): Collection
    {
        $used = StockTransferItem::whereNotNull('meta->linked_adjustment')->pluck('meta')->pluck('linked_adjustment');

        return StockAdjustment::where('company_uuid', $transfer->company_uuid)->where('product_uuid', $item->product_uuid)->where('warehouse_uuid', $transfer->to_warehouse_uuid)->where('quantity', '>', 0)
            ->where('created_at', '>=', $transfer->shipped_at ?? $transfer->created_at)->whereNull('reversal_of_uuid')->whereNotIn('uuid', $used)->orderBy('id')->get()
            ->filter(fn ($adjustment) => ($adjustment->status ?? 'posted') === 'posted' && (str_contains((string) $adjustment->reason, (string) $transfer->transfer_number) || (int) $adjustment->quantity === $missing))
            ->sortByDesc(fn ($adjustment) => str_contains((string) $adjustment->reason, (string) $transfer->transfer_number))->values();
    }

    /**
     * What each answer would post, line by line. Nothing is written: `resolve()` carries out
     * the same list.
     *
     * @param array<string, array{answer: string, adjustment?: ?string}> $answers by difference key
     */
    public static function writes(StockTransfer $transfer, array $answers): array
    {
        $writes = [];
        foreach (self::differences($transfer) as $difference) {
            $answer = $answers[$difference['key']]['answer'] ?? null;
            if (!in_array($answer, self::ANSWERS[$difference['kind']])) {
                continue;
            }
            $item = $transfer->items->firstWhere('uuid', $difference['item']);
            $n    = $difference['quantity'];
            $base = ['difference' => $difference, 'item' => $item, 'answer' => $answer, 'product' => $item->product?->name, 'lot' => $item->lot_number, 'units' => $n, 'change' => 0, 'value' => 0, 'balance' => null, 'transit' => 0];
            $row  = match ($answer) {
                'return' => Inventory::with('binLocation')->where('uuid', data_get($item->meta, 'allocations.0.inventory_uuid'))->first(),
                // of the rows it was picked from, the one with the most left to correct
                'correct' => Inventory::with('binLocation')->whereIn('uuid', collect((array) data_get($item->meta, 'allocations'))->pluck('inventory_uuid')->filter())->orderByDesc('available_quantity')->first(),
                'write_off', 'quarantine', 'supplier' => Inventory::with('binLocation')->where('uuid', collect((array) data_get($item->meta, 'rows'))->last(fn ($part) => $part['damaged'])['inventory_uuid'] ?? null)->first(),
                'found', 'back'                       => Inventory::with('binLocation')->where('uuid', collect((array) data_get($item->meta, 'rows'))->last(fn ($part) => !$part['damaged'])['inventory_uuid'] ?? null)->first(),
                'receive', 'link'                     => Inventory::with('binLocation')->where('product_uuid', $item->product_uuid)->where('variant_uuid', $item->variant_uuid)->where('warehouse_uuid', $transfer->to_warehouse_uuid)->whereIn('status', StockControl::USABLE)->orderByDesc('quantity')->first(),
                default                               => null,
            };
            $place    = $row?->binLocation?->bin_number;
            $now      = (int) ($row?->quantity ?? 0);
            $cost     = StockControl::cost($row, $item->product) ?? 0;
            $source   = $transfer->fromWarehouse->name;
            $target   = $transfer->toWarehouse->name;
            $writes[] = match ($answer) {
                'loss', 'claim' => ['warehouse' => null, 'where' => 'transit', 'change' => -$n, 'reason' => 'loss', 'value' => -round($cost * $n), 'transit' => -$n],
                'return'        => ['warehouse' => $source, 'where' => $place, 'change' => $n, 'reason' => 'never_loaded', 'balance' => $now + $n, 'transit' => -$n],
                'open'          => ['warehouse' => null, 'where' => 'transit', 'reason' => 'open'],
                'correct'       => ['warehouse' => $source, 'where' => $place, 'change' => -$n, 'reason' => 'count', 'balance' => $now - $n],
                'found'         => ['warehouse' => $target, 'where' => $place, 'reason' => 'found', 'balance' => $now],
                'back'          => ['warehouse' => $target, 'where' => $place, 'reason' => 'return_transfer', 'balance' => $now],
                'quarantine'    => ['warehouse' => $target, 'where' => $place, 'reason' => 'quarantine', 'balance' => $now],
                'write_off'     => ['warehouse' => $target, 'where' => $place, 'change' => -$n, 'reason' => 'damaged', 'value' => -round($cost * $n), 'balance' => $now - $n],
                'supplier'      => ['warehouse' => $target, 'where' => $place, 'reason' => 'supplier', 'balance' => $now],
                'link'          => ['warehouse' => $target, 'where' => $place, 'reason' => 'link', 'balance' => $now],
                'receive'       => ['warehouse' => $target, 'where' => $place, 'change' => $n, 'reason' => 'receive', 'balance' => $now + $n],
            } + ['row' => $row] + $base;
        }

        return $writes;
    }

    /** What has to be approved by somebody else before answers like these can be carried out, or null. */
    public static function settleRefusal(StockTransfer $transfer, array $writes): ?string
    {
        foreach ($writes as $write) {
            if ($write['answer'] === 'correct' && (int) ($write['row']?->available_quantity ?? 0) < $write['units']) {
                return "{$write['warehouse']} has fewer than {$write['units']} free where they were picked, so its count cannot be corrected. Accept them as found instead.";
            }
            if ($write['change'] >= 0 || $write['answer'] === 'correct') {
                continue;
            }
            $needs = StockAdjustments::approval($write['change'], (float) $write['value'], $transfer->to_warehouse_uuid);
            if ($needs['required'] && !Warehouses::runsEverything() && !in_array(Warehouses::roleOf($transfer->toWarehouse), ['manager', 'supervisor'])) {
                return $needs['reason'] . " A supervisor at {$transfer->toWarehouse->name} has to settle it.";
            }
        }

        return null;
    }

    /** Carry out an answer to every difference, or to none. */
    public static function resolve(StockTransfer $transfer, array $answers, ?string $note = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $answers, $note) {
            $transfer = self::locked($transfer);
            $open     = self::differences($transfer);
            if (!$open) {
                throw new \RuntimeException('There is nothing left to resolve on this transfer.');
            }
            $writes = self::writes($transfer, $answers);
            if (count($writes) !== count($open)) {
                throw new \RuntimeException('Choose what happened for every difference first.');
            }
            if ($why = self::settleRefusal($transfer, $writes)) {
                throw new \RuntimeException($why);
            }
            $isOld   = $open[0]['kind'] === 'old';
            $numbers = [];
            $lost    = 0;
            foreach ($writes as $write) {
                $result    = self::settle($transfer, $write, $answers[$write['difference']['key']], $note);
                $numbers[] = $result;
                $lost += min(0, $write['value']);
            }
            $transfer->load('items');
            $left     = self::differencesLeft($transfer, $isOld);
            $numbers  = array_values(array_filter($numbers));
            $settled  = count(array_filter($writes, fn ($write) => $write['answer'] !== 'open'));
            $transfer->fill(['status' => $left ? 'discrepancy' : 'completed', 'closed_at' => $left ? null : now()]);
            $transfer->meta = array_merge((array) $transfer->meta, [
                'written_off' => (int) data_get($transfer->meta, 'written_off', 0) + (int) abs($lost), 'resolution_note' => $note,
                'results'     => array_merge((array) data_get($transfer->meta, 'results', []), $numbers), 'missing' => $left,
            ], $left ? [] : ['resolution' => $isOld ? $writes[0]['answer'] : 'resolved', 'resolved_at' => now()->toIso8601String(), 'resolved_by' => session('user')]);
            $transfer->save();
            $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, $left ? 'Differences Resolved In Part' : 'Closed With Differences Resolved', 'resolved', $note, ['resolved' => $settled, 'results' => array_column($numbers, 'number')]);

            return $transfer;
        });
    }

    /** Units still unaccounted for once answers are in. */
    protected static function differencesLeft(StockTransfer $transfer, bool $wasOld): int
    {
        return $wasOld ? 0 : (int) $transfer->items->sum(fn ($item) => array_sum((array) data_get($item->meta, 'open', [])));
    }

    /** @return ?array{number: string, id: string, kind: string} the adjustment or transfer it made */
    protected static function settle(StockTransfer $transfer, array $write, array $answer, ?string $note): ?array
    {
        $item   = StockTransferItem::where('uuid', $write['item']->uuid)->lockForUpdate()->first();
        $n      = $write['units'];
        $kind   = $write['difference']['kind'];
        $meta   = (array) $item->meta;
        $ref    = $transfer->movementReference($item);
        $number = $transfer->transfer_number;
        $made   = null;
        $of     = fn (StockAdjustment $adjustment) => ['kind' => 'adjustment', 'id' => $adjustment->public_id, 'number' => $adjustment->number ?: $adjustment->public_id, 'answer' => $write['answer'], 'units' => $n];

        switch ($write['answer']) {
            case 'open':
                return null;
            case 'loss':
            case 'claim':
                $made = $of(self::writeOff($transfer, $item, $n, $note));
                if ($write['answer'] === 'claim') {
                    $meta['claim'] = ['against' => $transfer->carrier, 'reference' => $transfer->tracking_number, 'units' => $n, 'at' => now()->toIso8601String(), 'by' => session('user'), 'status' => 'open'];
                }
                break;
            case 'return':
                $row = Inventory::where('uuid', $write['row']?->uuid)->lockForUpdate()->first() ?? StockControl::place(['product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $transfer->from_warehouse_uuid, 'batch_uuid' => $item->batch_uuid, 'lot_number' => $item->lot_number, 'bin_location_uuid' => $item->bin_location_uuid]);
                StockControl::change($row, $n, 'transferred', $ref + ['reason' => 'Never loaded']);
                break;
            case 'correct':
                if (!$write['row'] || (int) $write['row']->available_quantity < $n) {
                    throw new \RuntimeException("{$write['warehouse']} has fewer than {$n} free there now, so its count cannot be corrected. Accept them as found instead.");
                }
                $made = $of(StockAdjustments::make(['inventory_uuid' => $write['row']->uuid, 'warehouse_uuid' => $transfer->from_warehouse_uuid, 'variant_uuid' => $item->variant_uuid, 'reason' => "Shipped more than recorded: {$number}", 'reason_code' => 'Correction', 'note' => $note], 'count', (int) $write['row']->quantity - $n, $item->product));
                break;
            case 'found':
                // The units came in with the receipt. The adjustment says why there are more than were sent.
                $made = $of(StockAdjustment::create([
                    'company_uuid' => $transfer->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'inventory_uuid' => $write['row']?->uuid, 'warehouse_uuid' => $transfer->to_warehouse_uuid,
                    'type'         => 'found', 'reason' => "Found on {$number}", 'reason_code' => 'Found', 'note' => $note, 'quantity' => $n, 'before_quantity' => max(0, (int) $write['row']?->quantity - $n), 'after_quantity' => (int) $write['row']?->quantity, 'status' => 'posted', 'approval_required' => false, 'meta' => $ref + ['posted_by' => 'receipt'],
                ]));
                break;
            case 'back':
                $back = self::save(null, ['from' => $transfer->toWarehouse, 'to' => $transfer->fromWarehouse, 'type' => 'standard', 'reference' => $number, 'notes' => "Received over on {$number}", 'return_of_uuid' => $transfer->uuid, 'lines' => [['product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'quantity' => $n, 'inventory_uuid' => $write['row']?->uuid]]]);
                $made = ['kind' => 'transfer', 'id' => $back->public_id, 'number' => $back->transfer_number, 'answer' => 'back', 'units' => $n];
                break;
            case 'write_off':
                if (!$write['row'] || (int) $write['row']->quantity < $n) {
                    throw new \RuntimeException('The damaged units are no longer where they were put, so they cannot be written off here.');
                }
                $made = $of(StockAdjustments::make(['inventory_uuid' => $write['row']->uuid, 'warehouse_uuid' => $transfer->to_warehouse_uuid, 'variant_uuid' => $item->variant_uuid, 'reason' => "Arrived damaged on {$number}", 'reason_code' => 'Damaged', 'note' => $note], 'damage', $n, $item->product));
                break;
            case 'supplier':
                if ($write['row']) {
                    $write['row']->meta = array_merge((array) $write['row']->meta, ['return_to_supplier' => ['units' => $n, 'transfer' => $transfer->public_id, 'at' => now()->toIso8601String()]]);
                    $write['row']->save();
                }
                break;
            case 'link':
                $chosen = self::likely($transfer, $item, $n)->first(fn ($adjustment) => in_array($answer['adjustment'] ?? null, [$adjustment->uuid, $adjustment->public_id]));
                if (!$chosen) {
                    throw new \RuntimeException('Choose the adjustment that put these units right.');
                }
                if ((int) $chosen->quantity < $n) {
                    throw new \RuntimeException("That adjustment added {$chosen->quantity}; {$n} are missing.");
                }
                $meta['linked_adjustment'] = $chosen->uuid;
                $item->quantity_received   = (int) $item->quantity_received + $n;
                $made                      = $of($chosen);
                break;
            case 'receive':
                foreach ($transfer->spread($item, (int) $item->quantity_received, $n) ?: [['quantity' => $n]] as $part) {
                    $row = StockControl::place(['product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $transfer->to_warehouse_uuid, 'batch_uuid' => $part['batch_uuid'] ?? null, 'lot_number' => $part['lot'] ?? null], ['expiry_date_at' => $part['expiry_date_at'] ?? null, 'unit_cost' => $part['unit_cost'] ?? null]);
                    StockControl::change($row, $part['quantity'], 'transferred', $ref + ['reason' => 'Received late']);
                }
                $item->quantity_received = (int) $item->quantity_received + $n;
                break;
        }
        if ($kind === 'short') {
            $meta['settled'] = (int) ($meta['settled'] ?? 0) + $n;
        }
        $meta['open']    = array_diff_key((array) ($meta['open'] ?? []), [$kind => 1]);
        $meta['answers'] = array_merge((array) ($meta['answers'] ?? []), [['kind' => $kind, 'answer' => $write['answer'], 'units' => $n, 'made' => $made]]);
        $item->meta      = $meta;
        $item->save();

        return $made;
    }

    /**
     * Units that left and never came. They are in no stock row, so the adjustment stands on
     * its own: it says how many, what they were worth, and for which transfer.
     */
    protected static function writeOff(StockTransfer $transfer, StockTransferItem $item, int $units, ?string $note): StockAdjustment
    {
        return StockAdjustment::create([
            'company_uuid' => $transfer->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $transfer->to_warehouse_uuid,
            'type'         => 'loss', 'reason' => "Lost in transit: {$transfer->transfer_number}", 'reason_code' => 'Lost', 'note' => $note, 'quantity' => -$units, 'before_quantity' => $units, 'after_quantity' => 0, 'status' => 'posted', 'approval_required' => false,
            'meta'         => $transfer->movementReference($item) + ['in_transit' => true],
        ]);
    }

    protected static function locked(StockTransfer $transfer): StockTransfer
    {
        return StockTransfer::where('company_uuid', $transfer->company_uuid)->where('uuid', $transfer->uuid)->lockForUpdate()->firstOrFail();
    }
}
