<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What the product document's tabs keep: an image of a variant's own, and the minimum a
 * warehouse should hold of a product next to its reorder point.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('pallet_product_variants', 'photo_uuid')) {
            Schema::table('pallet_product_variants', fn (Blueprint $table) => $table->char('photo_uuid', 36)->nullable()->after('barcode'));
        }
        if (!Schema::hasColumn('pallet_product_warehouse_settings', 'min_quantity')) {
            Schema::table('pallet_product_warehouse_settings', fn (Blueprint $table) => $table->unsignedInteger('min_quantity')->nullable()->after('reorder_quantity'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pallet_product_variants', 'photo_uuid')) {
            Schema::table('pallet_product_variants', fn (Blueprint $table) => $table->dropColumn('photo_uuid'));
        }
        if (Schema::hasColumn('pallet_product_warehouse_settings', 'min_quantity')) {
            Schema::table('pallet_product_warehouse_settings', fn (Blueprint $table) => $table->dropColumn('min_quantity'));
        }
    }
};
