<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Locations: the position inside a shelf, weight, top-up levels, why a location is
 * blocked and when it was retired.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->add('pallet_bin_locations', [
            'bin_code'           => fn (Blueprint $table) => $table->string('bin_code', 20)->nullable(),
            'max_weight'         => fn (Blueprint $table) => $table->decimal('max_weight', 12, 2)->nullable(),
            'topup_min'          => fn (Blueprint $table) => $table->integer('topup_min')->nullable(),
            'topup_max'          => fn (Blueprint $table) => $table->integer('topup_max')->nullable(),
            'allow_mixed'        => fn (Blueprint $table) => $table->boolean('allow_mixed')->nullable(),
            'blocked_at'         => fn (Blueprint $table) => $table->timestamp('blocked_at')->nullable(),
            'blocked_until'      => fn (Blueprint $table) => $table->timestamp('blocked_until')->nullable(),
            'blocked_by_uuid'    => fn (Blueprint $table) => $table->uuid('blocked_by_uuid')->nullable(),
            'blocked_reason'     => fn (Blueprint $table) => $table->string('blocked_reason', 100)->nullable(),
            'blocked_note'       => fn (Blueprint $table) => $table->text('blocked_note')->nullable(),
            'stops_putaway'      => fn (Blueprint $table) => $table->boolean('stops_putaway')->default(false),
            'stops_picking'      => fn (Blueprint $table) => $table->boolean('stops_picking')->default(false),
            'stops_counting'     => fn (Blueprint $table) => $table->boolean('stops_counting')->default(false),
            'retired_at'         => fn (Blueprint $table) => $table->timestamp('retired_at')->nullable()->index(),
            'retired_by_uuid'    => fn (Blueprint $table) => $table->uuid('retired_by_uuid')->nullable(),
            'retired_reason'     => fn (Blueprint $table) => $table->text('retired_reason')->nullable(),
            'keeps_code'         => fn (Blueprint $table) => $table->boolean('keeps_code')->default(true),
            'last_printed_at'    => fn (Blueprint $table) => $table->timestamp('last_printed_at')->nullable(),
        ]);
    }

    public function down(): void
    {
        $columns = ['bin_code', 'max_weight', 'topup_min', 'topup_max', 'allow_mixed', 'blocked_at', 'blocked_until', 'blocked_by_uuid', 'blocked_reason', 'blocked_note', 'stops_putaway', 'stops_picking', 'stops_counting', 'retired_at', 'retired_by_uuid', 'retired_reason', 'keeps_code', 'last_printed_at'];
        Schema::table('pallet_bin_locations', fn (Blueprint $table) => $table->dropIndex(['retired_at']));
        Schema::table('pallet_bin_locations', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    /** @param array<string, Closure> $columns */
    private function add(string $table, array $columns): void
    {
        foreach ($columns as $column => $define) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $blueprint) => $define($blueprint));
            }
        }
    }
};
