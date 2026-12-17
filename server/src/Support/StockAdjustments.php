<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseMember;
use Fleetbase\Pallet\Notifications\AdjustmentPending;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posting a stock adjustment: what it would write, whether it must wait for approval,
 * and the write itself. A pending adjustment has touched nothing; approving one posts it
 * against the stock as it is then, and a posted one is only ever undone by its opposite.
 */
class StockAdjustments
{
    public const ADDS    = ['add', 'receive', 'found'];
    public const REMOVES = ['remove', 'damage', 'expiry', 'loss'];

    public static function after(string $type, int $before, int $requested): int
    {
        return match (true) {
            in_array($type, self::REMOVES)             => $before - $requested,
            in_array($type, ['correction', 'count'])   => $requested,
            default                                    => $before + $requested,
        };
    }

    /** The stock row an adjustment is for: the one named, else the product's latest in that warehouse. */
    public static function row(array $data): ?Inventory
    {
        $query = Inventory::where('company_uuid', session('company'))->lockForUpdate();
        if ($id = data_get($data, 'inventory_uuid')) {
            return $query->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->first();
        }

        $query->where('product_uuid', data_get($data, 'product_uuid'))
            ->where('warehouse_uuid', data_get($data, 'warehouse_uuid'));
        // a row named by where it is and its lot is that exact row, or a new one
        if ($place = data_get($data, 'new_row')) {
            $lot = trim((string) data_get($place, 'lot_number'));

            return $query->where('bin_location_uuid', data_get($place, 'bin_location_uuid') ?: null)
                ->when($lot !== '', fn ($where) => $where->where(fn ($either) => $either->where('lot_number', $lot)->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', $lot))), fn ($where) => $where->whereNull('lot_number')->whereNull('batch_uuid'))
                ->whereNull('serial_number')
                ->when(data_get($data, 'variant_uuid'), fn ($where, $variant) => $where->where('variant_uuid', $variant), fn ($where) => $where->whereNull('variant_uuid'))
                ->where('status', 'active')
                ->first();
        }

        return $query
            ->when(data_get($data, 'variant_uuid'), fn ($where, $variant) => $where->where('variant_uuid', $variant), fn ($where) => $where->whereNull('variant_uuid'))
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->first();
    }

    /** Why posting would be refused, or null. */
    public static function refusal(?Inventory $row, string $type, int $requested, bool $isNew = false): ?array
    {
        if (!$row) {
            return in_array($type, self::ADDS) || ($isNew && !in_array($type, self::REMOVES)) ? null : ['kind' => 'missing', 'message' => 'There is no stock row to remove from or count.'];
        }
        $after = self::after($type, (int) $row->quantity, $requested);
        if ($after < 0) {
            return ['kind' => 'over', 'message' => "On hand cannot go below zero: the row holds {$row->quantity}."];
        }
        if ($after < (int) $row->reserved_quantity) {
            return ['kind' => 'reserved', 'message' => "{$row->reserved_quantity} of this row are reserved, so on hand cannot go below {$row->reserved_quantity}."];
        }

        return null;
    }

    /**
     * Whether a change of this size waits for someone else, and why.
     *
     * @return array{required: bool, reason: ?string}
     */
    public static function approval(int $change, float $value, ?string $warehouseUuid = null): array
    {
        $units = Warehouses::limit($warehouseUuid, 'adjustment') ?? PalletSettings::get('adjustments.approval_above');
        $worth = PalletSettings::get('adjustments.approval_above_value');
        if (is_numeric($units) && (float) $units > 0 && abs($change) > (float) $units) {
            return ['required' => true, 'reason' => 'It changes ' . abs($change) . " units; more than {$units} needs approval."];
        }
        if (is_numeric($worth) && (float) $worth > 0 && abs($value) > (float) $worth) {
            return ['required' => true, 'reason' => 'It is worth more than the approval limit.'];
        }

        return ['required' => false, 'reason' => null];
    }

    /** What a reason code asks for. @return array{direction: ?string, evidence: string, approval: string, label: ?string} */
    public static function rule(?string $code): array
    {
        $rule = (array) collect((array) PalletSettings::get('adjustments.reason_rules', []))->first(fn ($one) => mb_strtolower((string) ($one['code'] ?? '')) === mb_strtolower((string) $code), []);

        return ['direction' => $rule['direction'] ?? null, 'evidence' => $rule['evidence'] ?? 'none', 'approval' => $rule['approval'] ?? 'limit'];
    }

    /** What the reason asks for and was not given, or null. */
    public static function missing(array $data): ?string
    {
        $code = data_get($data, 'reason_code');

        return match ($code ? self::rule($code)['evidence'] : 'none') {
            'photo'     => array_filter((array) data_get($data, 'files', [])) ? null : "{$code} needs a photo.",
            'note'      => trim((string) data_get($data, 'note')) !== '' ? null : "{$code} needs a note.",
            'reference' => trim((string) data_get($data, 'reference')) !== '' ? null : "{$code} needs a reference.",
            default     => null,
        };
    }

    /** Every write posting would make, without making any. */
    public static function preview(array $data, string $type, int $requested, Product $product): array
    {
        $row      = self::row($data);
        $before   = (int) ($row?->quantity ?? 0);
        $reserved = (int) ($row?->reserved_quantity ?? 0);
        $after    = self::after($type, $before, $requested);
        $change   = $after - $before;
        $totals   = Inventory::where('company_uuid', session('company'))->where('product_uuid', $product->uuid)->selectRaw('COALESCE(SUM(quantity), 0) as on_hand, COALESCE(SUM(available_quantity), 0) as available')->toBase()->first();
        $unitCost = $row?->unit_cost ?? $product->unit_cost;
        $known    = $unitCost !== null && (float) $unitCost > 0;
        $value    = round($change * (float) $unitCost, 2);
        $refusal  = self::refusal($row, $type, $requested, (bool) data_get($data, 'new_row'));
        $damaged  = (int) ($row?->damaged ?? 0);
        $rule     = self::rule(data_get($data, 'reason_code'));
        $approval = match ($rule['approval']) {
            'always' => ['required' => $change !== 0, 'reason' => data_get($data, 'reason_code') . ' always needs approval.'],
            'never'  => ['required' => false, 'reason' => null],
            default  => self::approval($change, $value, $row?->warehouse_uuid ?? data_get($data, 'warehouse_uuid')),
        };
        $lot      = $row?->lot_number ?: $row?->batch?->batch_number ?: (trim((string) data_get($data, 'new_row.lot_number')) ?: null);

        return [
            'dry_run'             => true,
            'on_hand'             => ['before' => $before, 'after' => $after],
            'available'           => ['before' => max(0, $before - $reserved), 'after' => max(0, $after - $reserved)],
            'reserved'            => $reserved,
            'damaged'             => ['before' => $damaged, 'after' => $damaged + self::damage($data, $type, $requested)],
            'holds'               => $row && ($refusal['kind'] ?? null) === 'reserved' ? self::holds($row) : [],
            'limits'              => ['units' => PalletSettings::get('adjustments.approval_above'), 'value' => PalletSettings::get('adjustments.approval_above_value')],
            'product'             => ['before' => (int) $totals->on_hand, 'after' => (int) $totals->on_hand + $change],
            'product_available'   => ['before' => (int) $totals->available, 'after' => (int) $totals->available + (max(0, $after - $reserved) - max(0, $before - $reserved))],
            'change'              => $change,
            'value'               => $value,
            'value_known'         => $known,
            'currency'            => $product->currency,
            'lot'                 => $lot ? ['number' => $lot, 'before' => (int) ($row?->batch?->quantity ?? $before), 'after' => (int) ($row?->batch?->quantity ?? $before) + $change] : null,
            'refusal'             => $refusal['message'] ?? null,
            'refusal_kind'        => $refusal['kind'] ?? null,
            'approval'            => $approval,
            'evidence'            => $rule['evidence'],
            'holds_while_waiting' => $approval['required'] && $change < 0 && $row && PalletSettings::get('adjustments.hold_while_waiting'),
        ];
    }

    /** Make an adjustment: posted now, or recorded as waiting when it is over the limit. */
    public static function make(array $data, string $type, int $requested, Product $product): StockAdjustment
    {
        return DB::transaction(function () use ($data, $type, $requested, $product) {
            $preview = self::preview($data, $type, $requested, $product);
            if ($preview['refusal_kind'] && $preview['refusal_kind'] !== 'missing') {
                throw new \RuntimeException(['over' => 'Stock adjustment cannot reduce inventory below zero.', 'reserved' => 'Stock adjustment cannot reduce on-hand inventory below reserved stock.'][$preview['refusal_kind']]);
            }
            if ($preview['refusal_kind'] === 'missing') {
                throw new \RuntimeException('No matching inventory record was found for this adjustment.');
            }

            if (!data_get($data, 'reversal_of_uuid') && !data_get($data, 'kit_build') && ($missing = self::missing($data))) {
                throw new \RuntimeException($missing);
            }
            // the preview somebody agreed to named what the row held
            $seen = data_get($data, 'expected_before');
            if (is_numeric($seen) && (int) $seen !== $preview['on_hand']['before']) {
                throw new \RuntimeException("The stock changed since the preview: the row held {$seen} and holds {$preview['on_hand']['before']} now. Preview it again.");
            }

            $waits      = $preview['approval']['required'] && !data_get($data, 'is_undo');
            $adjustment = new StockAdjustment([
                'number'            => StockAdjustment::nextNumber(session('company')),
                'group_uuid'        => data_get($data, 'group_uuid'),
                'reference'         => data_get($data, 'reference'),
                'disposal'          => data_get($data, 'disposal'),
                'company_uuid'      => session('company'),
                'created_by_uuid'   => session('user'),
                'product_uuid'      => $product->uuid,
                'variant_uuid'      => data_get($data, 'variant_uuid'),
                'inventory_uuid'    => self::row($data)?->uuid,
                'warehouse_uuid'    => data_get($data, 'warehouse_uuid'),
                'assignee_uuid'     => data_get($data, 'assignee_uuid'),
                'type'              => $type,
                'reason'            => data_get($data, 'reason'),
                'reason_code'       => data_get($data, 'reason_code'),
                'note'              => data_get($data, 'note'),
                'effective_at'      => data_get($data, 'effective_at'),
                'reversal_of_uuid'  => data_get($data, 'reversal_of_uuid'),
                'approval_required' => $waits || (bool) data_get($data, 'approval_required', false),
                'status'            => $waits ? 'pending' : 'posted',
                'before_quantity'   => $preview['on_hand']['before'],
                'after_quantity'    => $preview['on_hand']['after'],
                'quantity'          => $preview['change'],
                'meta'              => array_filter(['requested' => $requested, 'new_row' => data_get($data, 'new_row'), 'undamage' => data_get($data, 'undamage'), 'approval_note' => data_get($data, 'approval_note'), 'approval_reason' => $waits ? $preview['approval']['reason'] : null, 'kit_build' => data_get($data, 'kit_build')], fn ($value) => $value !== null && $value !== ''),
            ]);
            if (!$waits) {
                self::post($adjustment, $data, $requested);
            }
            $adjustment->save();
            if ($waits) {
                self::hold($adjustment);
                self::tell($adjustment);
            }

            if ($files = array_filter((array) data_get($data, 'files', []))) {
                File::where('company_uuid', session('company'))->where(fn ($query) => $query->whereIn('uuid', $files)->orWhereIn('public_id', $files))
                    ->update(['subject_uuid' => $adjustment->uuid, 'subject_type' => StockAdjustment::class]);
            }

            return $adjustment;
        });
    }

    /** Write the stock row and the ledger, and set the adjustment's figures to what happened. */
    protected static function post(StockAdjustment $adjustment, array $data, int $requested): void
    {
        $row = self::row($data);
        $new = data_get($data, 'new_row');
        if ($refusal = self::refusal($row, $adjustment->type, $requested, (bool) $new)) {
            throw new \RuntimeException($refusal['message']);
        }
        $row = $row ?? Inventory::create(($new ? self::place($adjustment, (array) $new) : []) + [
            'company_uuid'       => session('company'),
            'created_by_uuid'    => session('user'),
            'product_uuid'       => $adjustment->product_uuid,
            'variant_uuid'       => $adjustment->variant_uuid,
            'warehouse_uuid'     => $adjustment->warehouse_uuid,
            'quantity'           => 0,
            'reserved_quantity'  => 0,
            'available_quantity' => 0,
            'status'             => 'active',
            'comments'           => $adjustment->reason,
            'received_at'        => now(),
        ]);

        $before        = (int) $row->quantity;
        $after         = self::after($adjustment->type, $before, $requested);
        $row->quantity = $after;
        $row->damaged  = max(0, (int) $row->damaged + self::damage($data, $adjustment->type, $requested));
        $row->syncAvailableQuantity();
        $row->save();
        // the lot's own count follows, so a lot taken to zero does not still say it holds units
        if ($row->batch_uuid && $after !== $before) {
            Batch::where('uuid', $row->batch_uuid)->update(['quantity' => DB::raw('CASE WHEN COALESCE(quantity, 0) + ' . ($after - $before) . ' > 0 THEN COALESCE(quantity, 0) + ' . ($after - $before) . ' ELSE 0 END')]);
        }
        $row->recordStockTransaction('adjusted', $after - $before, [
            'adjustment_type'   => $adjustment->type,
            'reason'            => $adjustment->reason ?: $adjustment->reason_code,
            'reference_number'  => $adjustment->number,
            'adjustment_number' => $adjustment->number,
            'kit_build'         => data_get($adjustment->meta, 'kit_build'),
            'effective_at'      => $adjustment->effective_at?->toIso8601String(),
            'reversal_of'       => $adjustment->reversal_of_uuid,
        ]);

        $adjustment->fill(['inventory_uuid' => $row->uuid, 'before_quantity' => $before, 'after_quantity' => $after, 'quantity' => $after - $before, 'status' => 'posted']);
    }

    /** Keep the units somebody asked to take off, so they are not picked while it waits. */
    protected static function hold(StockAdjustment $adjustment): void
    {
        $units = -1 * (int) $adjustment->quantity;
        $row   = $units > 0 && $adjustment->inventory_uuid ? Inventory::where('uuid', $adjustment->inventory_uuid)->lockForUpdate()->first() : null;
        if (!$row || !PalletSettings::get('adjustments.hold_while_waiting') || (int) $row->available_quantity < $units) {
            return;
        }
        $hold = InventoryReservation::create(['company_uuid' => $adjustment->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $row->product_uuid, 'variant_uuid' => $row->variant_uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $row->warehouse_uuid, 'quantity' => $units, 'status' => 'active', 'type' => 'hard', 'held_for' => $adjustment->number, 'meta' => ['source' => 'pallet', 'never_expires' => true, 'adjustment_uuid' => $adjustment->uuid]]);
        Holds::reserve($row, $units, Holds::reference($hold) + ['reason' => 'Waiting for approval', 'reference_number' => $adjustment->number]);
    }

    /** The hold of a waiting adjustment. */
    public static function held(StockAdjustment $adjustment): ?InventoryReservation
    {
        return InventoryReservation::where('inventory_uuid', $adjustment->inventory_uuid)->where('status', 'active')->where('meta->adjustment_uuid', $adjustment->uuid)->first();
    }

    protected static function letGo(StockAdjustment $adjustment, string $why): void
    {
        $hold = self::held($adjustment);
        $hold && Holds::release($hold, null, $why);
    }

    /** Who can decide: the warehouse's managers, or the administrators where it has none. @return Collection<int, User> */
    public static function approvers(?string $warehouseUuid): Collection
    {
        $ids = $warehouseUuid ? WarehouseMember::where('warehouse_uuid', $warehouseUuid)->where('role', 'manager')->pluck('user_uuid')->push(Warehouse::where('uuid', $warehouseUuid)->value('manager_uuid'))->filter()->unique() : collect();
        $ids = $ids->isNotEmpty() ? $ids : CompanyUser::where('company_uuid', session('company'))->get()->filter(fn ($person) => $person->hasRole('Administrator'))->pluck('user_uuid');

        return User::whereIn('uuid', $ids)->get();
    }

    /** Why this person may not decide it, or null. */
    public static function cannotDecide(StockAdjustment $adjustment): ?string
    {
        if (Warehouses::runsEverything()) {
            return null;
        }
        if ($adjustment->created_by_uuid === session('user')) {
            return 'Someone other than the person who asked has to decide this.';
        }
        $people = self::approvers($adjustment->warehouse_uuid);

        return $people->isEmpty() || $people->contains('uuid', session('user')) ? null : 'This waits for ' . $people->pluck('name')->join(', ', ' or ') . '.';
    }

    protected static function tell(StockAdjustment $adjustment): void
    {
        try {
            $people = $adjustment->assignee_uuid ? User::where('uuid', $adjustment->assignee_uuid)->get() : self::approvers($adjustment->warehouse_uuid);
            $people->where('uuid', '!=', session('user'))->each(fn ($person) => $person->notify(new AdjustmentPending($adjustment)));
        } catch (\Throwable $failed) {
            // nobody's stock waits on a message getting through
            report($failed);
        }
    }

    /** Units an adjustment books as damaged; reversing one takes them off again. */
    protected static function damage(array $data, string $type, int $requested): int
    {
        return $type === 'damage' ? $requested : -1 * (int) data_get($data, 'undamage', 0);
    }

    /** What is reserved on a row, with the orders it is for. @return array<int, array<string, mixed>> */
    protected static function holds(Inventory $row): array
    {
        $stale = ProductChanges::staleHolds($row->product_uuid)->pluck('uuid');

        return InventoryReservation::with('salesOrder')->where('inventory_uuid', $row->uuid)->where('status', 'active')->get()
            ->map(fn ($hold) => ['id' => $hold->public_id, 'quantity' => (int) $hold->quantity, 'order' => $hold->salesOrder?->order_number ?: $hold->salesOrder?->public_id, 'stale' => $stale->contains($hold->uuid)])->values()->all();
    }

    /** Where a new row goes: its location and its lot, which is made when there is none by that number. */
    protected static function place(StockAdjustment $adjustment, array $place): array
    {
        $product = Product::where('uuid', $adjustment->product_uuid)->firstOrFail();
        if (!$product->mayBeStockedIn($adjustment->warehouse_uuid)) {
            throw new \RuntimeException("{$product->name} may not be stocked in that warehouse. Its edit sheet says where it may.");
        }
        $bin     = data_get($place, 'bin_location_uuid') ? BinLocation::where('company_uuid', session('company'))->where('warehouse_uuid', $adjustment->warehouse_uuid)->where('uuid', $place['bin_location_uuid'])->first() : null;
        if (data_get($place, 'bin_location_uuid') && !$bin) {
            throw new \RuntimeException('That location is not in this warehouse.');
        }
        $number  = trim((string) data_get($place, 'lot_number'));
        $expires = data_get($place, 'expires_at') ?: null;
        $batch   = $number !== '' ? Batch::firstOrCreate(['company_uuid' => session('company'), 'product_uuid' => $product->uuid, 'batch_number' => $number], ['created_by_uuid' => session('user'), 'quantity' => 0, 'expiry_date_at' => $expires]) : null;

        return ['bin_location_uuid' => $bin?->uuid, 'zone_uuid' => $bin?->zone_uuid, 'batch_uuid' => $batch?->uuid, 'lot_number' => $number ?: null, 'expiry_date_at' => $expires ?? $batch?->expiry_date_at, 'unit_cost' => $product->unit_cost];
    }

    public static function approve(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $adjustment = self::waiting($adjustment);
            $requested  = (int) data_get($adjustment->meta, 'requested', abs((int) $adjustment->quantity));
            self::letGo($adjustment, "{$adjustment->number} approved");
            self::post($adjustment, $adjustment->only(['inventory_uuid', 'product_uuid', 'variant_uuid', 'warehouse_uuid']) + ['new_row' => data_get($adjustment->meta, 'new_row'), 'undamage' => data_get($adjustment->meta, 'undamage')], $requested);
            $adjustment->fill(['approved_by_uuid' => session('user'), 'approved_at' => now()])->save();
            $adjustment->logAuditEvent(AuditEventType::STOCK_ADJUSTMENT, 'Stock Adjustment Approved', $adjustment->type, $adjustment->reason, ['inventory_uuid' => $adjustment->inventory_uuid], ['on_hand' => $adjustment->before_quantity], ['on_hand' => $adjustment->after_quantity]);

            return $adjustment;
        });
    }

