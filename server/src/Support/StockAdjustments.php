<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockAdjustment;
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

        return $query->where('product_uuid', data_get($data, 'product_uuid'))
            ->where('warehouse_uuid', data_get($data, 'warehouse_uuid'))
            ->when(data_get($data, 'variant_uuid'), fn ($where, $variant) => $where->where('variant_uuid', $variant), fn ($where) => $where->whereNull('variant_uuid'))
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->first();
    }

    /** Why posting would be refused, or null. */
    public static function refusal(?Inventory $row, string $type, int $requested): ?array
    {
        if (!$row) {
            return in_array($type, self::ADDS) ? null : ['kind' => 'missing', 'message' => 'There is no stock row to remove from or count.'];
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
    public static function approval(int $change, float $value): array
    {
        $units = PalletSettings::get('adjustments.approval_above');
        $worth = PalletSettings::get('adjustments.approval_above_value');
        if (is_numeric($units) && (float) $units > 0 && abs($change) > (float) $units) {
            return ['required' => true, 'reason' => 'It changes ' . abs($change) . " units; more than {$units} needs approval."];
        }
        if (is_numeric($worth) && (float) $worth > 0 && abs($value) > (float) $worth) {
            return ['required' => true, 'reason' => 'It is worth more than the approval limit.'];
        }

        return ['required' => false, 'reason' => null];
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
        $refusal  = self::refusal($row, $type, $requested);
        $approval = self::approval($change, $value);
        $lot      = $row?->lot_number ?: $row?->batch?->batch_number;

        return [
            'dry_run'          => true,
            'on_hand'          => ['before' => $before, 'after' => $after],
            'available'        => ['before' => max(0, $before - $reserved), 'after' => max(0, $after - $reserved)],
            'reserved'         => $reserved,
            'product'          => ['before' => (int) $totals->on_hand, 'after' => (int) $totals->on_hand + $change],
            'product_available'=> ['before' => (int) $totals->available, 'after' => (int) $totals->available + (max(0, $after - $reserved) - max(0, $before - $reserved))],
            'change'           => $change,
            'value'            => $value,
            'value_known'      => $known,
            'currency'         => $product->currency,
            'lot'              => $lot ? ['number' => $lot, 'before' => (int) ($row?->batch?->quantity ?? $before), 'after' => (int) ($row?->batch?->quantity ?? $before) + $change] : null,
            'refusal'          => $refusal['message'] ?? null,
            'refusal_kind'     => $refusal['kind'] ?? null,
            'approval'         => $approval,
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

            $waits      = $preview['approval']['required'] && !data_get($data, 'reversal_of_uuid');
            $adjustment = new StockAdjustment([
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
                'meta'              => ['requested' => $requested],
            ]);
            if (!$waits) {
                self::post($adjustment, $data, $requested);
            }
            $adjustment->save();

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
        if ($refusal = self::refusal($row, $adjustment->type, $requested)) {
            throw new \RuntimeException($refusal['message']);
        }
        $row = $row ?? Inventory::create([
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
        $row->syncAvailableQuantity();
        $row->save();
        $row->recordStockTransaction('adjusted', $after - $before, [
            'adjustment_type' => $adjustment->type,
            'reason'          => $adjustment->reason ?: $adjustment->reason_code,
            'effective_at'    => $adjustment->effective_at?->toIso8601String(),
            'reversal_of'     => $adjustment->reversal_of_uuid,
        ]);

        $adjustment->fill(['inventory_uuid' => $row->uuid, 'before_quantity' => $before, 'after_quantity' => $after, 'quantity' => $after - $before, 'status' => 'posted']);
    }

    public static function approve(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $adjustment = self::waiting($adjustment);
            $requested  = (int) data_get($adjustment->meta, 'requested', abs((int) $adjustment->quantity));
            self::post($adjustment, $adjustment->only(['inventory_uuid', 'product_uuid', 'variant_uuid', 'warehouse_uuid']), $requested);
            $adjustment->fill(['approved_by_uuid' => session('user'), 'approved_at' => now()])->save();
            $adjustment->logAuditEvent(AuditEventType::STOCK_ADJUSTMENT, 'Stock Adjustment Approved', $adjustment->type, $adjustment->reason, ['inventory_uuid' => $adjustment->inventory_uuid], ['on_hand' => $adjustment->before_quantity], ['on_hand' => $adjustment->after_quantity]);

            return $adjustment;
        });
    }

    public static function reject(StockAdjustment $adjustment, ?string $reason): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $reason) {
            $adjustment = self::waiting($adjustment);
            $adjustment->fill(['status' => 'rejected', 'approved_by_uuid' => session('user'), 'approved_at' => now(), 'meta' => array_merge((array) $adjustment->meta, ['rejected_because' => $reason])])->save();
            $adjustment->logAuditEvent(AuditEventType::STOCK_ADJUSTMENT, 'Stock Adjustment Rejected', $adjustment->type, $reason, ['inventory_uuid' => $adjustment->inventory_uuid], ['status' => 'pending'], ['status' => 'rejected']);

            return $adjustment;
        });
    }

    /** The opposite adjustment, linked to the first. Posting is never edited or deleted. */
    public static function reverse(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $adjustment = StockAdjustment::whereKey($adjustment->getKey())->lockForUpdate()->firstOrFail();
            if (($adjustment->status ?? 'posted') !== 'posted') {
                throw new \RuntimeException('Only a posted adjustment can be reversed.');
            }
            if ($adjustment->reversal_of_uuid) {
                throw new \RuntimeException('This is already a reversal.');
            }
            if (StockAdjustment::where('reversal_of_uuid', $adjustment->uuid)->exists()) {
                throw new \RuntimeException('This adjustment was already reversed.');
            }
            $change  = (int) $adjustment->quantity;
            $product = Product::where('uuid', $adjustment->product_uuid)->where('company_uuid', session('company'))->firstOrFail();

            return self::make([
                'inventory_uuid'   => $adjustment->inventory_uuid,
                'product_uuid'     => $adjustment->product_uuid,
                'variant_uuid'     => $adjustment->variant_uuid,
                'warehouse_uuid'   => $adjustment->warehouse_uuid,
                'reason'           => "Reverses {$adjustment->public_id}",
                'reason_code'      => 'Reversal',
                'reversal_of_uuid' => $adjustment->uuid,
            ], $change >= 0 ? 'remove' : 'add', abs($change), $product);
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
