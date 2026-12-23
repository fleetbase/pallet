<?php

namespace Fleetbase\Pallet\Support\Reporting;

use Fleetbase\Support\Reporting\Contracts\ReportSchema;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;
use Fleetbase\Support\Reporting\Schema\Column;
use Fleetbase\Support\Reporting\Schema\Relationship;
use Fleetbase\Support\Reporting\Schema\Table;

/**
 * Pallet's tables, as report data sources.
 *
 * SCREENS.md §G says to use the existing ReportBuilder verbatim and that Pallet's
 * contribution is starter reports rather than new builder UI. The builder was already
 * mounted on the reports screen and rendered correctly — but its data source list read
 * "No results found", because nothing had registered Pallet's tables with the reporting
 * registry. A query builder with no queryable tables cannot produce a report at all, so
 * the screen looked finished and could do nothing.
 *
 * FleetOps, Fliit and Al Rashed all register through the same registry; this follows
 * that pattern rather than inventing one.
 *
 * The tables chosen are the ones §G's six starter reports need: stock on hand by
 * warehouse and stock valuation come from inventories and warehouses, movement by
 * product from stock transactions, receipt accuracy by supplier from purchase orders and
 * suppliers, count variance history from cycle counts, and expiry exposure from
 * inventories.
 */
class PalletReportSchema implements ReportSchema
{
    public function registerReportSchema(ReportSchemaRegistry $registry): void
    {
        $registry->registerTable($this->createProductsTable());
        $registry->registerTable($this->createInventoriesTable());
        $registry->registerTable($this->createWarehousesTable());
        $registry->registerTable($this->createPurchaseOrdersTable());
        $registry->registerTable($this->createSalesOrdersTable());
        $registry->registerTable($this->createStockTransactionsTable());
        $registry->registerTable($this->createCycleCountsTable());
        $registry->registerTable($this->createCycleCountItemsTable());
    }

    protected function createProductsTable(): Table
    {
        return Table::make('pallet_products')
            ->label('Products')
            ->description('Catalog of stocked products')
            ->category('Catalog')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(50000)
            ->cacheTtl(3600)
            ->columns([
                Column::make('public_id', 'string')->label('Product ID')->searchable()->filterable()->sortable(),
                Column::make('name', 'string')->label('Name')->searchable()->filterable()->sortable(),
                Column::make('sku', 'string')->label('SKU')->searchable()->filterable()->sortable(),
                Column::make('barcode', 'string')->label('Barcode')->searchable()->filterable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('unit_price', 'decimal')->label('Unit Price')->filterable()->sortable(),
                Column::make('unit_cost', 'decimal')->label('Unit Cost')->filterable()->sortable(),
                Column::make('created_at', 'datetime')->label('Created')->filterable()->sortable(),
            ]);
    }

    protected function createInventoriesTable(): Table
    {
        return Table::make('pallet_inventories')
            ->label('Inventory')
            ->description('Stock on hand by product, warehouse and batch')
            ->category('Inventory')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(100000)
            ->cacheTtl(900)
            ->columns([
                Column::make('public_id', 'string')->label('Inventory ID')->searchable()->filterable()->sortable(),
                Column::make('quantity', 'integer')->label('Quantity')->filterable()->sortable(),
                Column::make('reserved_quantity', 'integer')->label('Reserved')->filterable()->sortable(),
                Column::make('available_quantity', 'integer')->label('Available')->filterable()->sortable(),
                Column::make('min_quantity', 'integer')->label('Reorder Point')->filterable()->sortable(),
                Column::make('lot_number', 'string')->label('Lot')->searchable()->filterable(),
                Column::make('unit_cost', 'decimal')->label('Unit Cost')->filterable()->sortable(),
                // Expiry exposure is one of §G's starter reports, so this has to be
                // filterable and sortable rather than merely present.
                Column::make('expiry_date_at', 'datetime')->label('Expires')->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('created_at', 'datetime')->label('Created')->filterable()->sortable(),
            ])
            // Summary columns sit beside a group (by warehouse, product, location, lot), so
            // "stock on hand by warehouse" is one row per warehouse rather than a raw row list.
            ->computedColumns([
                Column::sum('on_hand', 'quantity')->label('On hand')->description('Units on hand'),
                Column::sum('reserved', 'reserved_quantity')->label('Reserved')->description('Units held for orders'),
                Column::sum('available', 'available_quantity')->label('Available')->description('On hand less reserved'),
                Column::count('stock_rows', '*')->label('Stock rows')->description('Stock rows counted'),
                Column::computed('unbinned', 'SUM(CASE WHEN bin_location_uuid IS NULL THEN quantity ELSE 0 END)', 'integer')->label('Unbinned')->description('Units with no location'),
                Column::computed('stock_value', 'SUM(quantity * COALESCE(unit_cost, 0))', 'integer')->label('Stock value (minor units)')->description('On hand times unit cost'),
                Column::computed('expiring_30', 'SUM(CASE WHEN expiry_date_at IS NOT NULL AND expiry_date_at < DATE_ADD(NOW(), INTERVAL 30 DAY) THEN quantity ELSE 0 END)', 'integer')->label('Expiring in 30 days')->description('Units whose expiry is within 30 days'),
            ])
            ->relationships([
                $this->warehouseJoin(),
                $this->productJoin(),
                Relationship::hasAutoJoin('location', 'pallet_bin_locations')
                    ->label('Location')
                    ->localKey('bin_location_uuid')
                    ->foreignKey('uuid')
                    ->softDeletes()
                    ->columns([
                        Column::make('bin_number', 'string')->label('Location'),
                        Column::make('aisle_code', 'string')->label('Aisle'),
                    ]),
                Relationship::hasAutoJoin('lot', 'pallet_batches')
                    ->label('Lot')
                    ->localKey('batch_uuid')
                    ->foreignKey('uuid')
                    ->softDeletes()
                    ->columns([
                        Column::make('batch_number', 'string')->label('Lot'),
                        Column::make('expiry_date_at', 'datetime')->label('Lot expiry'),
                    ]),
            ]);
    }

