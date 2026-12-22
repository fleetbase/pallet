<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What the product document, bulk changes, import and adjustments with approval need
 * beyond the first catalog tables:
 *
 * - products: tags and a unit of measure
 * - product suppliers: a product can be bought from several, each with its own SKU,
 *   lead time, minimum order, pack and last cost; one is preferred. supplier_uuid stays
 *   on the product and follows the preferred one, so nothing that reads it changes.
 * - product warehouse settings: reorder point, quantity and maximum per warehouse
 * - change sets: what a bulk change or an import did to each record, so it can be undone
 * - stock adjustments: a status, so one over the limit can wait for approval
 */
return new class extends Migration {
    public function up()
    {
        Schema::table('pallet_products', function (Blueprint $table) {
            if (!Schema::hasColumn('pallet_products', 'tags')) {
                $table->json('tags')->nullable();
            }
            if (!Schema::hasColumn('pallet_products', 'uom')) {
                $table->string('uom', 40)->nullable();
            }
        });

        Schema::table('pallet_stock_adjustment', function (Blueprint $table) {
            foreach (['status' => 40, 'reason_code' => 80, 'approved_by_uuid' => 191, 'reversal_of_uuid' => 191] as $column => $length) {
                if (!Schema::hasColumn('pallet_stock_adjustment', $column)) {
                    $table->string($column, $length)->nullable()->index();
                }
            }
            foreach (['effective_at', 'approved_at'] as $column) {
                if (!Schema::hasColumn('pallet_stock_adjustment', $column)) {
                    $table->timestamp($column)->nullable();
                }
            }
            if (!Schema::hasColumn('pallet_stock_adjustment', 'note')) {
                $table->text('note')->nullable();
            }
        });

        if (!Schema::hasTable('pallet_product_suppliers')) {
            Schema::create('pallet_product_suppliers', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('public_id', 191)->nullable()->index();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('created_by_uuid', 191)->nullable();
                $table->string('product_uuid', 191)->index();
                $table->string('supplier_uuid', 191)->index();
                $table->string('supplier_sku')->nullable();
                $table->unsignedInteger('lead_time_days')->nullable();
                $table->unsignedInteger('min_order_quantity')->nullable();
                $table->unsignedInteger('pack_size')->nullable();
                $table->decimal('unit_cost', 19, 4)->nullable();
                $table->string('currency', 10)->nullable();
                $table->boolean('is_preferred')->default(false);
                $table->text('notes')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('pallet_product_warehouse_settings')) {
            Schema::create('pallet_product_warehouse_settings', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('product_uuid', 191)->index();
                $table->string('warehouse_uuid', 191)->index();
                $table->integer('reorder_point')->nullable();
                $table->integer('reorder_quantity')->nullable();
                $table->integer('max_quantity')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('pallet_change_sets')) {
            Schema::create('pallet_change_sets', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('public_id', 191)->nullable()->index();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('created_by_uuid', 191)->nullable();
                $table->string('type', 60)->index();
                $table->string('label')->nullable();
                $table->string('status', 40)->default('applied');
                $table->json('summary')->nullable();
                $table->longText('rows')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('undo_until')->nullable();
                $table->timestamp('undone_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('pallet_change_sets');
        Schema::dropIfExists('pallet_product_warehouse_settings');
        Schema::dropIfExists('pallet_product_suppliers');

        foreach (['pallet_stock_adjustment' => ['status', 'reason_code', 'approved_by_uuid', 'reversal_of_uuid', 'effective_at', 'approved_at', 'note'], 'pallet_products' => ['tags', 'uom']] as $name => $columns) {
            $present = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($name, $column)));
            foreach (array_intersect($present, ['status', 'reason_code', 'approved_by_uuid', 'reversal_of_uuid']) as $column) {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex([$column]));
            }
            if ($present) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($present));
            }
        }
    }
};
