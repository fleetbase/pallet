<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Selling: what a sales order agrees with a customer (where it ships and is billed to, price
 * list, discount and tax per line, shipping), how its stock is allocated, what was decided
 * about each short line, and what has to be approved first.
 *
 * Money is kept in minor units. `expected_delivery_at` is the day the order ships by. Units
 * taken off a line stay in `quantity`; `meta.closed_short` says how many, as it always has.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_sales_orders' => [
            'currency' => 'string', 'channel' => 'key', 'channel_reference' => 'string', 'contact' => 'json', 'ship_to' => 'json', 'bill_to' => 'json', 'price_list' => 'string',
            'delivery_method' => 'string', 'priority' => 'string', 'allocation_rule' => 'string', 'min_shelf_days' => 'integer', 'allow_partial' => 'yes', 'short_rule' => 'string',
            'shipping' => 'money', 'total' => 'money', 'customer_note' => 'text', 'internal_note' => 'text', 'placed_at' => 'timestamp',
            'on_hold_at' => 'timestamp', 'hold_reason' => 'string', 'held_by_uuid' => 'string', 'credit_state' => 'string', 'put_backs' => 'json', 'confirmed_at' => 'timestamp', 'confirmed_to' => 'string',
        ],
        'pallet_sales_order_items'      => ['discount' => 'percent', 'tax_name' => 'string', 'tax_rate' => 'percent', 'position' => 'integer', 'decision' => 'json'],
        'pallet_inventory_reservations' => ['sales_order_item_uuid' => 'key'],
    ];

    private const TABLES = [
        // what somebody with more say has to agree to: units reserved over a limit, or an order over the customer's credit
        'pallet_sales_approvals' => [
            'sales_order_uuid' => 'key', 'kind' => 'string', 'units' => 'integer', 'amount' => 'money', 'payload' => 'json', 'status' => 'key', 'why' => 'text', 'reason' => 'text',
            'requested_by_uuid' => 'string', 'decided_by_uuid' => 'string', 'decided_at' => 'timestamp',
        ],
        'pallet_sales_templates' => ['name' => 'string', 'data' => 'json', 'created_by_uuid' => 'string'],
        // what is agreed with a customer whenever they buy
        'pallet_customer_terms' => ['customer_uuid' => 'key', 'price_list' => 'string', 'credit_limit' => 'money', 'currency' => 'string', 'min_shelf_days' => 'integer', 'allow_partial' => 'yes', 'delivery_method' => 'string'],
    ];

    public function up()
    {
        foreach (self::COLUMNS as $name => $columns) {
            $missing = array_filter($columns, fn ($column) => !Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);
            $missing && Schema::table($name, fn (Blueprint $table) => self::columns($table, $missing));
        }
        foreach (self::TABLES as $name => $columns) {
            if (!Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($columns) {
                    $table->increments('id');
                    $table->string('uuid', 191)->nullable()->unique();
                    $table->string('company_uuid', 191)->nullable()->index();
                    self::columns($table, $columns);
                    $table->timestamps();
                    $table->softDeletes();
                });
            }
        }
    }

    private static function columns(Blueprint $table, array $columns): void
    {
        foreach ($columns as $column => $type) {
            match ($type) {
                'key'     => $table->string($column, 191)->nullable()->index(),
                'string'  => $table->string($column, 191)->nullable(),
                'money'   => $table->decimal($column, 16, 4)->nullable(),
                'percent' => $table->decimal($column, 7, 4)->nullable(),
                'yes'     => $table->boolean($column)->default(true),
                default   => $table->{$type}($column)->nullable(),
            };
        }
    }

    public function down()
    {
        foreach (array_keys(self::TABLES) as $name) {
            Schema::dropIfExists($name);
        }
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column => $type) {
                if (!Schema::hasColumn($name, $column)) {
                    continue;
                }
                $type === 'key' && Schema::table($name, fn (Blueprint $table) => $table->dropIndex([$column]));
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
