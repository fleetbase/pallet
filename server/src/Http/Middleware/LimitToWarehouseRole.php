<?php

namespace Fleetbase\Pallet\Http\Middleware;

use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Applies a warehouse's own limits (who works there, as what, and what needs approval) to
 * every write that names a warehouse or a record in one. It only takes away from what
 * somebody's permissions give, and does nothing at a warehouse that sets no limits.
 */
class LimitToWarehouseRole
{
    /** Path after `int/v1/`, as a pattern, with what it asks for and the table `{id}` is in. */
    private const WRITES = [
        '#^inventories/(?<id>[^/]+)/put-away$#'                 => ['move', 'pallet_inventories'],
        '#^inventories/move$#'                                  => ['move', null],
        '#^bin-locations/(?<id>[^/]+)/empty$#'                  => ['move', 'pallet_bin_locations'],
        '#^purchase-orders/(?<id>[^/]+)/receive$#'              => ['receive', 'pallet_purchase_orders'],
        '#^stock-transfers/(?<id>[^/]+)/receive$#'              => ['receive', 'pallet_stock_transfers', 'to_warehouse_uuid'],
        '#^stock-transfers/(?<id>[^/]+)/(approve|ship)$#'       => ['transfer', 'pallet_stock_transfers', 'from_warehouse_uuid'],
        '#^stock-transfers$#'                                   => ['transfer', null, 'from_warehouse_uuid'],
        '#^stock-adjustments$#'                                 => ['adjust', null],
        '#^stock/write-off$#'                                   => ['adjust', null],
        '#^kit-builds(/.+)?$#'                                  => ['adjust', null, 'warehouse'],
        '#^stock-adjustments/(?<id>[^/]+)/(approve|reverse)$#'  => ['adjust', 'pallet_stock_adjustment'],
        '#^sales-orders/(?<id>[^/]+)/fulfill$#'                 => ['pick', 'pallet_sales_orders'],
        '#^pick-lists/(?<id>[^/]+)/(start|complete|assign)$#'   => ['pick', 'pallet_pick_lists'],
        '#^cycle-counts/(?<id>[^/]+)/(start|complete)$#'        => ['count', 'pallet_cycle_counts'],
        '#^cycle-counts/(?<id>[^/]+)/(approve|reject)$#'        => ['approve_counts', 'pallet_cycle_counts'],
        '#^(warehouse-zones|bin-locations)(/(?<id>[^/]+).*)?$#' => ['structure', null],
        '#^warehouses/(?<id>[^/]+)/locations/.+$#'              => ['structure', 'pallet_warehouses'],
    ];

    public function handle(Request $request, \Closure $next)
    {
        if ($request->isMethodSafe() || $request->boolean('dry_run') || Warehouses::runsEverything()) {
            return $next($request);
        }

        $path = (string) preg_replace('#^.*?int/v1/#', '', trim($request->path(), '/'));
        foreach (self::WRITES as $pattern => $rule) {
            if (preg_match($pattern, $path, $parts)) {
                $refusal = $this->refusal($request, $path, $parts['id'] ?? null, $rule[0], $rule[1], $rule[2] ?? 'warehouse_uuid');
                if ($refusal) {
                    return response()->error($refusal, 403);
                }
                break;
            }
        }

        return $next($request);
    }

    private function refusal(Request $request, string $path, ?string $id, string $ability, ?string $table, string $column): ?string
    {
        if (!$table && $id) {
            $table = str_starts_with($path, 'warehouse-zones') ? 'pallet_warehouse_zones' : 'pallet_bin_locations';
        }
        $record = $table && $id ? DB::table($table)->where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
        $named  = $record ? ($table === 'pallet_warehouses' ? $record->uuid : ($record->{$column} ?? null)) : $this->named($request, $column);

        foreach (Warehouse::where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', (array) $named)->orWhereIn('public_id', (array) $named))->get() as $warehouse) {
            $refusal = Warehouses::refusal($warehouse, $ability) ?? $this->over($warehouse, $path, $record);
            if ($refusal) {
                return $refusal;
            }
        }

        return null;
    }

    /** Warehouses a new record or a list of moves names. */
    private function named(Request $request, string $column): array
    {
        $found = [];
        $rows  = [];
        $input = $request->all();
        array_walk_recursive($input, function ($value, $key) use ($column, &$found, &$rows) {
            if ($key === $column && is_string($value)) {
                $found[] = $value;
            } elseif (in_array($key, ['inventory', 'inventory_uuid'], true) && is_string($value)) {
                $rows[] = $value;
            }
        });

        return $found ?: DB::table('pallet_inventories')->where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $rows)->orWhereIn('public_id', $rows))->distinct()->pluck('warehouse_uuid')->all();
    }

    /** Things over a warehouse's limit need somebody with the role it names. */
    private function over(Warehouse $warehouse, string $path, ?object $record): ?string
    {
        if (!$record) {
            return null;
        }
        if (preg_match('#^stock-adjustments/.+/approve$#', $path)) {
            return Warehouses::approvalRefusal($warehouse, 'adjustment', abs((float) ($record->quantity ?? 0)));
        }
        if (preg_match('#^cycle-counts/.+/approve$#', $path)) {
            $lines = DB::table('pallet_cycle_count_items')->where('cycle_count_uuid', $record->uuid)->whereNull('deleted_at')->selectRaw('sum(abs(coalesce(counted_quantity, 0) - coalesce(expected_quantity, 0))) as off, sum(expected_quantity) as expected')->first();

            return Warehouses::approvalRefusal($warehouse, 'count', $lines->expected > 0 ? $lines->off / $lines->expected * 100 : ($lines->off > 0 ? 100 : 0));
        }
        if (preg_match('#^stock-transfers/.+/(approve|ship)$#', $path)) {
            $worth = DB::table('pallet_stock_transfer_items as i')->join('pallet_products as p', 'p.uuid', '=', 'i.product_uuid')->where('i.stock_transfer_uuid', $record->uuid)->whereNull('i.deleted_at')->selectRaw('sum(i.quantity * coalesce(nullif(p.unit_cost, 0), p.unit_price, 0)) as worth')->value('worth');

            return Warehouses::approvalRefusal($warehouse, 'transfer', (float) $worth);
        }

        return null;
    }
}