    public static function reject(StockAdjustment $adjustment, ?string $reason): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $reason) {
            $adjustment = self::waiting($adjustment);
            self::letGo($adjustment, "{$adjustment->number} rejected");
            $adjustment->fill(['status' => 'rejected', 'approved_by_uuid' => session('user'), 'approved_at' => now(), 'meta' => array_merge((array) $adjustment->meta, ['rejected_because' => $reason])])->save();
            $adjustment->logAuditEvent(AuditEventType::STOCK_ADJUSTMENT, 'Stock Adjustment Rejected', $adjustment->type, $reason, ['inventory_uuid' => $adjustment->inventory_uuid], ['status' => 'pending'], ['status' => 'rejected']);

            return $adjustment;
        });
    }

    /** Taking back one's own posting moments later is an undo; anything else goes through the same limits. */
    public static function isUndo(StockAdjustment $adjustment): bool
    {
        $at = $adjustment->approved_at ?? $adjustment->created_at;

        return ($adjustment->approved_by_uuid ?? $adjustment->created_by_uuid) === session('user') && $at && $at->gt(now()->subMinutes(5));
    }

    /** Why it cannot be reversed, or null. */
    public static function irreversible(StockAdjustment $adjustment): ?string
    {
        return match (true) {
            ($adjustment->status ?? 'posted') !== 'posted'                                                                                                                  => 'Only a posted adjustment can be reversed.',
            (bool) $adjustment->reversal_of_uuid                                                                                                                            => 'This is already a reversal.',
            StockAdjustment::where('reversal_of_uuid', $adjustment->uuid)->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'rejected'))->exists() => 'This adjustment was already reversed.',
            default                                                                                                                                                         => null,
        };
    }

    /**
     * The opposite adjustment, linked to the first. Posting is never edited or deleted.
     *
     * @param array{reason_code?: ?string, note?: ?string, dry_run?: bool} $with
     */
    public static function reverse(StockAdjustment $adjustment, array $with = []): StockAdjustment|array
    {
        return DB::transaction(function () use ($adjustment, $with) {
            $adjustment = StockAdjustment::whereKey($adjustment->getKey())->lockForUpdate()->firstOrFail();
            if ($why = self::irreversible($adjustment)) {
                throw new \RuntimeException($why);
            }
            $change  = (int) $adjustment->quantity;
            $product = Product::where('uuid', $adjustment->product_uuid)->where('company_uuid', session('company'))->firstOrFail();

            $data    = [
                'inventory_uuid'   => $adjustment->inventory_uuid,
                'product_uuid'     => $adjustment->product_uuid,
                'variant_uuid'     => $adjustment->variant_uuid,
                'warehouse_uuid'   => $adjustment->warehouse_uuid,
                'reason'           => 'Reverses ' . ($adjustment->number ?: $adjustment->public_id),
                'reason_code'      => ($with['reason_code'] ?? null) ?: 'Reversal',
                'note'             => $with['note'] ?? null,
                'is_undo'          => self::isUndo($adjustment),
                'reversal_of_uuid' => $adjustment->uuid,
                'undamage'         => $adjustment->type === 'damage' ? abs($change) : null,
            ];
            $type = $change >= 0 ? 'remove' : 'add';

            return empty($with['dry_run']) ? self::make($data, $type, abs($change), $product) : ['is_undo' => $data['is_undo']] + self::preview($data, $type, abs($change), $product);
        });
    }

    protected static function waiting(StockAdjustment $adjustment): StockAdjustment
    {
        $adjustment = StockAdjustment::whereKey($adjustment->getKey())->lockForUpdate()->firstOrFail();
        if ($adjustment->status !== 'pending') {
            throw new \RuntimeException('This adjustment is not waiting for approval.');
        }

        return $adjustment;
    }
}
