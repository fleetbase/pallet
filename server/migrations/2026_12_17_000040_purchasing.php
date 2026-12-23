<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Buying: what a purchase order agrees with a supplier (terms, charges, discount and tax per
 * line), who approves it, when it was sent and confirmed, and every revision of it.
 *
 * Money is kept in minor units, like everywhere else in Pallet. `revision` is the version the
 * lines hold now; `revision_state` says whether that version still waits for approval
 * ("awaiting") or to be sent ("to_send") while the order itself goes on being received.
 */
return new class extends Migration {
    private const COLUMNS = [
        'pallet_purchase_orders' => [
            'payment_terms' => 'string', 'incoterms' => 'string', 'ship_via' => 'string', 'supplier_quote' => 'string', 'supplier_reference' => 'string',
            'contact' => 'json', 'charges' => 'json', 'supplier_note' => 'text', 'internal_note' => 'text', 'receive_into_uuid' => 'key', 'source' => 'string',
            'total' => 'money', 'revision' => 'integer', 'revision_state' => 'string', 'is_incoming' => 'yes',
            'submitted_at' => 'timestamp', 'submitted_by_uuid' => 'key', 'approved_at' => 'timestamp', 'rejected_at' => 'timestamp',
            'sent_at' => 'timestamp', 'sent_to' => 'string', 'send_error' => 'text', 'confirmed_at' => 'timestamp', 'confirm_token' => 'key',
        ],
        'pallet_purchase_order_items' => [
            'supplier_sku' => 'string', 'discount' => 'percent', 'tax_name' => 'string', 'tax_rate' => 'percent', 'position' => 'integer',
            'confirmed_quantity' => 'integer', 'confirmed_for_at' => 'timestamp', 'approver_note' => 'text',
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
                        'money'   => $table->decimal($column, 16, 4)->nullable(),
                        'percent' => $table->decimal($column, 7, 4)->nullable(),
                        'yes'     => $table->boolean($column)->default(true),
                        default   => $table->{$type}($column)->nullable(),
                    };
                }
            });
        }

        if (!Schema::hasTable('pallet_purchase_approvals')) {
            Schema::create('pallet_purchase_approvals', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('purchase_order_uuid', 191)->index();
                $table->integer('revision')->default(1);
                $table->integer('step')->default(1);
                $table->string('rule', 191)->nullable();
                $table->string('who', 191)->nullable();
                $table->json('candidates')->nullable();
                $table->string('approver_uuid', 191)->nullable()->index();
                $table->string('requested_by_uuid', 191)->nullable();
                $table->text('message')->nullable();
                $table->string('status', 40)->default('queued')->index();
                $table->string('decided_by_uuid', 191)->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('reason', 191)->nullable();
                $table->text('comment')->nullable();
                $table->boolean('keeps_earlier')->default(true);
                $table->string('token', 191)->nullable()->index();
                $table->timestamp('asked_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('pallet_purchase_revisions')) {
            Schema::create('pallet_purchase_revisions', function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid', 191)->nullable()->unique();
                $table->string('company_uuid', 191)->nullable()->index();
                $table->string('purchase_order_uuid', 191)->index();
                $table->integer('revision');
                $table->string('status', 40)->default('saved');
                $table->json('snapshot')->nullable();
                $table->json('diff')->nullable();
                $table->text('note')->nullable();
                $table->decimal('total', 16, 4)->nullable();
                $table->decimal('previous_total', 16, 4)->nullable();
                $table->json('send')->nullable();
                $table->string('created_by_uuid', 191)->nullable();
                $table->string('approved_by_uuid', 191)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('pallet_purchase_revisions');
        Schema::dropIfExists('pallet_purchase_approvals');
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
