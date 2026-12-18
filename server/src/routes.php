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

        // What a link in a purchasing email opens without signing in; the token is the only way in.
        $router->group(['middleware' => ['throttle:60,1']], function ($router) {
            $router->get('purchase-confirmations/{token}', 'PurchasePublicController@order');
            $router->post('purchase-confirmations/{token}', 'PurchasePublicController@confirm');
            $router->get('purchase-approvals/{token}', 'PurchasePublicController@approval');
            $router->post('purchase-approvals/{token}', 'PurchasePublicController@decide');
            $router->get('sales-substitutes/{token}', 'SalesPublicController@show');
            $router->post('sales-substitutes/{token}', 'SalesPublicController@answer');
        });

        // Where a carrier tells Pallet what happened to a booking. Nobody is signed in: the account is in the address and its
        // driver checks the carrier's signature (see docs/carriers.md).
        $router->group(['middleware' => ['throttle:240,1']], function ($router) {
            $router->match(['get', 'post', 'put', 'patch'], 'carriers/{carrier}/webhook/{account}', 'CarrierController@webhook');
        });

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
                    ['prefix' => 'v1', 'middleware' => ['fleetbase.protected', Fleetbase\Pallet\Http\Middleware\RequirePermission::class]],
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
                        $router->get('inventories/put-away-queue', 'StockMoveController@queue');
                        $router->post('inventories/move', 'StockMoveController@move');
                        $router->fleetbaseRoutes('inventories', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('counts', $controller('counts'));
                            $router->get('by-location', $controller('byLocation'));
                        });
                        $router->get('scan', 'StockMoveController@scan');
                        $router->post('inventories/{id}/put-away', 'StockMoveController@putAway');
                        $router->get('inventories/{id}/suggest-location', 'StockMoveController@suggest');
                        $router->get('inventories/{id}/check-location', 'StockMoveController@check');
                        $router->get('bin-locations/{id}/contents', 'StockMoveController@contents');
                        $router->post('bin-locations/{id}/empty', 'StockMoveController@emptyLocation');
                        $router->get('setup', 'SetupController@show');
                        $router->get('report-templates', 'ReportTemplateController@index');
                        $router->get('settings', 'SettingsController@show');
                        $router->put('settings', 'SettingsController@update');
                        $router->post('settings/apply-hold-expiry', 'SettingsController@applyHoldExpiry');
                        // carriers that extensions brought, and the organization's accounts with them
                        $router->get('carriers', 'CarrierController@index');
                        $router->post('carriers/accounts', 'CarrierController@store');
                        $router->put('carriers/accounts/{id}', 'CarrierController@update');
                        $router->delete('carriers/accounts/{id}', 'CarrierController@destroy');
                        $router->post('carriers/accounts/{id}/test', 'CarrierController@check');
                        $router->get('printers', 'PrinterController@index');
                        $router->post('printers', 'PrinterController@store');
                        $router->post('printers/zpl', 'PrinterController@zpl');
                        $router->put('printers/{id}', 'PrinterController@update');
                        $router->delete('printers/{id}', 'PrinterController@destroy');
                        $router->post('printers/{id}/test', 'PrinterController@testLabel');
                        $router->post('printers/{id}/print', 'PrinterController@print');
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
                            $router->get('editor', 'ProductEditController@show');
                        });
                        $router->put('products/{id}/files', 'ProductEditController@files');
                        $router->post('products/{id}/recount-lots', 'ProductEditController@recountLots');
                        $router->post('products/bulk', 'ProductBulkController@update');
                        $router->post('products/bulk/end', 'ProductBulkController@end');
                        $router->get('change-sets/{id}', 'ProductBulkController@show');
                        $router->post('change-sets/{id}/undo', 'ProductBulkController@undo');
                        $router->post('products/import', 'ProductImportController@upload');
                        $router->get('products/import/template', 'ProductImportController@template');
                        $router->get('products/import/last', 'ProductImportController@last');
                        $router->get('products/import/{id}', 'ProductImportController@show');
                        $router->put('products/import/{id}', 'ProductImportController@review');
                        $router->post('products/import/{id}/commit', 'ProductImportController@commit');
                        $router->put('products/import/{id}/mapping', 'ProductImportController@useMapping');
                        $router->post('products/import/{id}/mapping', 'ProductImportController@saveMapping');
                        $router->get('products/import/{id}/problems', 'ProductImportController@problems');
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
                        // Variants in bulk
                        $router->get('products/{product}/options', 'ProductVariantController@options');
                        $router->put('products/{product}/options', 'ProductVariantController@saveOptions');
                        $router->get('products/{id}/people', 'ProductFlowController@people');
                        $router->put('products/{product}/supplier-rules', 'ProductSupplierController@rules');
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
                        $router->put('products/{product}/components', 'ProductKitComponentController@arrange');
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
                            $router->get('table', 'SellingController@index');
                            $router->get('table/counts', 'SellingController@counts');
                            $router->get('table/export', 'SellingController@export');
                            $router->get('table/manifest', 'SellingController@manifest');
                            $router->get('short-lines', 'SellingController@shortLines');
                            $router->get('form', 'SellingController@form');
                            $router->get('customers', 'SellingController@customers');
                            $router->post('customers', 'SellingController@addCustomer');
                            $router->put('customers/{customer}', 'SellingController@saveCustomer');
                            $router->put('customers/{customer}/terms', 'SellingController@terms');
                            $router->put('price-lists', 'SellingController@priceLists');
                            $router->get('products', 'SellingController@products');
                            $router->get('short', 'SellingController@short');
                            $router->post('check', 'SellingController@check');
                            $router->post('preview', 'SellingController@preview');
                            $router->post('templates', 'SellingController@saveTemplate');
                            $router->delete('templates/{template}', 'SellingController@removeTemplate');
                            $router->post('allocate', 'SellingController@allocateMany');
                            $router->post('pdf', 'SellingController@pdf');
                            $router->post('draft', 'SellingController@store');
                        });
                        $router->get('sales-orders/{id}/document', 'SellingController@show');
                        $router->put('sales-orders/{id}/draft', 'SellingController@update');
                        $router->delete('sales-orders/{id}/draft', 'SellingController@destroy');
                        $router->post('sales-orders/{id}/review', 'SellingController@review');
                        $router->post('sales-orders/{id}/place', 'SellingController@place');
                        $router->post('sales-orders/{id}/duplicate', 'SellingController@duplicate');
                        $router->post('sales-orders/{id}/hold', 'SellingController@hold');
                        $router->post('sales-orders/{id}/resume', 'SellingController@resume');
                        $router->post('sales-orders/{id}/plan', 'SellingController@plan');
                        $router->post('sales-orders/{id}/allocate', 'SellingController@allocate');
                        $router->post('sales-orders/{id}/release', 'SellingController@release');
                        $router->get('sales-orders/{id}/decision', 'SellingController@decision');
                        $router->post('sales-orders/{id}/decide', 'SellingController@decide');
                        $router->post('sales-orders/{id}/substitute', 'SellingController@substitute');
                        $router->post('sales-orders/{id}/transfer', 'SellingController@transfer');
                        $router->get('sales-orders/{id}/reservable', 'SellingController@reservable');
                        $router->post('sales-orders/{id}/reserve', 'SellingController@reserve');
                        $router->post('sales-orders/{id}/credit', 'SellingController@credit');
                        $router->post('sales-orders/{id}/approval', 'SellingController@approval');
                        $router->get('sales-orders/{id}/cancellable', 'SellingController@cancellable');
                        $router->post('sales-orders/{id}/cancel-units', 'SellingController@cancelUnits');
                        $router->post('sales-orders/{id}/put-back', 'SellingController@putBack');
                        $router->get('sales-orders/{id}/activity', 'SellingController@activity');
                        $router->post('sales-orders/{id}/comments', 'SellingController@comment');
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
                            $router->get('table', 'PurchasingController@index');
                            $router->get('table/counts', 'PurchasingController@counts');
                            $router->get('table/export', 'PurchasingController@export');
                            $router->get('form', 'PurchasingController@form');
                            $router->get('suppliers', 'PurchasingController@suppliers');
                            $router->get('products', 'PurchasingController@products');
                            $router->get('receive-into', 'PurchasingController@receiveInto');
                            $router->get('buyers', 'PurchasingController@buyers');
                            $router->get('reorder', 'PurchasingController@reorder');
                            $router->get('settings', 'PurchasingController@settings');
                            $router->post('settings/test', 'PurchasingController@test');
                            $router->post('reorder/plan', 'PurchasingController@plan');
                            $router->post('bulk', 'PurchasingController@bulk');
                            $router->post('check', 'PurchasingController@check');
                            $router->post('draft', 'PurchasingController@store');
                            $router->post('submit', 'PurchasingController@submitMany');
                            $router->post('remind', 'PurchasingController@remind');
                            $router->post('expected', 'PurchasingController@expected');
                            $router->post('pdf', 'PurchasingController@pdf');
                        });
                        $router->group(['prefix' => 'purchase-orders/{id}'], function ($router) {
                            $router->get('document', 'PurchasingController@show');
                            $router->put('draft', 'PurchasingController@update');
                            $router->delete('draft', 'PurchasingController@destroy');
                            $router->post('duplicate', 'PurchasingController@duplicate');
                            $router->get('activity', 'PurchasingController@activity');
                            $router->get('activity/export', 'PurchasingController@exportActivity');
                            $router->post('comments', 'PurchasingController@comment');
                            $router->get('attachments', 'PurchasingController@attachments');
                            $router->put('attachments/{file}', 'PurchasingController@attachment');
                            $router->delete('attachments/{file}', 'PurchasingController@detach');
                            $router->get('submission', 'PurchasingController@submission');
                            $router->post('submit', 'PurchasingController@submit');
                            $router->post('approve', 'PurchasingController@approve');
                            $router->post('reject', 'PurchasingController@reject');
                            $router->post('withdraw', 'PurchasingController@withdraw');
                            $router->post('remind-approver', 'PurchasingController@remindApprover');
                            $router->get('email', 'PurchasingController@email');
                            $router->post('send', 'PurchasingController@send');
                            $router->post('mark-sent', 'PurchasingController@markSent');
                            $router->post('confirm', 'PurchasingController@confirm');
                            $router->get('revisions', 'PurchasingController@revisions');
                            $router->post('revision/review', 'PurchasingController@review');
                            $router->post('revision', 'PurchasingController@revise');
                        });
                        // Receive workflow
                        $router->post('purchase-orders/{id}/receive', 'PurchaseOrderController@receive');
                        $router->post('purchase-orders/{id}/cancel', 'PurchaseOrderController@cancel');
                        $router->post('purchase-orders/{id}/close-short', 'PurchaseOrderController@closeShort');
                        $router->group(['prefix' => 'purchase-orders/{id}'], function ($router) {
                            $router->get('receiving', 'ReceivingController@sheet');
                            $router->put('receiving', 'ReceivingController@draft');
                            $router->delete('receiving', 'ReceivingController@discard');
                            $router->get('receiving/scan', 'ReceivingController@scan');
                            $router->post('receiving/serials', 'ReceivingController@serials');
                            $router->get('receiving/places', 'ReceivingController@places');
                            $router->post('receiving/review', 'ReceivingController@review');
                            $router->post('receiving/post', 'ReceivingController@post');
                            $router->post('receiving/ask', 'ReceivingController@ask');
                            $router->get('receiving/blind-list', 'ReceivingController@blindList');
                            $router->get('receipts', 'ReceivingController@receipts');
                            $router->get('discrepancies', 'ReceivingController@discrepancies');
                            $router->post('discrepancies', 'ReceivingController@report');
                            $router->get('returnable', 'ReceivingController@returnable');
                            $router->post('returns', 'ReceivingController@saveReturn');
                            $router->get('costs', 'ReceivingController@costs');
                            $router->post('costs/preview', 'ReceivingController@previewCosts');
                            $router->post('costs', 'ReceivingController@postCosts');
                            $router->get('closing', 'ReceivingController@closing');
                            $router->post('close', 'ReceivingController@close');
                            $router->post('reopen', 'ReceivingController@reopen');
                        });
                        $router->get('receipts/{receipt}', 'ReceivingController@receipt');
                        $router->get('receipts/{receipt}/labels', 'ReceivingController@labels');
                        $router->post('receipts/{receipt}/reverse', 'ReceivingController@reverse');
                        $router->post('discrepancies/{discrepancy}/resolve', 'ReceivingController@resolve');
                        $router->get('supplier-returns/{return}', 'ReceivingController@showReturn');
                        $router->get('supplier-returns/{return}/note', 'ReceivingController@returnNote');
                        $router->post('supplier-returns/{return}/{step}', 'ReceivingController@stepReturn')->whereIn('step', ['ship', 'credit', 'cancel']);
                        $router->post('landed-costs/{cost}/reverse', 'ReceivingController@reverseCost');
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
                            $router->get('table', 'AdjustmentRegisterController@index');
                            $router->get('table/counts', 'AdjustmentRegisterController@counts');
                            $router->get('table/export', 'AdjustmentRegisterController@export');
                        });
                        $router->post('stock-adjustments/{id}/approve', 'StockAdjustmentController@approve');
                        $router->post('stock-adjustments/{id}/reject', 'StockAdjustmentController@reject');
                        $router->post('stock-adjustments/{id}/reverse', 'StockAdjustmentController@reverse');
                        $router->get('stock-adjustments/{id}/document', 'AdjustmentRegisterController@show');
                        $router->post('stock-adjustments/{id}/comments', 'AdjustmentRegisterController@comment');
                        $router->put('stock-adjustments/{id}/details', 'AdjustmentRegisterController@details');

                        // Stock on hand, the ledger behind it, and kits made from it
                        $router->get('stock', 'StockController@index');
                        $router->get('stock/counts', 'StockController@counts');
                        $router->get('stock/export', 'StockController@export');
                        $router->put('stock/reorder', 'StockController@reorder');
                        $router->post('stock/write-off', 'StockController@writeOff');
                        $router->get('stock/{id}', 'StockController@show');
                        $router->get('stock-ledger', 'StockLedgerController@index');
                        $router->get('stock-ledger/counts', 'StockLedgerController@counts');
                        $router->get('stock-ledger/export', 'StockLedgerController@export');
                        $router->get('stock-ledger/reconcile', 'StockLedgerController@reconcile');
                        $router->post('stock-ledger/reconcile/archive', 'StockLedgerController@archive');
                        $router->get('stock-ledger/{id}', 'StockLedgerController@show');
                        $router->get('kit-builds', 'KitBuildController@index');
                        $router->get('kit-builds/counts', 'KitBuildController@counts');
                        $router->get('kit-builds/plan', 'KitBuildController@plan');
                        $router->post('kit-builds', 'KitBuildController@store');
                        $router->get('kit-builds/{id}', 'KitBuildController@show');
                        $router->put('kit-builds/{id}', 'KitBuildController@update');
                        $router->delete('kit-builds/{id}', 'KitBuildController@destroy');
                        $router->post('kit-builds/{id}/pick', 'KitBuildController@pick');
                        $router->post('kit-builds/{id}/build', 'KitBuildController@post');

                        /*
                        |--------------------------------------------------------------
                        | Suppliers
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('suppliers', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('table', 'SupplierDocumentController@table');
                            $router->get('table/counts', 'SupplierDocumentController@counts');
                            $router->get('table/export', 'SupplierDocumentController@export');
                            $router->get('form', 'SupplierDocumentController@form');
                            $router->post('form', 'SupplierDocumentController@store');
                            $router->get('alike', 'SupplierDocumentController@alike');
                            $router->post('import', 'SupplierDocumentController@import');
                        });
                        $router->group(['prefix' => 'suppliers/{id}'], function ($router) {
                            $router->get('document', 'SupplierDocumentController@show');
                            $router->put('document', 'SupplierDocumentController@update');
                            $router->post('status', 'SupplierDocumentController@status');
                            $router->get('activity', 'SupplierDocumentController@activity');
                            $router->get('performance', 'SupplierDocumentController@performance');
                            $router->get('products', 'SupplierDocumentController@products');
                            $router->get('products/export', 'SupplierDocumentController@exportProducts');
                            $router->put('products/{product}', 'SupplierDocumentController@saveProduct');
                            $router->delete('products/{product}', 'SupplierDocumentController@removeProduct');
                            $router->post('price-lists', 'SupplierDocumentController@startPrices');
                            $router->put('price-lists/{session}', 'SupplierDocumentController@adjustPrices');
                            $router->post('price-lists/{session}/apply', 'SupplierDocumentController@applyPrices');
                            $router->get('orders', 'SupplierDocumentController@orders');
                            $router->post('orders/assign', 'SupplierDocumentController@assign');
                            $router->get('documents', 'SupplierDocumentController@documents');
                            $router->put('documents/{file}', 'SupplierDocumentController@changeDocument');
                            $router->delete('documents/{file}', 'SupplierDocumentController@removeDocument');
                        });

                        /*
                        |--------------------------------------------------------------
                        | Warehouses
                        |--------------------------------------------------------------
                        */
                        $router->fleetbaseRoutes('warehouses', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                            foreach (['table', 'counts', 'map', 'check', 'timezone'] as $read) {
                                $router->get($read, "WarehouseDocumentController@{$read}");
                            }
                            $router->get('table/export', 'WarehouseDocumentController@exportTable');
                            $router->get('people', 'WarehouseSetupController@people');
                            $router->post('default', 'WarehouseDocumentController@makeDefault');
                            $router->post('form', 'WarehouseDocumentController@store');
                        });
                        $router->get('warehouses/{id}/overview', 'WarehouseController@overview');
                        $router->get('warehouses/{id}/tree', 'WarehouseController@tree');
                        $router->post('warehouses/{id}/locations/bulk', 'WarehouseController@bulkLocations');
                        $router->post('warehouses/{id}/locations/{change}', 'WarehouseSetupController@locations')->whereIn('change', ['capacity', 'unblock', 'retire', 'restore']);
                        $router->get('warehouses/{id}/document', 'WarehouseDocumentController@show');
                        foreach (['performance', 'structure', 'stock', 'flow', 'activity', 'form', 'links'] as $read) {
                            $router->get("warehouses/{id}/{$read}", "WarehouseDocumentController@{$read}");
                        }
                        $router->get('warehouses/{id}/stock-summary', 'WarehouseDocumentController@stockSummary');
                        $router->get('warehouses/{id}/default', 'WarehouseDocumentController@defaultInfo');
                        $router->put('warehouses/{id}/form', 'WarehouseDocumentController@update');
                        $router->post('warehouses/{id}/status', 'WarehouseDocumentController@status');
                        $router->post('warehouses/{id}/comments', 'WarehouseDocumentController@comment');
                        $router->get('warehouses/{id}/docks', 'WarehouseSetupController@docks');
                        $router->post('warehouses/{id}/docks', 'WarehouseSetupController@saveDock');
                        $router->patch('warehouses/{id}/docks/{dock}', 'WarehouseSetupController@saveDock');
                        $router->delete('warehouses/{id}/docks/{dock}', 'WarehouseSetupController@deleteDock');
                        $router->get('warehouses/{id}/appointment-subjects', 'WarehouseSetupController@subjects');
                        $router->post('warehouses/{id}/appointments', 'WarehouseSetupController@saveAppointment');
                        $router->patch('warehouses/{id}/appointments/{appointment}', 'WarehouseSetupController@saveAppointment');
                        $router->post('warehouses/{id}/appointments/{appointment}/{step}', 'WarehouseSetupController@appointmentStep');
                        $router->patch('warehouses/{id}/lanes/{location}', 'WarehouseSetupController@lane');
                        $router->put('warehouses/{id}/settings/{group}', 'WarehouseSetupController@settings')->whereIn('group', ['docks', 'access', 'labels']);
                        $router->get('warehouses/{id}/team', 'WarehouseSetupController@team');
                        $router->post('warehouses/{id}/team', 'WarehouseSetupController@saveMember');
                        $router->patch('warehouses/{id}/team/{member}', 'WarehouseSetupController@saveMember');
                        $router->delete('warehouses/{id}/team/{member}', 'WarehouseSetupController@removeMember');
                        $router->get('warehouses/{id}/rules', 'WarehouseSetupController@rules');
                        $router->put('warehouses/{id}/rules', 'WarehouseSetupController@saveRules');
                        $router->post('warehouses/{id}/rules/test', 'WarehouseSetupController@testRules');
                        $router->get('warehouses/{id}/labels', 'WarehouseSetupController@labels');
                        $router->get('warehouses/{id}/qr', 'WarehouseSetupController@qr');
                        $router->post('warehouses/{id}/print-jobs', 'WarehouseSetupController@printed');
                        $router->patch('warehouses/{id}/print-jobs/{job}', 'WarehouseSetupController@printJob');
                        $router->put('warehouses/{id}/floor-plan', 'FloorPlanController@save');
                        $router->delete('warehouses/{id}/floor-plan', 'FloorPlanController@clear');
                        $router->get('bin-locations/floor-plan', 'FloorPlanController@show');
                        $router->post('warehouse-zones/save', 'LocationFlowController@saveZone');
                        $router->get('warehouse-zones/{id}/insight', 'LocationFlowController@zone');
                        $router->post('warehouse-zones/{id}/remove', 'LocationFlowController@removeZone');
                        foreach (['table', 'counts', 'tree', 'floor', 'choose', 'room'] as $read) {
                            $router->get("bin-locations/{$read}", "LocationFlowController@{$read}");
                        }
                        foreach (['bulk', 'save', 'capacity', 'barcodes', 'block', 'unblock', 'retire', 'restore'] as $change) {
                            $router->post("bin-locations/{$change}", "LocationFlowController@{$change}");
                        }
                        $router->get('bin-locations/{id}/insight', 'LocationFlowController@location');
                        $router->get('bin-locations/{id}/movements', 'LocationFlowController@movements');
                        foreach (['redirect', 'uncount', 'plan', 'move'] as $change) {
                            $router->post("bin-locations/{id}/{$change}", "LocationFlowController@{$change}");
                        }
                        $router->fleetbaseRoutes('warehouse-zones', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });
                        $router->fleetbaseRoutes('bin-locations', function ($router, $controller) {
                            $router->delete('bulk-delete', $controller('bulkDelete'));
                            $router->get('status-counts', $controller('statusCounts'));
                        });

                        /*
                        | Stock on its way or held back: the lists, documents and steps of
                        | transfers, counts, lots and reservations.
                        */
                        foreach (['transfers' => 'TransferController', 'counts' => 'CountController', 'lots' => 'LotController', 'holds' => 'HoldController'] as $path => $controller) {
                            $router->get($path, "{$controller}@index");
                            $router->get("{$path}/counts", "{$controller}@counts");
                            $router->get("{$path}/export", "{$controller}@export");
                        }
                        $router->get('transfers/low', 'TransferController@low');
                        $router->post('transfers/preview', 'TransferController@preview');
                        $router->post('transfers/read-lines', 'TransferController@readLines');
                        $router->post('transfers', 'TransferController@save');
                        $router->get('transfers/{id}', 'TransferController@show');
                        $router->put('transfers/{id}', 'TransferController@save');
                        $router->get('transfers/{id}/ledger', 'TransferController@ledger');
                        $router->get('transfers/{id}/receiving', 'TransferController@receiving');
                        foreach (['submit', 'approve', 'reject', 'cancel', 'pick', 'ship', 'receive', 'resolve'] as $step) {
                            $router->post("transfers/{id}/{$step}", "TransferController@{$step}");
                        }
                        $router->get('counts/programme', 'CountController@programme');
                        $router->put('counts/programme', 'CountController@saveProgramme');
                        $router->get('counts/scopes', 'CountController@scopes');
                        $router->get('counts/variance', 'CountController@variance');
                        $router->get('counts/variance/export', 'CountController@exportVariance');
                        $router->post('counts/preview', 'CountController@preview');
                        $router->post('counts', 'CountController@store');
                        $router->get('counts/{id}', 'CountController@show');
                        $router->get('counts/{id}/people', 'CountController@people');
                        $router->get('counts/{id}/screen', 'CountController@countScreen');
                        $router->post('counts/{id}/skip-recount', 'CountController@skipRecount');
                        foreach (['assign', 'start', 'record', 'skip', 'reveal', 'recount', 'post', 'reject'] as $step) {
                            $router->post("counts/{id}/{$step}", "CountController@{$step}");
                        }
                        $router->get('lots/expiry/{product}', 'LotController@expiry');
                        $router->put('lots/expiry/{product}', 'LotController@expiryRules');
                        $router->get('lots/quality', 'LotController@quality');
                        $router->get('lots/quality/counts', 'LotController@qualityCounts');
                        $router->get('lots/quality/export', 'LotController@exportQuality');
                        $router->get('lots/quality/{row}', 'LotController@inspection');
                        $router->post('lots/quality/{row}', 'LotController@inspect');
                        $router->post('lots/quality/{row}/hold', 'LotController@quarantine');
                        $router->get('lots/{id}', 'LotController@show');
                        $router->put('lots/{id}', 'LotController@update');
                        $router->get('lots/{id}/movements', 'LotController@movements');
                        $router->get('lots/{id}/trace', 'LotController@trace');
                        $router->get('lots/{id}/trace/export', 'LotController@exportTrace');
                        $router->get('lots/{id}/recall-notices', 'LotController@notices');
                        $router->post('lots/{id}/recall-notices', 'LotController@notify');
                        foreach (['status', 'retag', 'split', 'certificate'] as $step) {
                            $router->post("lots/{id}/{$step}", "LotController@{$step}");
                        }
                        $router->get('holds/subjects', 'HoldController@subjects');
                        $router->post('holds/preview', 'HoldController@preview');
                        $router->post('holds/release', 'HoldController@releaseMany');
                        $router->post('holds', 'HoldController@store');
                        $router->get('holds/{id}', 'HoldController@show');
                        $router->get('holds/{id}/choices', 'HoldController@choices');
                        $router->post('holds/{id}/release', 'HoldController@release');
                        $router->post('holds/{id}/allocate', 'HoldController@allocate');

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

                        // waves and pick lists as the screens use them; the resources below are the API
                        $router->group(['prefix' => 'picking'], function ($router) {
                            $router->get('waves', 'PickingController@waves');
                            $router->post('waves', 'PickingController@createWave');
                            $router->get('waves/stats', 'PickingController@waveStats');
                            $router->get('waves/form', 'PickingController@waveForm');
                            $router->post('waves/preview', 'PickingController@preview');
                            $router->post('waves/templates', 'PickingController@saveTemplate');
                            $router->delete('waves/templates/{id}', 'PickingController@deleteTemplate');
                            $router->get('waves/{id}', 'PickingController@wave');
                            $router->get('waves/{id}/releasing', 'PickingController@releasing');
                            $router->post('waves/{id}/release', 'PickingController@release');
                            $router->post('waves/{id}/complete', 'PickingController@completeWave');
                            $router->post('waves/{id}/cancel', 'PickingController@cancelWave');
                            $router->get('staff', 'PickingController@staff');
                            $router->get('lists', 'PickingController@lists');
                            $router->post('lists', 'PickingController@makeLists');
                            $router->get('lists/stats', 'PickingController@listStats');
                            $router->get('lists/{id}', 'PickingController@show');
                            $router->put('lists/{id}', 'PickingController@edit');
                            $router->get('lists/{id}/summary', 'PickingController@summary');
                            $router->get('lists/{id}/short', 'PickingController@shortPlan');
                            $router->post('lists/{id}/start', 'PickingController@start');
                            $router->post('lists/{id}/pause', 'PickingController@pause');
                            $router->post('lists/{id}/hand-over', 'PickingController@handOver');
                            $router->post('lists/{id}/scan', 'PickingController@scan');
                            $router->post('lists/{id}/pick', 'PickingController@pick');
                            $router->post('lists/{id}/skip', 'PickingController@skip');
                            $router->post('lists/{id}/short', 'PickingController@short');
                            $router->post('lists/{id}/complete', 'PickingController@complete');
                            $router->post('lists/{id}/cancel', 'PickingController@dropList');
                        });
                        $router->group(['prefix' => 'packing'], function ($router) {
                            $router->get('/', 'PackingController@index');
                            $router->post('scan', 'PackingController@scan');
                            $router->get('{id}', 'PackingController@show');
                            $router->put('{id}', 'PackingController@note');
                            $router->post('{id}/start', 'PackingController@start');
                            $router->post('{id}/cartons', 'PackingController@addCarton');
                            $router->put('{id}/cartons/{carton}', 'PackingController@carton');
                            $router->put('{id}/items', 'PackingController@items');
                            $router->post('{id}/set-aside', 'PackingController@setAside');
                            $router->post('{id}/short', 'PackingController@short');
                            $router->post('{id}/finish', 'PackingController@finish');
                        });
                        $router->group(['prefix' => 'shipments'], function ($router) {
                            $router->get('order/{order}', 'ShipmentController@tab');
                            $router->post('order/{order}', 'ShipmentController@ship');
                            $router->get('order/{order}/sheet', 'ShipmentController@sheet');
                            $router->get('{id}', 'ShipmentController@show');
                            $router->post('{id}/settle', 'ShipmentController@settle');
                            $router->post('{id}/collected', 'ShipmentController@collected');
                            $router->post('{id}/delivered', 'ShipmentController@delivered');
                            $router->post('{id}/undo', 'ShipmentController@undo');
                            $router->post('{id}/cancel', 'ShipmentController@cancel');
                            // with a carrier an extension brought (see docs/carriers.md)
                            $router->post('order/{order}/rates', 'ShipmentController@rates');
                            $router->post('{id}/rates', 'ShipmentController@ratesFor');
                            $router->post('{id}/book', 'ShipmentController@book');
                            $router->post('{id}/void', 'ShipmentController@void');
                            $router->post('{id}/track', 'ShipmentController@track');
                            $router->post('{id}/pickup', 'ShipmentController@pickup');
                            $router->delete('{id}/pickup', 'ShipmentController@cancelPickup');
                            $router->get('{id}/labels/{paper}', 'ShipmentController@label');
                            $router->post('{id}/labels/{paper}/print', 'ShipmentController@printLabel');
                        });
                        $router->group(['prefix' => 'sales-returns'], function ($router) {
                            $router->get('/', 'SalesReturnController@index');
                            $router->get('stats', 'SalesReturnController@stats');
                            $router->get('orders', 'SalesReturnController@orders');
                            $router->get('order/{order}', 'SalesReturnController@tab');
                            $router->post('order/{order}', 'SalesReturnController@store');
                            $router->get('order/{order}/form', 'SalesReturnController@form');
                            $router->get('{id}', 'SalesReturnController@show');
                            $router->get('{id}/pdf', 'SalesReturnController@pdf');
                            $router->post('{id}/scan', 'SalesReturnController@scan');
                            $router->post('{id}/receive', 'SalesReturnController@receive');
                            $router->post('{id}/inspect', 'SalesReturnController@inspect');
                            $router->post('{id}/figures', 'SalesReturnController@figures');
                            $router->post('{id}/credit', 'SalesReturnController@credit');
                            $router->post('{id}/cancel', 'SalesReturnController@cancel');
                            $router->post('{id}/label', 'SalesReturnController@label');
                            $router->post('{id}/label/void', 'SalesReturnController@voidLabel');
                            $router->get('{id}/label/{paper}', 'SalesReturnController@labelFile');
                        });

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
