<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Warehouses: a note about each one, its ordered put-away rules, who works there, dock
 * appointments, what labels were printed, and the dock a staging lane stands at. Its other
 * settings are in `meta.rules`, `meta.docks`, `meta.access` and `meta.labels`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('pallet_warehouses', 'description')) {
            Schema::table('pallet_warehouses', fn (Blueprint $table) => $table->text('description')->nullable()->after('code'));
        }
        if (!Schema::hasColumn('pallet_bin_locations', 'dock_uuid')) {
            Schema::table('pallet_bin_locations', fn (Blueprint $table) => $table->uuid('dock_uuid')->nullable()->index());
        }

        $this->create('pallet_warehouse_rules', function (Blueprint $table) {
            $table->uuid('warehouse_uuid')->index();
            $table->unsignedInteger('position')->default(0);
            $table->string('when_type', 40);
            $table->string('when_value', 191)->nullable();
            $table->string('target_type', 40);
            $table->string('target_value', 191)->nullable();
            $table->string('choose_by', 40);
            $table->boolean('is_on')->default(true);
        });
        $this->create('pallet_warehouse_members', function (Blueprint $table) {
            $table->uuid('warehouse_uuid')->index();
            $table->uuid('user_uuid')->index();
            $table->string('role', 40);
            $table->json('zones')->nullable();
            $table->string('shift', 120)->nullable();
            $table->string('device', 120)->nullable();
        });
        $this->create('pallet_dock_appointments', function (Blueprint $table) {
            $table->string('public_id', 191)->nullable()->unique();
            $table->uuid('created_by_uuid')->nullable();
            $table->uuid('warehouse_uuid')->index();
            $table->uuid('dock_uuid')->index();
            $table->string('direction', 20)->default('inbound');
            $table->string('subject_type', 40)->nullable();
            $table->uuid('subject_uuid')->nullable()->index();
            $table->string('subject_number', 120)->nullable();
            $table->string('party', 191)->nullable();
            $table->unsignedInteger('pallets')->nullable();
            $table->dateTime('starts_at')->index();
            $table->dateTime('ends_at');
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('departed_at')->nullable();
            $table->string('status', 20)->default('booked');
            $table->text('notes')->nullable();
        });
        $this->create('pallet_print_jobs', function (Blueprint $table) {
            $table->uuid('created_by_uuid')->nullable();
            $table->uuid('warehouse_uuid')->nullable()->index();
            $table->string('kind', 40);
            $table->string('title', 191);
            $table->unsignedInteger('labels')->default(0);
            $table->string('status', 20)->default('printed');
            $table->json('request')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['pallet_print_jobs', 'pallet_dock_appointments', 'pallet_warehouse_members', 'pallet_warehouse_rules'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('pallet_bin_locations', fn (Blueprint $table) => $table->dropIndex(['dock_uuid']));
        Schema::table('pallet_bin_locations', fn (Blueprint $table) => $table->dropColumn('dock_uuid'));
        Schema::table('pallet_warehouses', fn (Blueprint $table) => $table->dropColumn('description'));
    }

    private function create(string $name, Closure $columns): void
    {
        if (Schema::hasTable($name)) {
            return;
        }
        Schema::create($name, function (Blueprint $table) use ($columns) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->uuid('company_uuid')->index();
            $columns($table);
            $table->timestamps();
            $table->softDeletes();
        });
    }
};
