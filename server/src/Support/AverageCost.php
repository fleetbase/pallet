<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\CostHistory;
use Illuminate\Support\Facades\DB;

/**
 * A product's moving average cost: what the units on hand cost, weighted, and a line in
 * `pallet_cost_history` for every receipt or landed cost that changed it. It is worked out
 * from the stock rows, so moves and transfers cannot make it drift.
 */
class AverageCost
{
    /** @return array{on_hand: int, average: ?float} */
    public static function now(string $product, ?string $variant = null): array
    {
        $cost = 'coalesce(i.unit_cost, v.unit_cost, p.unit_cost)';
        $sum  = DB::table('pallet_inventories as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 'i.variant_uuid')
            ->where('i.company_uuid', session('company'))->where('i.product_uuid', $product)->where('i.variant_uuid', $variant)->whereNull('i.deleted_at')->where('i.quantity', '>', 0)
            ->selectRaw("coalesce(sum(i.quantity), 0) as units, sum(case when {$cost} > 0 then i.quantity else 0 end) as priced, sum(case when {$cost} > 0 then i.quantity * {$cost} else 0 end) as worth")->first();

        return ['on_hand' => (int) $sum->units, 'average' => (int) $sum->priced > 0 ? round((float) $sum->worth / (int) $sum->priced, 4) : null];
    }

    /** What the average becomes when units come in at a cost. */
    public static function after(array $before, int $units, ?float $cost): ?float
    {
        if (!$cost || $units <= 0) {
            return $before['average'];
        }
        if ($before['average'] === null || $before['on_hand'] <= 0) {
            return round($cost, 4);
        }

        return round(($before['on_hand'] * $before['average'] + $units * $cost) / ($before['on_hand'] + $units), 4);
    }

    /**
     * Keep what just changed, after the stock rows were written.
     *
     * @param array{type: string, uuid: string, label: string, order?: ?string, quantity: int, unit_cost: ?float} $source
     */
    public static function keep(string $product, ?string $variant, array $before, array $source): CostHistory
    {
        $now = self::now($product, $variant);
        DB::table($variant ? 'pallet_product_variants' : 'pallet_products')->where('uuid', $variant ?: $product)->update(['average_cost' => $now['average']]);

        return CostHistory::create([
            'company_uuid' => session('company'), 'product_uuid' => $product, 'variant_uuid' => $variant, 'purchase_order_uuid' => $source['order'] ?? null, 'source_type' => $source['type'], 'source_uuid' => $source['uuid'], 'label' => $source['label'],
            'quantity'     => $source['quantity'], 'unit_cost' => $source['unit_cost'], 'on_hand' => $source['type'] === 'receipt' ? $before['on_hand'] : $now['on_hand'], 'average_before' => $before['average'], 'average_after' => $now['average'], 'currency' => PalletSettings::currency(), 'created_by_uuid' => session('user'),
        ]);
    }

    /** The rows the Costs tab and a product's cost history show, newest first. */
    public static function history(array $by, int $limit = 50): array
    {
        return CostHistory::with('product')->where('company_uuid', session('company'))->when($by['order'] ?? null, fn ($query, $order) => $query->where('purchase_order_uuid', $order))->when($by['product'] ?? null, fn ($query, $product) => $query->where('product_uuid', $product))
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($row) => ['uuid' => $row->uuid, 'at' => $row->created_at?->toIso8601String(), 'product' => $row->product?->name, 'product_id' => $row->product?->public_id, 'type' => $row->source_type, 'label' => $row->label, 'quantity' => (int) $row->quantity, 'unit_cost' => $row->unit_cost, 'on_hand' => (int) $row->on_hand, 'average_before' => $row->average_before, 'average_after' => $row->average_after, 'currency' => $row->currency])->all();
    }
}
