<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stock on its way, or held back:
 *
 * - transfers: when they are needed, who carries them, and per line what was picked,
 *   shipped and damaged, from which row and to which location
 * - cycle counts: scope and rules, the stage a count is in, and per line who counts it, the
 *   recount, what was decided
 * - lots: a status of their own, the supplier's lot number, and quality inspections
 * - products: how their lots are picked and what happens when one expires
 * - reservations: a number, what they are held for, the lot they are pinned to, and why
 *   they were let go. One made before this has no number and goes by its public id.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_stock_transfers' => [
            'needed_by_at' => 'timestamp', 'reference' => 'string', 'carrier' => 'string', 'tracking_number' => 'string', 'eta_at' => 'timestamp',
            'submitted_at' => 'timestamp', 'approved_at' => 'timestamp', 'closed_at' => 'timestamp', 'shipped_by_uuid' => 'key', 'received_by_uuid' => 'key', 'return_of_uuid' => 'key',
        ],
        'pallet_stock_transfer_items' => [
            'inventory_uuid'  => 'key', 'bin_location_uuid' => 'key', 'to_bin_location_uuid' => 'key', 'batch_uuid' => 'key',
            'quantity_picked' => 'integer', 'quantity_shipped' => 'integer', 'quantity_damaged' => 'integer',
        ],
        'pallet_cycle_counts' => [
            'created_by_uuid' => 'key', 'approved_by_uuid' => 'key', 'stage' => 'string', 'scope' => 'json', 'rules' => 'json', 'due_at' => 'timestamp', 'posted_at' => 'timestamp',
        ],
        'pallet_cycle_count_items' => [
            'batch_uuid'       => 'key', 'assigned_to_uuid' => 'key', 'task' => 'string', 'sequence' => 'integer', 'is_found' => 'boolean', 'is_over' => 'boolean',
            'recount_quantity' => 'integer', 'recount_by_uuid' => 'key', 'recounted_at' => 'timestamp', 'decision' => 'string', 'final_quantity' => 'integer', 'stock_adjustment_uuid' => 'key',
        ],
        'pallet_batches' => [
            'status' => 'string', 'status_reason' => 'text', 'supplier_lot' => 'string',
        ],
        'pallet_products' => [
            'pick_order' => 'string', 'min_ship_days' => 'integer', 'expiry_warn_days' => 'integer', 'on_expiry' => 'string',
        ],
        'pallet_inventory_reservations' => [
            'number'   => 'key', 'created_by_uuid' => 'key', 'batch_uuid' => 'key', 'stock_transfer_uuid' => 'key', 'customer_uuid' => 'key', 'customer_type' => 'string',
            'held_for' => 'string', 'note' => 'text', 'release_reason' => 'string', 'released_by_uuid' => 'key', 'allocated_at' => 'timestamp',
        ],
    ];

    public function up()
    {
        foreach (self::COLUMNS as $name => $columns) {
            $missing = array_filter($columns, fn ($column) => !Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);
            if (!$missing) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($missing) {
                foreach ($missing as $column => $type) {
                    match ($type) {
                        'key'     => $table->string($column, 191)->nullable()->index(),
                        'string'  => $table->string($column, 191)->nullable(),
                        'integer' => $table->integer($column)->nullable(),
                        'boolean' => $table->boolean($column)->default(false),
                        default   => $table->{$type}($column)->nullable(),
                    };
                }
            });
        }

        if (!Schema::hasTable('pallet_lot_inspections')) {
            Schema::create('pallet_lot_inspections', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('public_id', 191)->nullable()->index();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('created_by_uuid', 191)->nullable();
                $table->string('inventory_uuid', 191)->index();
                $table->string('batch_uuid', 191)->nullable()->index();
                $table->string('product_uuid', 191)->index();
                $table->string('status', 40)->default('inspecting')->index();
                $table->json('checks')->nullable();
                $table->integer('quantity')->default(0);
                $table->integer('sample')->nullable();
                $table->integer('failed')->nullable();
                $table->string('decision', 40)->nullable();
                $table->integer('released')->default(0);
                $table->integer('rejected')->default(0);
                $table->string('release_to_uuid', 191)->nullable();
                $table->string('reject_to', 40)->nullable();
                $table->text('note')->nullable();
                $table->string('posted_by_uuid', 191)->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('pallet_lot_inspections');
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column => $type) {
                if (!Schema::hasColumn($name, $column)) {
                    continue;
                }
                if ($type === 'key') {
                    Schema::table($name, fn (Blueprint $table) => $table->dropIndex([$column]));
                }
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
