<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Stock on hand:
 *
 * - ledger rows name the location and lot they happened at, and the rows written by one
 *   move share a pair id; a reconciled leftover can be put aside without touching it
 * - adjustments get a readable number, one number for several rows,
 *   the paper it goes with and how written-off units were disposed of
 * - kit builds: what was built or taken apart, from where, and what it cost
 */
return new class extends Migration {
    public function up()
    {
        Schema::table('pallet_stock_transactions', function (Blueprint $table) {
            foreach (['bin_location_uuid', 'pair_uuid', 'lot_number'] as $column) {
                if (!Schema::hasColumn('pallet_stock_transactions', $column)) {
                    $table->string($column, 191)->nullable()->index();
                }
            }
            if (!Schema::hasColumn('pallet_stock_transactions', 'archived_at')) {
                $table->timestamp('archived_at')->nullable();
            }
        });

        Schema::table('pallet_stock_adjustment', function (Blueprint $table) {
            foreach (['number' => 40, 'group_uuid' => 191] as $column => $length) {
                if (!Schema::hasColumn('pallet_stock_adjustment', $column)) {
                    $table->string($column, $length)->nullable()->index();
                }
            }
            foreach (['reference' => 191, 'disposal' => 80] as $column => $length) {
                if (!Schema::hasColumn('pallet_stock_adjustment', $column)) {
                    $table->string($column, $length)->nullable();
                }
            }
        });

        // Numbers for the adjustments made before there were any, oldest first per company.
        $last = [];
        foreach (DB::table('pallet_stock_adjustment')->whereNull('number')->orderBy('id')->get(['id', 'company_uuid']) as $row) {
            $company        = (string) $row->company_uuid;
            $last[$company] = ($last[$company] ?? (int) substr((string) DB::table('pallet_stock_adjustment')->where('company_uuid', $row->company_uuid)->max('number'), 4)) + 1;
            DB::table('pallet_stock_adjustment')->where('id', $row->id)->update(['number' => 'ADJ-' . str_pad((string) $last[$company], 6, '0', STR_PAD_LEFT)]);
        }

        if (!Schema::hasTable('pallet_kit_builds')) {
            Schema::create('pallet_kit_builds', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('public_id', 191)->nullable()->index();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('created_by_uuid', 191)->nullable();
                $table->string('number', 40)->nullable()->index();
                $table->string('kind', 20)->default('build');
                $table->string('status', 40)->default('draft')->index();
                $table->string('kit_product_uuid', 191)->index();
                $table->string('warehouse_uuid', 191)->nullable()->index();
                $table->string('bin_location_uuid', 191)->nullable();
                $table->string('inventory_uuid', 191)->nullable();
                $table->integer('quantity')->default(0);
                $table->decimal('labour_cost', 19, 4)->nullable();
                $table->decimal('unit_cost', 19, 4)->nullable();
                $table->string('currency', 10)->nullable();
                $table->string('reason')->nullable();
                $table->text('note')->nullable();
                $table->json('lines')->nullable();
                $table->json('meta')->nullable();
                $table->string('built_by_uuid', 191)->nullable();
                $table->timestamp('picked_at')->nullable();
                $table->timestamp('built_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('pallet_kit_builds');

        foreach (['pallet_stock_transactions' => ['bin_location_uuid', 'pair_uuid', 'lot_number', 'archived_at'], 'pallet_stock_adjustment' => ['number', 'group_uuid', 'reference', 'disposal']] as $name => $columns) {
            $present = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($name, $column)));
            foreach (array_intersect($present, ['bin_location_uuid', 'pair_uuid', 'lot_number', 'number', 'group_uuid']) as $column) {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex([$column]));
            }
            if ($present) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($present));
            }
        }
    }
};
