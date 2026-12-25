<?php

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Inventory::table('stock_transfers'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('number', 32)->unique();
            $table->foreignId('from_location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->foreignId('to_location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('status', 16)->default('draft')->index();
            $table->foreignId('ship_batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->foreignId('receive_batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->foreignId('resolve_batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->string('resolution', 16)->nullable();
            // Key of the last step, so a retry of a step that moved nothing still replays.
            $table->string('last_idempotency_key')->nullable();
            $table->string('reason', 64)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('shipped_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();
        });

        Schema::create(Inventory::table('stock_transfer_lines'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')
                ->constrained(Inventory::table('stock_transfers'))->cascadeOnDelete();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->foreignId('lot_id')->nullable()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            $table->foreignId('stock_unit_id')->nullable()
                ->constrained(Inventory::table('stock_units'))->restrictOnDelete();
            $table->decimal('quantity', 20, 6);
            $table->decimal('quantity_received', 20, 6)->default(0);
            $table->decimal('quantity_resolved', 20, 6)->default(0);
            $table->timestamps();
        });

        Schema::create(Inventory::table('stock_counts'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('number', 32)->unique();
            $table->foreignId('location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('status', 16)->default('draft')->index();
            $table->boolean('freeze_location')->default(false);
            // Key of the posting, so a retry of a posting that moved nothing still replays.
            $table->string('last_idempotency_key')->nullable();
            $table->string('reason', 64)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->foreignId('reversal_batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->string('posted_by', 64)->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();

            // The freeze guard's locking read must not scan (and lock) every count. Named: an index hint uses it.
            $table->index(['status', 'freeze_location'], Inventory::index('stock_counts', 'status_freeze_location_index'));
        });

        Schema::create(Inventory::table('stock_count_lines'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('count_id')
                ->constrained(Inventory::table('stock_counts'))->cascadeOnDelete();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->foreignId('location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->foreignId('lot_id')->nullable()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            $table->foreignId('stock_unit_id')->nullable()
                ->constrained(Inventory::table('stock_units'))->restrictOnDelete();
            // lot_id ?? 0 and stock_unit_id ?? 0, set by the model, so the unique key works without them.
            $table->unsignedBigInteger('lot_key')->default(0);
            $table->unsignedBigInteger('unit_key')->default(0);
            // Informational, captured when counting starts.
            $table->decimal('expected_quantity', 20, 6)->default(0);
            $table->decimal('counted_quantity', 20, 6)->nullable();
            $table->dateTime('counted_at')->nullable();
            // What the system had when it was counted: the line is compared with this.
            $table->decimal('system_quantity', 20, 6)->nullable();
            // Serial lines: the unit's last movement and location when it was counted.
            $table->unsignedBigInteger('unit_movement_id')->nullable();
            $table->foreignId('unit_location_id')->nullable()
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('counted_by', 64)->nullable();
            // Stored at posting (spec §8.6), so the variance never changes afterwards.
            $table->decimal('difference_quantity', 20, 6)->nullable();
            $table->decimal('difference_cost', 24, 6)->nullable();
            $table->string('reason', 64)->nullable();
            $table->timestamps();

            // Named: the generated name is too long for MySQL.
            $table->unique(['count_id', 'variant_id', 'location_id', 'lot_key', 'unit_key'], Inventory::index('stock_count_lines', 'item_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Inventory::table('stock_count_lines'));
        Schema::dropIfExists(Inventory::table('stock_counts'));
        Schema::dropIfExists(Inventory::table('stock_transfer_lines'));
        Schema::dropIfExists(Inventory::table('stock_transfers'));
    }
};
