<?php

namespace Fleetbase\Pallet\Support\Reporting;

use Fleetbase\Support\Reporting\ReportSchemaRegistry;

/**
 * Reports shaped for warehouse questions: a source, its summary columns, and a group on
 * a joined record, so each row says what it is (a warehouse, a product, a supplier).
 * Built from the registered schema in the shape the report builder saves, so a report
 * made from a template opens in the builder like a hand-built one.
 */
class PalletReportTemplates
{
    public static function definitions(): array
    {
        return [
            [
                'id'          => 'stock-by-warehouse',
                'title'       => 'Stock by warehouse',
                'description' => 'on hand, reserved, available, value',
                'table'       => 'pallet_inventories',
                'columns'     => ['on_hand', 'reserved', 'available', 'stock_rows', 'unbinned', 'stock_value'],
                'group'       => ['warehouse.name', 'Warehouse'],
                'sort'        => 'on_hand',
            ],
            [
                'id'          => 'movements-by-product',
                'title'       => 'Movements by product',
                'description' => 'units in, out and net, per product',
                'table'       => 'pallet_stock_transactions',
                'columns'     => ['movements', 'units_in', 'units_out', 'net_units'],
                'group'       => ['product.name', 'Product'],
                'sort'        => 'movements',
            ],
            [
                'id'          => 'supplier-performance',
                'title'       => 'Supplier performance',
                'description' => 'orders, received and late, per supplier',
                'table'       => 'pallet_purchase_orders',
                'columns'     => ['orders', 'received_orders', 'late_orders'],
                'group'       => ['supplier.name', 'Supplier'],
                'sort'        => 'orders',
            ],
            [
                'id'          => 'count-accuracy',
                'title'       => 'Count accuracy',
                'description' => 'lines that differ and units off, per product',
                'table'       => 'pallet_cycle_count_items',
                'columns'     => ['lines', 'lines_off', 'absolute_variance', 'net_variance'],
                'group'       => ['product.name', 'Product'],
                'sort'        => 'lines_off',
            ],
        ];
    }

    /** Every template with its query config, skipping any whose table is not registered. */
    public static function all(ReportSchemaRegistry $registry): array
    {
        return collect(self::definitions())
            ->map(fn ($definition) => array_merge(
                array_intersect_key($definition, array_flip(['id', 'title', 'description'])),
                ['query_config' => self::queryConfig($registry, $definition)]
            ))
            ->filter(fn ($template) => $template['query_config'])
            ->values()
            ->all();
    }

    public static function queryConfig(ReportSchemaRegistry $registry, array $definition): ?array
    {
        if (!$registry->hasTable($definition['table'])) {
            return null;
        }

        $schema   = $registry->getTable($definition['table'])->toArray();
        $computed = collect($schema['computed_columns'] ?? []);
        $columns  = collect($definition['columns'])
            ->map(fn ($name) => $computed->firstWhere('name', $name))
            ->filter()
            ->map(fn ($column) => array_merge($column, ['alias' => $column['name']]))
            ->values()
            ->all();

        [$groupName, $groupLabel] = $definition['group'];
        $alias                    = str_replace('.', '_', $groupName);

        return [
            'table'            => $schema,
            'columns'          => $columns,
            'joins'            => [],
            'conditions'       => [],
            'groupBy'          => [['groupBy' => ['name' => $groupName, 'label' => $groupLabel, 'alias' => $alias, 'type' => 'string']]],
            'sortBy'           => [['column' => ['name' => $definition['sort']], 'direction' => ['value' => 'desc', 'label' => 'Descending']]],
            'computed_columns' => [],
            'limit'            => 500,
        ];
    }
}
