<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Carriers that other extensions bring: an organization's accounts with them (the keys are kept encrypted),
 * what a carrier booked for a shipment, the papers it gave (labels), and what it said happened on the way.
 * Money is kept in minor units, weights in kilograms, sizes in centimetres.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_shipments' => [
            // which carrier and account booked it; `carrier` keeps its name, as when it was typed by hand
            'carrier_key' => 'key', 'carrier_account_uuid' => 'key', 'carrier_kind' => 'string',
            // the carrier's own id of the booking, and how far booking it came: booking, booked, voided
            'carrier_reference' => 'key', 'carrier_state' => 'string',
            // where the carrier says it is (see TrackingStatus), since when, and when it was last asked
            'carrier_status' => 'string', 'carrier_status_at' => 'timestamp', 'tracked_at' => 'timestamp',
            // the rate that was chosen, tracking numbers, the driver, proof of delivery, a pickup, and what the driver keeps
            'carrier_data' => 'json',
        ],
    ];

    private const TABLES = [
        'pallet_carrier_accounts' => [
            'carrier' => 'key', 'name' => 'string', 'credentials' => 'text', 'credentials_source' => 'string', 'options' => 'json', 'warehouses' => 'json', 'is_sandbox' => 'yes', 'is_enabled' => 'yes', 'is_default' => 'yes',
            'status'  => 'string', 'status_message' => 'text', 'tested_at' => 'timestamp', 'created_by_uuid' => 'string', 'meta' => 'json',
        ],
        // a label or another paper of a booking, kept here so it is there when the carrier's link is gone
        'pallet_carrier_documents' => [
            'shipment_uuid' => 'key', 'sales_return_uuid' => 'key', 'package_uuid' => 'key', 'carrier' => 'string', 'kind' => 'string', 'format' => 'string', 'parcel' => 'string', 'tracking_number' => 'string', 'url' => 'text', 'content' => 'longText',
        ],
        'pallet_carrier_events' => [
            'shipment_uuid' => 'key', 'sales_return_uuid' => 'key', 'carrier' => 'string', 'status' => 'string', 'code' => 'string', 'description' => 'text', 'location' => 'string', 'tracking_number' => 'string', 'occurred_at' => 'timestamp', 'source' => 'string',
            // what tells one event from another, so the same one is kept once
            'fingerprint'   => 'key',
        ],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $this->columns($blueprint, array_filter($columns, fn ($name) => !Schema::hasColumn($table, $name), ARRAY_FILTER_USE_KEY)));
        }
        foreach (self::TABLES as $table => $columns) {
            if (Schema::hasTable($table)) {
                continue;
            }
            Schema::create($table, function (Blueprint $blueprint) use ($columns) {
                $blueprint->increments('id');
                $blueprint->string('uuid', 191)->nullable()->unique();
                $blueprint->string('public_id', 191)->nullable()->unique();
                $blueprint->string('company_uuid', 191)->nullable()->index();
                $this->columns($blueprint, $columns);
                $blueprint->softDeletes();
                $blueprint->timestamps();
            });
        }
    }

    private function columns(Blueprint $table, array $columns): void
    {
        foreach ($columns as $name => $type) {
            match ($type) {
                'string' => $table->string($name, 191)->nullable(),
                'key'    => $table->string($name, 191)->nullable()->index(),
                'yes'    => $table->boolean($name)->default(false),
                default  => $table->{$type}($name)->nullable(),
            };
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::TABLES)) as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column, $columns) {
                        $columns[$column] === 'key' && $blueprint->dropIndex([$column]);
                        $blueprint->dropColumn($column);
                    });
                }
            }
        }
    }
};