    protected function warehouseJoin(string $localKey = 'warehouse_uuid'): Relationship
    {
        return Relationship::hasAutoJoin('warehouse', 'pallet_warehouses')
            ->label('Warehouse')
            ->localKey($localKey)
            ->foreignKey('uuid')
            ->softDeletes()
            ->columns([
                Column::make('name', 'string')->label('Warehouse'),
                Column::make('code', 'string')->label('Warehouse code'),
            ]);
    }

    protected function productJoin(): Relationship
    {
        return Relationship::hasAutoJoin('product', 'pallet_products')
            ->label('Product')
            ->localKey('product_uuid')
            ->foreignKey('uuid')
            ->softDeletes()
            ->columns([
                Column::make('name', 'string')->label('Product'),
                Column::make('sku', 'string')->label('SKU'),
            ]);
    }

    protected function createWarehousesTable(): Table
    {
        return Table::make('pallet_warehouses')
            ->label('Warehouses')
            ->description('Storage facilities')
            ->category('Facilities')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(10000)
            ->columns([
                Column::make('public_id', 'string')->label('Warehouse ID')->searchable()->filterable()->sortable(),
                Column::make('name', 'string')->label('Name')->searchable()->filterable()->sortable(),
                Column::make('code', 'string')->label('Code')->searchable()->filterable()->sortable(),
                Column::make('type', 'string')->label('Type')->filterable()->sortable(),
                Column::make('capacity', 'integer')->label('Capacity')->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
            ]);
    }

    protected function createPurchaseOrdersTable(): Table
    {
        return Table::make('pallet_purchase_orders')
            ->label('Purchase Orders')
            ->description('Inbound orders from suppliers')
            ->category('Orders')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(50000)
            ->columns([
                Column::make('public_id', 'string')->label('PO ID')->searchable()->filterable()->sortable(),
                Column::make('order_number', 'string')->label('PO Number')->searchable()->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('currency', 'string')->label('Currency')->filterable(),
                Column::make('order_created_at', 'datetime')->label('Ordered')->filterable()->sortable(),
                Column::make('expected_delivery_at', 'datetime')->label('Expected')->filterable()->sortable(),
                Column::make('created_at', 'datetime')->label('Created')->filterable()->sortable(),
            ])
            ->computedColumns([
                Column::count('orders', '*')->label('Orders'),
                Column::computed('received_orders', "SUM(CASE WHEN status = 'received' THEN 1 ELSE 0 END)", 'integer')->label('Received'),
                Column::computed('late_orders', "SUM(CASE WHEN status IN ('pending', 'partial') AND expected_delivery_at < NOW() THEN 1 ELSE 0 END)", 'integer')->label('Late'),
            ])
            ->relationships([
                $this->warehouseJoin(),
                Relationship::hasAutoJoin('supplier', 'vendors')
                    ->label('Supplier')
                    ->localKey('supplier_uuid')
                    ->foreignKey('uuid')
                    ->softDeletes()
                    ->columns([
                        Column::make('name', 'string')->label('Supplier'),
                    ]),
            ]);
    }

    protected function createSalesOrdersTable(): Table
    {
        return Table::make('pallet_sales_orders')
            ->label('Sales Orders')
            ->description('Outbound orders to customers')
            ->category('Orders')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(50000)
            ->columns([
                Column::make('public_id', 'string')->label('SO ID')->searchable()->filterable()->sortable(),
                Column::make('order_number', 'string')->label('SO Number')->searchable()->filterable()->sortable(),
                Column::make('customer_reference_code', 'string')->label('Customer Reference')->searchable()->filterable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('order_date_at', 'datetime')->label('Ordered')->filterable()->sortable(),
                Column::make('expected_delivery_at', 'datetime')->label('Expected')->filterable()->sortable(),
                Column::make('created_at', 'datetime')->label('Created')->filterable()->sortable(),
            ])
            ->computedColumns([
                Column::count('orders', '*')->label('Orders'),
                Column::computed('fulfilled_orders', "SUM(CASE WHEN status = 'fulfilled' THEN 1 ELSE 0 END)", 'integer')->label('Fulfilled'),
            ])
            ->relationships([
                $this->warehouseJoin(),
            ]);
    }

