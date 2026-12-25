<?php

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Inventory::table('lots'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->string('code', 64);
            $table->date('manufactured_at')->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();

            $table->unique(['variant_id', 'code']);
        });

        Schema::create(Inventory::table('stock_units'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->string('serial_number', 64);
            // Informational: serial movements and levels carry no lot.
            $table->foreignId('lot_id')->nullable()->index()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            // Location, status, cost and last movement are kept in sync by the ledger.
            $table->foreignId('location_id')->nullable()
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('status', 16)->default('registered');
            $table->decimal('unit_cost', 20, 6)->nullable();
            // No foreign key: stock_movements is created below and refers to this table.
            $table->unsignedBigInteger('last_movement_id')->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();

            $table->unique(['variant_id', 'serial_number']);
            $table->index(['location_id', 'status']);
        });

        Schema::create(Inventory::table('stock_movement_batches'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('idempotency_key')->nullable()->unique();
            $table->char('payload_hash', 64)->nullable();
            $table->string('type', 32);
            $table->nullableMorphs('source');
            // Unique: a batch can be reversed at most once.
            $table->foreignId('reverses_batch_id')->nullable()->unique()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->string('reason', 64)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create(Inventory::table('stock_movements'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('batch_id')
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->string('type', 32);
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->foreignId('from_location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->foreignId('to_location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->decimal('quantity', 20, 6);
            $table->foreignId('lot_id')->nullable()->index()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            $table->foreignId('stock_unit_id')->nullable()->index()
                ->constrained(Inventory::table('stock_units'))->restrictOnDelete();
            $table->decimal('total_cost', 24, 6);
            $table->decimal('unit_cost', 20, 6);
            $table->nullableMorphs('source');
            // Unique: a movement line can be reversed at most once.
            $table->foreignId('reverses_id')->nullable()->unique()
                ->constrained(Inventory::table('stock_movements'))->restrictOnDelete();
            $table->string('reason', 64)->nullable();
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->dateTime('occurred_at');
            $table->string('created_by', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // Reporting (spec §8.6): stock card per variant, as-of and period
            // queries per location, and summaries by movement type.
            $table->index(['variant_id', 'occurred_at']);
            $table->index(['from_location_id', 'occurred_at']);
            $table->index(['to_location_id', 'occurred_at']);
            $table->index(['type', 'occurred_at']);
        });

        Schema::create(Inventory::table('stock_levels'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->foreignId('location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->foreignId('lot_id')->nullable()->index()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            // lot_id ?? 0, set by the application, so the unique key works with "no lot".
            $table->unsignedBigInteger('lot_key')->default(0);
            $table->decimal('on_hand', 20, 6)->default(0);
            $table->decimal('reserved', 20, 6)->default(0);
            $table->decimal('average_cost', 20, 6)->nullable();
            $table->timestamps();

            $table->unique(['variant_id', 'location_id', 'lot_key']);
            $table->index('location_id');
        });

        Schema::create(Inventory::table('stock_adjustments'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('number', 32)->unique();
            $table->foreignId('location_id')
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('reason', 64)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('draft')->index();
            $table->foreignId('batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->foreignId('reversal_batch_id')->nullable()
                ->constrained(Inventory::table('stock_movement_batches'))->restrictOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->string('posted_by', 64)->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();
        });

        Schema::create(Inventory::table('stock_adjustment_lines'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('adjustment_id')
                ->constrained(Inventory::table('stock_adjustments'))->cascadeOnDelete();
            $table->foreignId('variant_id')
                ->constrained(Inventory::table('variants'))->restrictOnDelete();
            $table->foreignId('lot_id')->nullable()
                ->constrained(Inventory::table('lots'))->restrictOnDelete();
            $table->foreignId('stock_unit_id')->nullable()
                ->constrained(Inventory::table('stock_units'))->restrictOnDelete();
            $table->decimal('quantity_delta', 20, 6);
            $table->decimal('unit_cost', 20, 6)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Inventory::table('stock_adjustment_lines'));
        Schema::dropIfExists(Inventory::table('stock_adjustments'));
        Schema::dropIfExists(Inventory::table('stock_levels'));
        Schema::dropIfExists(Inventory::table('stock_movements'));
        Schema::dropIfExists(Inventory::table('stock_movement_batches'));
        Schema::dropIfExists(Inventory::table('stock_units'));
        Schema::dropIfExists(Inventory::table('lots'));
    }
};
