<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::prefix(config('pallet.api.routing.prefix', 'pallet'))->namespace('Fleetbase\Pallet\Http\Controllers')->group(
    function ($router) {
        /*
        |--------------------------------------------------------------------------
        | Consumable Pallet API Routes
        |--------------------------------------------------------------------------
        |
        | End-user API routes that the SDK and customer applications interface with.
        | These authenticate with an organization API credential via `fleetbase.api`,
        | address records by public id, and are versioned independently of the
        | console's internal routes.
        |
        | NOTE: company scoping on these routes comes from PalletFilter, not from
        | Filter::apply()'s queryForPublic() hook — that hook is gated behind
        | Http::isPublicRequest(), which only matches URIs beginning `v1/` and so
        | never fires for Pallet's package-prefixed `pallet/v1/...` routes.
        */
        $router->group(
            ['prefix' => 'v1', 'middleware' => ['fleetbase.api'], 'namespace' => 'Api\v1'],
            function ($router) {
                $router->group(['prefix' => 'products'], function ($router) {
                    $router->post('/', 'ProductController@create');
                    $router->get('/', 'ProductController@query');
                    $router->get('{id}', 'ProductController@find');
                    $router->put('{id}', 'ProductController@update');
                    $router->patch('{id}', 'ProductController@update');
                    $router->delete('{id}', 'ProductController@delete');
                });

                $router->group(['prefix' => 'warehouses'], function ($router) {
                    $router->post('/', 'WarehouseController@create');
                    $router->get('/', 'WarehouseController@query');
                    $router->get('{id}', 'WarehouseController@find');
                    $router->put('{id}', 'WarehouseController@update');
                    $router->patch('{id}', 'WarehouseController@update');
                    $router->delete('{id}', 'WarehouseController@delete');
                });

                $router->group(['prefix' => 'purchase-orders'], function ($router) {
                    $router->post('/', 'PurchaseOrderController@create');
                    $router->get('/', 'PurchaseOrderController@query');
                    $router->get('{id}', 'PurchaseOrderController@find');
                    $router->put('{id}', 'PurchaseOrderController@update');
                    $router->patch('{id}', 'PurchaseOrderController@update');
                    $router->delete('{id}', 'PurchaseOrderController@delete');
                    $router->post('{id}/receive', 'PurchaseOrderController@receive');
                });

                $router->group(['prefix' => 'sales-orders'], function ($router) {
                    $router->post('/', 'SalesOrderController@create');
                    $router->get('/', 'SalesOrderController@query');
                    $router->get('{id}', 'SalesOrderController@find');
                    $router->put('{id}', 'SalesOrderController@update');
                    $router->patch('{id}', 'SalesOrderController@update');
                    $router->delete('{id}', 'SalesOrderController@delete');
                    $router->post('{id}/fulfill', 'SalesOrderController@fulfill');
                });

                $router->group(['prefix' => 'product-variants'], function ($router) {
                    $router->post('/', 'ProductVariantController@create');
                    $router->get('/', 'ProductVariantController@query');
                    $router->get('{id}', 'ProductVariantController@find');
                    $router->put('{id}', 'ProductVariantController@update');
                    $router->patch('{id}', 'ProductVariantController@update');
                    $router->delete('{id}', 'ProductVariantController@delete');
                });

                $router->group(['prefix' => 'warehouse-zones'], function ($router) {
                    $router->post('/', 'WarehouseZoneController@create');
                    $router->get('/', 'WarehouseZoneController@query');
                    $router->get('{id}', 'WarehouseZoneController@find');
                    $router->put('{id}', 'WarehouseZoneController@update');
                    $router->patch('{id}', 'WarehouseZoneController@update');
                    $router->delete('{id}', 'WarehouseZoneController@delete');
                });

                $router->group(['prefix' => 'bin-locations'], function ($router) {
                    $router->post('/', 'BinLocationController@create');
                    $router->get('/', 'BinLocationController@query');
                    $router->get('{id}', 'BinLocationController@find');
                    $router->put('{id}', 'BinLocationController@update');
                    $router->patch('{id}', 'BinLocationController@update');
                    $router->delete('{id}', 'BinLocationController@delete');
                });

                // The lifecycle is exposed as transitions, not a settable status:
                // shipping deducts from the source, receiving credits the destination,
                // and cancelling an in-transit transfer restores what was shipped.
                $router->group(['prefix' => 'stock-transfers'], function ($router) {
                    $router->post('/', 'StockTransferController@create');
                    $router->get('/', 'StockTransferController@query');
                    $router->get('{id}', 'StockTransferController@find');
                    $router->delete('{id}', 'StockTransferController@delete');
                    $router->post('{id}/approve', 'StockTransferController@approve');
                    $router->post('{id}/ship', 'StockTransferController@ship');
                    $router->post('{id}/receive', 'StockTransferController@receive');
                    $router->post('{id}/cancel', 'StockTransferController@cancel');
                });

                $router->group(['prefix' => 'suppliers'], function ($router) {
                    $router->post('/', 'SupplierController@create');
                    $router->get('/', 'SupplierController@query');
                    $router->get('{id}', 'SupplierController@find');
                    $router->put('{id}', 'SupplierController@update');
                    $router->patch('{id}', 'SupplierController@update');
                    $router->delete('{id}', 'SupplierController@delete');
                });

                // No update or delete: an adjustment is a ledger entry describing
                // something that happened. Correcting one means making another.
                $router->group(['prefix' => 'stock-adjustments'], function ($router) {
                    $router->post('/', 'StockAdjustmentController@create');
                    $router->get('/', 'StockAdjustmentController@query');
                    $router->get('{id}', 'StockAdjustmentController@find');
                });

                // Read-only: batches are produced by receiving stock.
                $router->group(['prefix' => 'batches'], function ($router) {
                    $router->get('/', 'BatchController@query');
                    $router->get('{id}', 'BatchController@find');
                });

                // Read-only: audit entries are written by the system as operations happen.
                $router->group(['prefix' => 'audits'], function ($router) {
                    $router->get('/', 'AuditController@query');
                    $router->get('{id}', 'AuditController@find');
                });

                // Read-only: stock levels follow from receipts, fulfilments, transfers
                // and adjustments rather than being set directly.
                $router->group(['prefix' => 'inventory'], function ($router) {
                    $router->get('availability', 'InventoryController@availability');
                    $router->get('/', 'InventoryController@query');
                    $router->get('{id}', 'InventoryController@find');
                });
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Internal API Routes
        |--------------------------------------------------------------------------
        |
        | Primary internal routes for the Fleetbase console.
        */
        $router->prefix(config('pallet.api.routing.internal_prefix', 'int'))->group(
            function ($router) {
                $router->group(
                    ['prefix' => 'v1', 'middleware' => ['fleetbase.protected']],
                    function ($router) {
                        $router->get('search', 'SearchController@search');

                        /*
                        |--------------------------------------------------------------
                        | Audit Trail — Read-Only
                        |--------------------------------------------------------------
                        | Audit entries are immutable and written programmatically by
                        | the system. Only index and show are permitted via the API.
                        | The event-types endpoint returns available filter categories.
                        */
                        // Stock movement ledger — read-only, see StockTransactionController
                        $router->get('stock-transactions', 'StockTransactionController@queryRecord');
                        $router->get('stock-transactions/{id}', 'StockTransactionController@find');

                        $router->get('audits', 'AuditController@index');
                        $router->get('audits/event-types', 'AuditController@eventTypes');
                        $router->get('audits/counts', 'AuditController@counts');
                        $router->get('audits/{id}', 'AuditController@show');

                        /*
                        |--------------------------------------------------------------
                        | Batches
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('batches', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                        });

                        /*
                        |--------------------------------------------------------------
                        | Inventory
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('inventories', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('counts', $controller('counts'));
                            $router->get('by-location', $controller('byLocation'));
                        });
                        $router->post('inventories/{id}/put-away', 'InventoryController@putAway');
                        $router->get('setup', 'SetupController@show');
                        $router->get('report-templates', 'ReportTemplateController@index');
                        $router->get('settings', 'SettingsController@show');
                        $router->put('settings', 'SettingsController@update');
                        $router->post('settings/apply-hold-expiry', 'SettingsController@applyHoldExpiry');
                        $router->get('batches/{id}/trace', 'BatchController@trace');
                        $router->post('batches/{id}/quarantine', 'BatchController@quarantine');

                        /*
                        |--------------------------------------------------------------
                        | Products
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('products', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('counts', $controller('counts'));
                            // before {id}, which would take these words for a product
                            $router->get('check', 'ProductFlowController@check');
                            $router->get('next-codes', 'ProductFlowController@nextCodes');
                            $router->get('deleted', 'ProductFlowController@deleted');
                        });
                        $router->post('products/bulk', 'ProductBulkController@update');
                        $router->post('products/bulk/end', 'ProductBulkController@end');
                        $router->get('change-sets/{id}', 'ProductBulkController@show');
                        $router->post('change-sets/{id}/undo', 'ProductBulkController@undo');
                        $router->post('products/import', 'ProductImportController@upload');
                        $router->get('products/import/template', 'ProductImportController@template');
                        $router->get('products/import/{id}', 'ProductImportController@show');
                        $router->put('products/import/{id}', 'ProductImportController@review');
                        $router->post('products/import/{id}/commit', 'ProductImportController@commit');
                        $router->post('products/export', 'ProductImportController@export');
                        $router->get('products/{id}/insight', 'ProductController@insight');
                        foreach (['availability', 'stock', 'movements', 'activity', 'ending', 'kit'] as $section) {
                            $router->get("products/{id}/{$section}", "ProductFlowController@{$section}");
                        }
                        $router->put('products/{id}/warehouse-settings', 'ProductFlowController@warehouseSettings');
                        $router->post('products/{id}/comments', 'ProductFlowController@comment');
                        $router->post('products/{id}/kit', 'ProductFlowController@convertToKit');
                        $router->put('products/{id}/kit-rules', 'ProductFlowController@kitRules');
                        $router->post('products/{id}/labels', 'ProductFlowController@labelled');
                        foreach (['duplicate', 'archive', 'restore', 'tracking', 'assemble', 'disassemble'] as $flow) {
                            $router->post("products/{id}/{$flow}", "ProductFlowController@{$flow}");
                        }
                        // Suppliers of a product, with their terms
                        $router->get('products/{product}/suppliers', 'ProductSupplierController@index');
                        $router->post('products/{product}/suppliers', 'ProductSupplierController@store');
                        $router->put('products/{product}/suppliers/{row}', 'ProductSupplierController@update');
                        $router->delete('products/{product}/suppliers/{row}', 'ProductSupplierController@destroy');
                        // Storefront link
                        $router->get('products/{id}/storefront', 'ProductStorefrontController@show');
                        $router->get('products/{id}/storefront/search', 'ProductStorefrontController@candidates');
                        $router->get('products/{id}/storefront/choices', 'ProductStorefrontController@choices');
                        $router->post('products/{id}/storefront/create', 'ProductStorefrontController@createProduct');
                        $router->post('products/{id}/storefront/link', 'ProductStorefrontController@link');
                        $router->post('products/{id}/storefront/unlink', 'ProductStorefrontController@unlink');
                        $router->post('products/{id}/storefront/sync', 'ProductStorefrontController@sync');
                        $router->put('products/{id}/storefront/rules', 'ProductStorefrontController@rules');
                        $router->get('products/{id}/storefront/variants', 'ProductStorefrontController@variants');
                        $router->put('products/{id}/storefront/variants', 'ProductStorefrontController@mapVariants');
                        // Variants in bulk
                        $router->get('products/{product}/options', 'ProductVariantController@options');
                        $router->patch('products/{product}/variants', 'ProductVariantController@bulk');
                        $router->post('products/{product}/variants/generate', 'ProductVariantController@generate');
                        $router->post('products/{product}/variants/reassign', 'ProductVariantController@reassign');
                        $router->post('products/{product}/variants/undo', 'ProductVariantController@undo');
                        // Pallet's own categories
                        $router->get('product-categories', 'ProductCategoryController@index');
                        $router->post('product-categories', 'ProductCategoryController@store');
                        $router->put('product-categories/{id}', 'ProductCategoryController@change');
                        $router->post('product-categories/{id}/move', 'ProductCategoryController@move');
                        $router->post('product-categories/{id}/merge', 'ProductCategoryController@merge');
                        $router->post('product-categories/{id}/remove', 'ProductCategoryController@remove');
                        $router->get('products/{product}/variants', 'ProductVariantController@index');
                        $router->get('products/{id}/usage', 'ProductController@usage');
                        $router->post('products/{product}/variants', 'ProductVariantController@store');
                        $router->put('products/{product}/variants/{variant}', 'ProductVariantController@update');
                        $router->delete('products/{product}/variants/{variant}', 'ProductVariantController@destroy');
                        $router->get('products/{product}/components', 'ProductKitComponentController@index');
                        $router->post('products/{product}/components', 'ProductKitComponentController@store');
                        $router->put('products/{product}/components/{component}', 'ProductKitComponentController@update');
                        $router->delete('products/{product}/components/{component}', 'ProductKitComponentController@destroy');

                        /*
                        |--------------------------------------------------------------
                        | Sales Orders + Line Items
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('sales-orders', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                            $router->get('allocation', $controller('allocationSummary'));
                            $router->get('backorders', $controller('backorders'));
                        });
                        // Fulfill workflow
                        $router->post('sales-orders/{id}/fulfill', 'SalesOrderController@fulfill');
                        $router->get('sales-orders/{id}/allocation', 'SalesOrderController@allocation');
                        $router->post('sales-orders/{id}/cancel', 'SalesOrderController@cancel');
                        $router->post('sales-orders/{id}/close-short', 'SalesOrderController@closeShort');
                        // Nested line-item routes for Sales Orders
                        $router->get('sales-orders/{salesOrder}/items', 'SalesOrderItemController@index');
                        $router->post('sales-orders/{salesOrder}/items', 'SalesOrderItemController@store');
                        $router->put('sales-orders/{salesOrder}/items/{item}', 'SalesOrderItemController@update');
                        $router->delete('sales-orders/{salesOrder}/items/{item}', 'SalesOrderItemController@destroy');

                        /*
                        |--------------------------------------------------------------
                        | Purchase Orders + Line Items
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('purchase-orders', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        // Receive workflow
                        $router->post('purchase-orders/{id}/receive', 'PurchaseOrderController@receive');
                        $router->post('purchase-orders/{id}/cancel', 'PurchaseOrderController@cancel');
                        $router->post('purchase-orders/{id}/close-short', 'PurchaseOrderController@closeShort');
                        // Nested line-item routes for Purchase Orders
                        $router->get('purchase-orders/{purchaseOrder}/items', 'PurchaseOrderItemController@index');
                        $router->post('purchase-orders/{purchaseOrder}/items', 'PurchaseOrderItemController@store');
                        $router->put('purchase-orders/{purchaseOrder}/items/{item}', 'PurchaseOrderItemController@update');
                        $router->delete('purchase-orders/{purchaseOrder}/items/{item}', 'PurchaseOrderItemController@destroy');

                        /*
                        |--------------------------------------------------------------
                        | Stock Adjustments
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('stock-adjustments', function ($router, $controller) {
                            $router->get('counts', $controller('counts'));
                        });
                        foreach (['approve', 'reject', 'reverse'] as $decision) {
                            $router->post("stock-adjustments/{id}/{$decision}", "StockAdjustmentController@{$decision}");
                        }

                        /*
                        |--------------------------------------------------------------
                        | Suppliers
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('suppliers', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                        });

                        /*
                        |--------------------------------------------------------------
                        | Warehouses
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('warehouses', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->get('warehouses/{id}/overview', 'WarehouseController@overview');
                        $router->get('warehouses/{id}/tree', 'WarehouseController@tree');
                        $router->post('warehouses/{id}/locations/bulk', 'WarehouseController@bulkLocations');
                        $router->get('warehouses/{id}/docks', 'WarehouseController@docks');
                        $router->post('warehouses/{id}/docks', 'WarehouseController@createDock');
                        $router->patch('warehouses/{id}/docks/{dock}', 'WarehouseController@updateDock');
                        $router->delete('warehouses/{id}/docks/{dock}', 'WarehouseController@deleteDock');
                        $router->fleetbaseRoutes('warehouse-zones', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->fleetbaseRoutes('bin-locations', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });

                        /*
                        |--------------------------------------------------------------
                        | WMS Operations
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('inventory-reservations', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->post('inventory-reservations/{id}/release', 'InventoryReservationController@release');
                        $router->post('inventory-reservations/{id}/fulfill', 'InventoryReservationController@fulfill');

                        $router->fleetbaseRoutes('waves', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->post('waves/{id}/start', 'WaveController@start');
                        $router->post('waves/{id}/release', 'WaveController@release');
                        $router->post('waves/{id}/complete', 'WaveController@complete');
                        $router->post('waves/{id}/orders', 'WaveController@addOrders');
                        $router->post('waves/{id}/cancel', 'WaveController@cancel');

                        $router->fleetbaseRoutes('pick-lists', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->post('pick-lists/from-orders', 'PickListController@fromOrders');
                        $router->post('pick-lists/{id}/start', 'PickListController@start');
                        $router->post('pick-lists/{id}/assign', 'PickListController@assign');
                        $router->post('pick-lists/{id}/complete', 'PickListController@complete');
                        $router->post('pick-lists/{id}/cancel', 'PickListController@cancel');
                        $router->fleetbaseRoutes('pick-list-items', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                        });
                        $router->post('pick-list-items/{id}/picked', 'PickListItemController@markPicked');
                        $router->post('pick-list-items/{id}/short', 'PickListItemController@markShort');

                        $router->fleetbaseRoutes('cycle-counts', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                            $router->post('from-inventory', $controller('fromInventory'));
                        });
                        $router->post('cycle-counts/{id}/start', 'CycleCountController@start');
                        $router->post('cycle-counts/{id}/complete', 'CycleCountController@complete');
                        $router->post('cycle-counts/{id}/approve', 'CycleCountController@approve');
                        $router->post('cycle-counts/{id}/reject', 'CycleCountController@reject');
                        $router->post('cycle-counts/{id}/reveal-expected', 'CycleCountController@revealExpected');
                        $router->fleetbaseRoutes('cycle-count-items', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                        });
                        $router->post('cycle-count-items/{id}/record-count', 'CycleCountItemController@recordCount');

                        $router->fleetbaseRoutes('stock-transfers', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->post('stock-transfers/{id}/approve', 'StockTransferController@approve');
                        $router->post('stock-transfers/{id}/ship', 'StockTransferController@ship');
                        $router->post('stock-transfers/{id}/receive', 'StockTransferController@receive');
                        $router->post('stock-transfers/{id}/cancel', 'StockTransferController@cancel');
                        $router->post('stock-transfers/{id}/resolve', 'StockTransferController@resolve');
                        $router->fleetbaseRoutes('stock-transfer-items', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                        });

                        /*
                        |--------------------------------------------------------------
                        | Storefront Inventory Integration
                        |--------------------------------------------------------------
                        */
                        $router->prefix('storefront')->group(function ($router) {
                            $router->get('inventory/resolve', 'StorefrontInventoryController@resolve');
                            $router->get('inventory/availability', 'StorefrontInventoryController@availability');
                            $router->post('inventory/availability-batch', 'StorefrontInventoryController@availabilityBatch');
                            $router->post('inventory/link', 'StorefrontInventoryController@link');
                            $router->post('inventory/unlink', 'StorefrontInventoryController@unlink');
                            $router->post('inventory/reserve', 'StorefrontInventoryController@reserve');
                            $router->post('inventory/reserve-batch', 'StorefrontInventoryController@reserveBatch');
                            $router->get('inventory/reservations/context', 'StorefrontInventoryController@contextReservations');
                            $router->post('inventory/reservations/release-context', 'StorefrontInventoryController@releaseContext');
                            $router->post('inventory/reservations/commit-context', 'StorefrontInventoryController@commitContext');
                            $router->post('inventory/reservations/release-batch', 'StorefrontInventoryController@releaseBatch');
                            $router->post('inventory/reservations/commit-batch', 'StorefrontInventoryController@commitBatch');
                            $router->post('inventory/reservations/{id}/release', 'StorefrontInventoryController@release');
                            $router->post('inventory/reservations/{id}/commit', 'StorefrontInventoryController@commit');
                        });

                        /*
                        |--------------------------------------------------------------
                        | Dashboard Metrics
                        |--------------------------------------------------------------
                        | Read-only aggregated data endpoints consumed by the Pallet
                        | dashboard widgets. All are scoped to the authenticated company.
                        */
                        $router->prefix('metrics')->group(function ($router) {
                            $router->get('kpis', 'MetricsController@kpis');
                            $router->get('overview', 'MetricsController@overview');
                            $router->get('movements', 'MetricsController@movements');
                            $router->get('on-hand-trend', 'MetricsController@onHandTrend');
                            $router->get('work-queues', 'MetricsController@workQueues');
                            $router->get('inventory-health', 'MetricsController@inventoryHealth');
                            $router->get('warehouse-utilization', 'MetricsController@warehouseUtilization');
                            $router->get('stock-movement', 'MetricsController@stockMovement');
                            $router->get('fulfillment-workload', 'MetricsController@fulfillmentWorkload');
                            $router->get('reorder-risk', 'MetricsController@reorderRisk');
                            $router->get('inventory-summary', 'MetricsController@inventorySummary');
                            $router->get('low-stock', 'MetricsController@lowStock');
                            $router->get('po-status', 'MetricsController@poStatus');
                            $router->get('so-status', 'MetricsController@soStatus');
                            $router->get('stock-value', 'MetricsController@stockValue');
                            $router->get('expiring-stock', 'MetricsController@expiringStock');
                            $router->get('top-products', 'MetricsController@topProducts');
                            $router->get('utilisation', 'MetricsController@utilisation');
                            $router->get('activity', 'MetricsController@activity');
                        });
                    }
                );
            }
        );
    }
);
