<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A location's place in the warehouse was only ever its name. The legacy
 * aisle_uuid and rack_uuid point at the section → aisle → rack → bin tables,
 * which nothing in the console writes, so A-01-01 could not be grouped by aisle,
 * ordered for a pick path or drawn on a layout.
 *
 * aisle_code, rack_code and level_code are now plain attributes on the location
 * (_code because aisle and rack are already the legacy relations). The layout is
 * derived from them (zone → aisle → rack → level), with no per-bin geometry.
 * Existing locations are backfilled from a name shaped like A-01-02; anything
 * else stays null and reads as "not set".
 *
 * Also repairs warehouses whose is_active disagrees with status. The model has
 * treated status as the source of truth since setStatusAttribute, but rows saved
 * before it kept the form's unticked Active box, so a warehouse could be listed
 * as active and counted as inactive at the same time.
 */
return new class extends Migration {
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('pallet_bin_locations', function (Blueprint $table) {
            if (!Schema::hasColumn('pallet_bin_locations', 'aisle_code')) {
                $table->string('aisle_code', 20)->nullable()->after('bin_number');
            }
            if (!Schema::hasColumn('pallet_bin_locations', 'rack_code')) {
                $table->string('rack_code', 20)->nullable()->after('aisle_code');
            }
            if (!Schema::hasColumn('pallet_bin_locations', 'level_code')) {
                $table->string('level_code', 20)->nullable()->after('rack_code');
            }
        });

        DB::table('pallet_bin_locations')
            ->whereNull('aisle_code')
            ->whereNotNull('bin_number')
            ->select(['uuid', 'bin_number'])
            ->orderBy('uuid')
            ->chunk(200, function ($rows) {
                foreach ($rows as $row) {
                    if (preg_match('/^([A-Za-z]+)-(\d+)-(\d+)$/', trim($row->bin_number), $parts)) {
                        DB::table('pallet_bin_locations')->where('uuid', $row->uuid)->update([
                            'aisle_code' => strtoupper($parts[1]),
                            'rack_code'  => $parts[2],
                            'level_code' => $parts[3],
                        ]);
                    }
                }
            });

        DB::table('pallet_warehouses')->where('status', 'active')->where('is_active', false)->update(['is_active' => true]);
        DB::table('pallet_warehouses')->where('status', '!=', 'active')->where('is_active', true)->update(['is_active' => false]);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('pallet_bin_locations', function (Blueprint $table) {
            foreach (['level_code', 'rack_code', 'aisle_code'] as $column) {
                if (Schema::hasColumn('pallet_bin_locations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
