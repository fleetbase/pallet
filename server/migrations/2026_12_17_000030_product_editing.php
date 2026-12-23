<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What editing a product and adjusting its stock need:
 *
 * - products: the least and most to keep, the warehouses it may be received into (none
 *   means all of them) and the label it prints
 * - stock rows: units booked as damaged, and when a label was last printed for the row
 */
return new class extends Migration {
    private const COLUMNS = ['pallet_products' => ['min_quantity', 'max_quantity', 'stocked_in', 'label_template'], 'pallet_inventories' => ['damaged', 'label_printed_at']];

    public function up(): void
    {
        $define = [
            'min_quantity'     => fn (Blueprint $table) => $table->unsignedInteger('min_quantity')->nullable(),
            'max_quantity'     => fn (Blueprint $table) => $table->unsignedInteger('max_quantity')->nullable(),
            'stocked_in'       => fn (Blueprint $table) => $table->json('stocked_in')->nullable(),
            'label_template'   => fn (Blueprint $table) => $table->string('label_template', 60)->nullable(),
            'damaged'          => fn (Blueprint $table) => $table->unsignedInteger('damaged')->default(0),
            'label_printed_at' => fn (Blueprint $table) => $table->timestamp('label_printed_at')->nullable(),
        ];
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $define[$column]($table));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            $present = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($name, $column)));
            if ($present) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($present));
            }
        }
    }
};
