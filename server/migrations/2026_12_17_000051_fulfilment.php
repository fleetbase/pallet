<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * From a sales order's holds to the customer and back: what a wave chose its orders by, what a
 * picker scanned and found short, the cartons an order was packed in, the shipment that took it
 * out of stock, and returns. Money is kept in minor units, weights in kilograms, sizes in centimetres.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_waves'           => ['name' => 'string', 'grouping' => 'string', 'cut_off_at' => 'timestamp', 'rules' => 'json', 'options' => 'json', 'released_at' => 'timestamp', 'released_by_uuid' => 'string', 'created_by_uuid' => 'string'],
        'pallet_pick_lists'      => ['zone' => 'string', 'tote' => 'string', 'station' => 'string', 'paused_at' => 'timestamp'],
        'pallet_pick_list_items' => [
            // the hold its units are kept by, and the order they go to: a list may serve several
            'reservation_uuid' => 'key', 'sales_order_uuid' => 'key', 'quantity_short' => 'integer', 'short_reason' => 'string', 'located_at' => 'timestamp', 'scanned_at' => 'timestamp', 'skipped_at' => 'timestamp',
            // the stop it was added for when that one came up short
            'replaces_uuid' => 'key',
        ],
    ];

    private const TABLES = [
        // packing one order: who, where, what did not belong, how the slip prints
        'pallet_packings' => [
            'sales_order_uuid' => 'key', 'warehouse_uuid' => 'key', 'status' => 'string', 'station' => 'string', 'started_by_uuid' => 'string', 'finished_by_uuid' => 'string', 'finished_at' => 'timestamp', 'extras' => 'json', 'hide_prices' => 'yes', 'slip_printed_at' => 'timestamp', 'meta' => 'json',
        ],
        'pallet_packages' => [
            'sales_order_uuid' => 'key', 'packing_uuid' => 'key', 'shipment_uuid' => 'key', 'warehouse_uuid' => 'key', 'number' => 'integer', 'status' => 'string', 'box' => 'string', 'length' => 'measure', 'width' => 'measure', 'height' => 'measure', 'weight' => 'measure', 'expected_weight' => 'measure',
            'accepted_by_uuid' => 'string', 'closed_at' => 'timestamp', 'closed_by_uuid' => 'string', 'label_printed_at' => 'timestamp', 'meta' => 'json',
        ],
        'pallet_package_items' => [
            'package_uuid' => 'key', 'sales_order_uuid' => 'key', 'sales_order_item_uuid' => 'key', 'pick_list_item_uuid' => 'key', 'reservation_uuid' => 'key', 'inventory_uuid' => 'key', 'product_uuid' => 'key', 'variant_uuid' => 'key', 'lot_number' => 'string', 'quantity' => 'integer', 'movement' => 'string', 'meta' => 'json',
        ],
        'pallet_shipments' => [
            'number' => 'string', 'sales_order_uuid' => 'key', 'warehouse_uuid' => 'key', 'customer_uuid' => 'key', 'status' => 'string', 'method' => 'string', 'post_at' => 'string', 'carrier' => 'string', 'service' => 'string', 'tracking_number' => 'string', 'tracking_url' => 'string', 'price' => 'money', 'insured' => 'money', 'currency' => 'string',
            'ship_on' => 'date', 'expected_at' => 'timestamp', 'window_start' => 'timestamp', 'window_end' => 'timestamp', 'dock' => 'string', 'fleetops_order_uuid' => 'key', 'driver' => 'string', 'units' => 'integer', 'created_by_uuid' => 'string', 'posted_at' => 'timestamp', 'posted_by_uuid' => 'string', 'delivered_at' => 'timestamp',
            'problem' => 'json', 'approval' => 'json', 'meta' => 'json',
        ],
        'pallet_sales_returns' => [
            'number' => 'string', 'sales_order_uuid' => 'key', 'customer_uuid' => 'key', 'warehouse_uuid' => 'key', 'status' => 'string', 'method' => 'string', 'window_start' => 'timestamp', 'window_end' => 'timestamp', 'fleetops_order_uuid' => 'key', 'settle_as' => 'string', 'fee_percent' => 'percent', 'units' => 'integer', 'received_units' => 'integer', 'currency' => 'string',
            'created_by_uuid' => 'string', 'received_at' => 'timestamp', 'received_by_uuid' => 'string', 'received_dock' => 'string', 'inspected_at' => 'timestamp', 'inspected_by_uuid' => 'string', 'note' => 'text', 'credit_number' => 'string', 'credit_net' => 'money', 'credit_tax' => 'money', 'credit_total' => 'money', 'credited_at' => 'timestamp', 'credited_by_uuid' => 'string', 'meta' => 'json',
        ],
        'pallet_sales_return_lines' => [
            'sales_return_uuid' => 'key', 'sales_order_item_uuid' => 'key', 'product_uuid' => 'key', 'variant_uuid' => 'key', 'lot_number' => 'string', 'batch_uuid' => 'key', 'shipped' => 'integer', 'expected' => 'integer', 'received' => 'integer', 'closed_short' => 'integer', 'reason' => 'string', 'condition' => 'string', 'is_extra' => 'yes',
            // what inspection decided: [{ quantity, grade, disposition, location_uuid, files, movement }]
            'results' => 'json', 'inventory_uuid' => 'key', 'unit_price' => 'money', 'unit_cost' => 'money', 'fee' => 'money', 'credit' => 'money', 'meta' => 'json',
        ],
        // a set of wave rules somebody kept
        'pallet_wave_templates' => ['name' => 'string', 'rules' => 'json', 'options' => 'json', 'created_by_uuid' => 'string'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $this->columns($blueprint, array_filter($columns, fn ($name) => !Schema::hasColumn($table, $name), ARRAY_FILTER_USE_KEY)));
        }
        foreach (self::TABLES as $table => $columns) {
            if (Schema::hasTable($table)) {
                continue;
            }
            Schema::create($table, function (Blueprint $blueprint) use ($columns) {
                $blueprint->increments('id');
                $blueprint->string('uuid', 191)->nullable()->unique();
                $blueprint->string('public_id', 191)->nullable()->unique();
                $blueprint->string('company_uuid', 191)->nullable()->index();
                $this->columns($blueprint, $columns);
                $blueprint->softDeletes();
                $blueprint->timestamps();
            });
        }
    }

    private function columns(Blueprint $table, array $columns): void
    {
        foreach ($columns as $name => $type) {
            match ($type) {
                'string'  => $table->string($name, 191)->nullable(),
                'key'     => $table->string($name, 191)->nullable()->index(),
                'money'   => $table->decimal($name, 19, 4)->nullable(),
                'percent' => $table->decimal($name, 9, 4)->nullable(),
                'measure' => $table->decimal($name, 12, 3)->nullable(),
                'yes'     => $table->boolean($name)->default(false),
                default   => $table->{$type}($name)->nullable(),
            };
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::TABLES)) as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column, $columns) {
                        $columns[$column] === 'key' && $blueprint->dropIndex([$column]);
                        $blueprint->dropColumn($column);
                    });
                }
            }
        }
    }
};
