<?php

namespace Fleetbase\Pallet\Http\Middleware;

use Fleetbase\Pallet\Support\Access;
use Illuminate\Http\Request;

/**
 * The permission each of Pallet's console routes needs. The platform's own guard covers controllers
 * that serve one model; Pallet's screens mostly have their own, so they are named here. What has a
 * permission of its own is listed; the rest is view, create, update or delete of what the path starts with.
 */
class RequirePermission
{
    /** What the first part of a path is about. Anything not here (search, scan, setup) is open to whoever is signed in. */
    private const RESOURCES = [
        'products'               => 'product', 'change-sets' => 'product', 'product-categories' => 'product', 'kit-builds' => 'product',
        'price-lists'            => 'supplier', 'suppliers' => 'supplier',
        'warehouses'             => 'warehouse', 'warehouse-zones' => 'warehouse-zone', 'bin-locations' => 'bin-location',
        'inventories'            => 'inventory', 'stock' => 'inventory', 'stock-ledger' => 'stock-transaction', 'stock-transactions' => 'stock-transaction',
        'stock-adjustments'      => 'stock-adjustment', 'stock-transfers' => 'stock-transfer', 'transfers' => 'stock-transfer',
        'cycle-counts'           => 'cycle-count', 'cycle-count-items' => 'cycle-count', 'counts' => 'cycle-count',
        'batches'                => 'batch', 'lots' => 'batch',
        'inventory-reservations' => 'inventory-reservation', 'holds' => 'inventory-reservation',
        'purchase-orders'        => 'purchase-order', 'receipts' => 'purchase-order', 'discrepancies' => 'purchase-order', 'supplier-returns' => 'purchase-order', 'landed-costs' => 'purchase-order',
        'sales-orders'           => 'sales-order', 'waves' => 'wave', 'pick-lists' => 'pick-list', 'pick-list-items' => 'pick-list',
        'picking'                => 'pick-list', 'packing' => 'sales-order', 'shipments' => 'sales-order', 'sales-returns' => 'sales-order',
        'audits'                 => 'audit',
    ];

