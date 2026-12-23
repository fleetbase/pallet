<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Receiving: one record per receipt with the movements it wrote, what was wrong with it,
 * what went back to the supplier, costs billed later, and what each did to a product's
 * average cost.
 *
 * Money is kept in minor units. `purchase_order_items.closed_short` is what is no longer
 * expected of a line, so quantity stays what was ordered.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_products'             => ['min_receive_days' => 'integer', 'average_cost' => 'money'],
        'pallet_product_variants'     => ['average_cost' => 'money'],
        'pallet_purchase_order_items' => ['closed_short' => 'count'],
        'pallet_product_suppliers'    => ['price_breaks' => 'json', 'valid_from' => 'date', 'valid_to' => 'date', 'price_list' => 'string', 'previous_cost' => 'money'],
    ];

    private const TABLES = [
        'pallet_receipts' => [
            'purchase_order_uuid' => 'key', 'supplier_uuid' => 'key', 'warehouse_uuid' => 'key', 'number' => 'key', 'status' => 'key', 'delivery_note' => 'string', 'dock_uuid' => 'string', 'arrived_at' => 'timestamp',
            'put_away_later' => 'no', 'draft' => 'json', 'line_count' => 'count', 'units' => 'count', 'accepted' => 'count', 'quarantined' => 'count', 'damaged' => 'count', 'value' => 'money', 'currency' => 'string',
            'started_by_uuid' => 'string', 'started_at' => 'timestamp', 'posted_by_uuid' => 'string', 'posted_at' => 'timestamp', 'reversed_by_uuid' => 'string', 'reversed_at' => 'timestamp', 'reverse_reason' => 'text', 'meta' => 'json',
        ],
        'pallet_receipt_lines' => [
            'receipt_uuid' => 'key', 'purchase_order_uuid' => 'key', 'purchase_order_item_uuid' => 'key', 'product_uuid' => 'key', 'variant_uuid' => 'key', 'warehouse_uuid' => 'string', 'inventory_uuid' => 'key', 'batch_uuid' => 'key', 'bin_location_uuid' => 'string',
            'lot_number' => 'string', 'serial_number' => 'key', 'expiry_date_at' => 'date', 'quantity' => 'count', 'returned' => 'count', 'state' => 'string', 'unit_cost' => 'money', 'meta' => 'json',
        ],
        'pallet_discrepancies' => [
            'purchase_order_uuid' => 'key', 'purchase_order_item_uuid' => 'key', 'supplier_uuid' => 'key', 'receipt_uuid' => 'key', 'receipt_line_uuid' => 'string', 'inventory_uuid' => 'string', 'supplier_return_uuid' => 'key', 'product_uuid' => 'key',
            'number' => 'count', 'type' => 'key', 'quantity' => 'count', 'value' => 'money', 'currency' => 'string', 'resolution' => 'string', 'status' => 'key', 'reason' => 'text', 'note' => 'text',
            'created_by_uuid' => 'string', 'resolved_by_uuid' => 'string', 'resolved_at' => 'timestamp', 'meta' => 'json',
        ],
        'pallet_supplier_returns' => [
            'supplier_uuid' => 'key', 'purchase_order_uuid' => 'key', 'warehouse_uuid' => 'key', 'number' => 'key', 'status' => 'key', 'rma_number' => 'string', 'ship_by' => 'string', 'pickup_at' => 'date', 'driver' => 'string', 'settle_as' => 'string',
            'units' => 'count', 'value' => 'money', 'tax' => 'money', 'tax_name' => 'string', 'currency' => 'string', 'credit_amount' => 'money', 'credit_reference' => 'string', 'credited_at' => 'timestamp', 'created_by_uuid' => 'string', 'shipped_at' => 'timestamp', 'shipped_by_uuid' => 'string', 'meta' => 'json',
        ],
        'pallet_supplier_return_lines' => [
            'supplier_return_uuid' => 'key', 'receipt_line_uuid' => 'key', 'purchase_order_item_uuid' => 'key', 'discrepancy_uuid' => 'key', 'product_uuid' => 'key', 'variant_uuid' => 'string', 'inventory_uuid' => 'key', 'from_inventory_uuid' => 'string',
            'from_location' => 'string', 'lot_number' => 'string', 'reason' => 'string', 'quantity' => 'count', 'unit_cost' => 'money', 'movement' => 'string', 'meta' => 'json',
        ],
        'pallet_landed_costs' => [
            'purchase_order_uuid' => 'key', 'type' => 'string', 'billed_by' => 'string', 'billed_by_uuid' => 'string', 'invoice' => 'string', 'amount' => 'money', 'tax_name' => 'string', 'tax_rate' => 'percent', 'currency' => 'string', 'allocate_by' => 'string', 'status' => 'key',
            'to_stock' => 'money', 'to_used' => 'money', 'posted_by_uuid' => 'string', 'posted_at' => 'timestamp', 'reversed_by_uuid' => 'string', 'reversed_at' => 'timestamp', 'meta' => 'json',
        ],
        'pallet_landed_allocations' => [
            'landed_cost_uuid' => 'key', 'purchase_order_item_uuid' => 'key', 'product_uuid' => 'key', 'variant_uuid' => 'string', 'units' => 'count', 'in_stock' => 'count', 'amount' => 'money', 'to_stock' => 'money', 'to_used' => 'money', 'stock_rows' => 'json',
        ],
        'pallet_cost_history' => [
            'product_uuid' => 'key', 'variant_uuid' => 'key', 'purchase_order_uuid' => 'key', 'source_type' => 'string', 'source_uuid' => 'key', 'label' => 'string', 'quantity' => 'integer', 'unit_cost' => 'money', 'on_hand' => 'integer', 'average_before' => 'money', 'average_after' => 'money', 'currency' => 'string', 'created_by_uuid' => 'string',
        ],
    ];

    /** Records somebody opens by an id of their own. */
    private const NAMED = ['pallet_receipts' => 1, 'pallet_discrepancies' => 1, 'pallet_supplier_returns' => 1, 'pallet_landed_costs' => 1];

    public function up()
    {
        foreach (self::TABLES as $name => $columns) {
            if (!Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($name, $columns) {
                    $table->increments('id');
                    $table->string('uuid', 191)->nullable()->unique();
                    isset(self::NAMED[$name]) && $table->string('public_id', 191)->nullable()->unique();
                    $table->string('company_uuid', 191)->nullable()->index();
                    self::columns($table, $columns);
                    $table->softDeletes();
                    $table->timestamp('created_at')->nullable()->index();
                    $table->timestamp('updated_at')->nullable();
                });
            }
        }
        foreach (self::COLUMNS as $name => $columns) {
            $missing = array_filter($columns, fn ($column) => !Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);
            $missing && Schema::table($name, fn (Blueprint $table) => self::columns($table, $missing));
        }
    }

    private static function columns(Blueprint $table, array $columns): void
    {
        foreach ($columns as $column => $type) {
            match ($type) {
                'key'     => $table->string($column, 191)->nullable()->index(),
                'string'  => $table->string($column, 191)->nullable(),
                'count'   => $table->integer($column)->default(0),
                'no'      => $table->boolean($column)->default(false),
                'money'   => $table->decimal($column, 16, 4)->nullable(),
                'percent' => $table->decimal($column, 7, 4)->nullable(),
                default   => $table->{$type}($column)->nullable(),
            };
        }
    }

    public function down()
    {
        foreach (self::COLUMNS as $name => $columns) {
            $there = array_values(array_filter(array_keys($columns), fn ($column) => Schema::hasColumn($name, $column)));
            $there && Schema::table($name, fn (Blueprint $table) => $table->dropColumn($there));
        }
        foreach (array_reverse(array_keys(self::TABLES)) as $name) {
            Schema::dropIfExists($name);
        }
    }
};
