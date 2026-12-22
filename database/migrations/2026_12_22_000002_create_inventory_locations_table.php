<?php

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Inventory::table('locations'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('parent_id')->nullable()
                ->constrained(Inventory::table('locations'))->restrictOnDelete();
            $table->string('type', 16);
            $table->string('usage', 16)->index();
            $table->string('code', 64);
            // Materialized path, e.g. WH1/A/01-03. Unique, so sibling codes are unique too.
            $table->string('full_code')->unique();
            $table->string('name');
            $table->boolean('is_stockable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->json('custom_fields')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Inventory::table('locations'));
    }
};