    /** Paths after `int/v1/` with a permission of their own. `null` leaves it to the code that does it, or to being signed in. */
    private const EXACT = [
        '#^products/import#'                                                    => 'import product',
        '#^products/export$#'                                                   => 'export product',
        '#^products/[^/]+/(archive|restore)$#'                                  => '$1 product',
        '#^products/[^/]+/(assemble|disassemble)$#'                             => 'create stock-adjustment',
        '#^kit-builds#'                                                         => 'create stock-adjustment',
        '#^inventories/(move|[^/]+/put-away)$#'                                 => 'move inventory',
        '#^bin-locations/[^/]+/empty$#'                                         => 'move inventory',
        '#^stock/write-off$#'                                                   => 'create stock-adjustment',
        '#^stock-adjustments/[^/]+/(approve|reject)$#'                          => 'approve stock-adjustment',
        '#^stock-adjustments/[^/]+/reverse$#'                                   => 'reverse stock-adjustment',
        '#^stock-transfers/[^/]+/(approve|reject)$#'                            => 'approve stock-transfer',
        '#^stock-transfers/[^/]+/(ship|receive)$#'                              => '$1 stock-transfer',
        '#^cycle-counts/[^/]+/(approve|reject)$#'                               => 'approve cycle-count',
        '#^cycle-counts/[^/]+/(start|complete)$#'                               => 'count cycle-count',
        '#^warehouses/[^/]+/locations/.+$#'                                     => 'update warehouse',
        '#^purchase-orders/[^/]+/(approve|reject)$#'                            => 'approve purchase-order',
        '#^purchase-orders/[^/]+/(send|mark-sent)$#'                            => 'send purchase-order',
        '#^purchase-orders/[^/]+/(receive|receiving.*|returns|discrepancies)$#' => 'receive purchase-order',
        '#^(discrepancies|supplier-returns)/.+$#'                               => 'receive purchase-order',
        '#^purchase-orders/[^/]+/(close|close-short|reopen)$#'                  => 'close purchase-order',
        '#^purchase-orders/[^/]+/cancel$#'                                      => 'cancel purchase-order',
        '#^purchase-orders/(check|reorder/plan|settings/test|pdf)$#'            => 'view purchase-order',
        '#^purchase-orders/(draft|submit)$#'                                    => 'create purchase-order',
        '#^sales-orders/[^/]+/(approve|reject)$#'                               => 'approve sales-order',
        '#^sales-orders/[^/]+/(allocate|pick|pack|ship|return|cancel)$#'        => '$1 sales-order',
        '#^sales-orders/[^/]+/fulfill$#'                                        => 'ship sales-order',
        '#^sales-orders/allocate$#'                                             => 'allocate sales-order',
        '#^sales-orders/[^/]+/(release|reserve|decide|substitute|transfer)$#'   => 'allocate sales-order',
        '#^sales-orders/[^/]+/(cancel-units|put-back|close-short)$#'            => 'cancel sales-order',
        '#^sales-orders/(check|preview|pdf)$#'                                  => 'view sales-order',
        '#^sales-orders/[^/]+/(plan|review)$#'                                  => 'view sales-order',
        // deciding and withdrawing differ, so the controller asks
        '#^sales-orders/[^/]+/approval$#'                                 => null,
        '#^sales-orders/price-lists$#'                                    => 'update setting',
        '#^sales-orders/customers$#'                                      => 'create sales-order',
        '#^lots/[^/]+/recall-notices$#'                                   => 'recall batch',
        '#^sales-orders/draft$#'                                          => 'create sales-order',
        '#^picking/waves/preview$#'                                       => 'view wave',
        '#^picking/waves$#'                                               => 'create wave',
        '#^picking/waves/.+$#'                                            => 'update wave',
        '#^picking/lists$#'                                               => 'create pick-list',
        '#^picking/lists/[^/]+$#'                                         => 'update pick-list',
        '#^picking/lists/[^/]+/(hand-over|cancel)$#'                      => 'update pick-list',
        '#^picking/lists/.+$#'                                            => 'pick sales-order',
        '#^packing/.+$#'                                                  => 'pack sales-order',
        '#^shipments/.+$#'                                                => 'ship sales-order',
        '#^sales-returns/.+$#'                                            => 'return sales-order',
        '#^pick-lists/[^/]+/(start|complete)$#'                           => 'pick sales-order',
    ];

    public function handle(Request $request, \Closure $next)
    {
        $permission = self::needed($request->method(), (string) preg_replace('#^.*?int/v1/#', '', trim($request->path(), '/')), $request->boolean('dry_run'));
        // not installed: nothing is guarded yet, as for every extension
        if ($permission && Access::isInstalled() && ($refusal = Access::refusal($permission))) {
            // the platform reads either of these as reading
            $list = str_starts_with($permission, 'view ') ? 'list ' . substr($permission, 5) : null;
            if (!$list || !Access::can($list)) {
                return response()->error($refusal, 403);
            }
        }

        return $next($request);
    }

    public static function needed(string $method, string $path, bool $isDry = false): ?string
    {
        $resource = self::RESOURCES[strtok($path, '/')] ?? null;
        if (!$resource) {
            return null;
        }
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || $isDry) {
            return "view {$resource}";
        }
        foreach (self::EXACT as $pattern => $permission) {
            if (preg_match($pattern, $path, $parts)) {
                return $permission === null ? null : str_replace('$1', $parts[1] ?? '', $permission);
            }
        }

        // a new record is made at the top; anything below one changes it
        return match (true) {
            $method === 'POST' && !str_contains($path, '/')                  => "create {$resource}",
            $method === 'DELETE' && substr_count($path, '/') <= 1            => "delete {$resource}",
            default                                                          => "update {$resource}",
        };
    }
}