    protected function createStockTransactionsTable(): Table
    {
        return Table::make('pallet_stock_transactions')
            ->label('Stock Movements')
            ->description('Every recorded movement of stock')
            ->category('Inventory')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(200000)
            ->cacheTtl(900)
            ->columns([
                Column::make('public_id', 'string')->label('Movement ID')->searchable()->filterable()->sortable(),
                Column::make('transaction_type', 'string')->label('Type')->filterable()->sortable(),
                Column::make('quantity', 'integer')->label('Quantity')->filterable()->sortable(),
                Column::make('balance_after', 'integer')->label('Balance After')->filterable()->sortable(),
                Column::make('transaction_date_at', 'datetime')->label('Date')->filterable()->sortable(),
                Column::make('created_at', 'datetime')->label('Recorded')->filterable()->sortable(),
            ])
            ->computedColumns([
                Column::count('movements', '*')->label('Movements'),
                Column::computed('units_in', 'SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END)', 'integer')->label('Units in'),
                Column::computed('units_out', 'SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END)', 'integer')->label('Units out'),
                Column::sum('net_units', 'quantity')->label('Net units'),
            ])
            ->relationships([
                $this->productJoin(),
                Relationship::hasAutoJoin('stock', 'pallet_inventories')
                    ->label('Stock row')
                    ->localKey('inventory_uuid')
                    ->foreignKey('uuid')
                    ->columns([
                        Column::make('lot_number', 'string')->label('Lot'),
                    ])
                    ->with([
                        $this->warehouseJoin(),
                    ]),
            ]);
    }

    protected function createCycleCountsTable(): Table
    {
        return Table::make('pallet_cycle_counts')
            ->label('Cycle Counts')
            ->description('Counts and their variance')
            ->category('Operations')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(50000)
            ->columns([
                Column::make('public_id', 'string')->label('Count ID')->searchable()->filterable()->sortable(),
                Column::make('count_number', 'string')->label('Count Number')->searchable()->filterable()->sortable(),
                Column::make('type', 'string')->label('Type')->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('scheduled_at', 'datetime')->label('Scheduled')->filterable()->sortable(),
                Column::make('completed_at', 'datetime')->label('Completed')->filterable()->sortable(),
            ])
            ->computedColumns([
                Column::count('counts', '*')->label('Counts'),
            ])
            ->relationships([
                $this->warehouseJoin(),
            ]);
    }

    protected function createCycleCountItemsTable(): Table
    {
        return Table::make('pallet_cycle_count_items')
            ->label('Count lines')
            ->description('Each counted location and product, with its variance')
            ->category('Operations')
            ->extension('pallet')
            ->excludeColumns(['uuid', 'deleted_at', 'meta'])
            ->softDeletes()
            ->maxRows(200000)
            ->columns([
                Column::make('expected_quantity', 'integer')->label('Expected')->filterable()->sortable(),
                Column::make('counted_quantity', 'integer')->label('Counted')->filterable()->sortable(),
                Column::make('variance', 'integer')->label('Variance')->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable(),
                Column::make('counted_at', 'datetime')->label('Counted at')->filterable()->sortable(),
            ])
            ->computedColumns([
                Column::count('lines', '*')->label('Lines'),
                Column::computed('lines_off', 'SUM(CASE WHEN variance <> 0 THEN 1 ELSE 0 END)', 'integer')->label('Lines that differ'),
                Column::sum('net_variance', 'variance')->label('Net variance'),
                Column::computed('absolute_variance', 'SUM(ABS(variance))', 'integer')->label('Units off'),
            ])
            ->relationships([
                $this->productJoin(),
                Relationship::hasAutoJoin('count', 'pallet_cycle_counts')
                    ->label('Count')
                    ->localKey('cycle_count_uuid')
                    ->foreignKey('uuid')
                    ->softDeletes()
                    ->columns([
                        Column::make('count_number', 'string')->label('Count'),
                        Column::make('status', 'string')->label('Count status'),
                    ])
                    ->with([
                        $this->warehouseJoin(),
                    ]),
                Relationship::hasAutoJoin('location', 'pallet_bin_locations')
                    ->label('Location')
                    ->localKey('bin_location_uuid')
                    ->foreignKey('uuid')
                    ->columns([
                        Column::make('bin_number', 'string')->label('Location'),
                    ]),
            ]);
    }
}
