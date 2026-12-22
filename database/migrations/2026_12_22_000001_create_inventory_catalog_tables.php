<?php

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Inventory::table('units_of_measure'), function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name');
            $table->string('dimension', 16);
            $table->unsignedTinyInteger('precision')->default(0);
            $table->timestamps();
        });

        Schema::create(Inventory::table('categories'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('parent_id')->nullable()
                ->constrained(Inventory::table('categories'))->restrictOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->integer('sort_order')->default(0);
            $table->json('custom_fields')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create(Inventory::table('products'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('category_id')->nullable()
                ->constrained(Inventory::table('categories'))->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type', 16)->default('stockable');
            $table->string('tracking_type', 16)->default('quantity');
            $table->foreignId('base_unit_id')
                ->constrained(Inventory::table('units_of_measure'))->restrictOnDelete();
            // FK added below, once the variants table exists.
            $table->unsignedBigInteger('default_variant_id')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->json('custom_fields')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create(Inventory::table('variants'), function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('product_id')
                ->constrained(Inventory::table('products'))->restrictOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('barcode', 64)->nullable()->index();
            $table->string('name')->nullable();
            $table->json('options')->nullable();
            $table->boolean('is_active')->default(true);
            $table->decimal('standard_cost', 20, 6)->nullable();
            $table->decimal('average_cost', 20, 6)->default(0);
            $table->decimal('weight', 14, 4)->nullable();
            $table->decimal('length', 14, 4)->nullable();
            $table->decimal('width', 14, 4)->nullable();
            $table->decimal('height', 14, 4)->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // SQLite cannot add a foreign key to an existing table; elsewhere enforce it.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table(Inventory::table('products'), function (Blueprint $table) {
                $table->foreign('default_variant_id')
                    ->references('id')->on(Inventory::table('variants'))->nullOnDelete();
            });
        }

        Schema::create(Inventory::table('product_units'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained(Inventory::table('products'))->cascadeOnDelete();
            $table->foreignId('unit_id')
                ->constrained(Inventory::table('units_of_measure'))->restrictOnDelete();
            $table->decimal('factor', 20, 6);
            $table->boolean('is_purchase_default')->default(false);
            $table->boolean('is_sales_default')->default(false);
            $table->timestamps();
            $table->unique(['product_id', 'unit_id']);
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table(Inventory::table('products'), function (Blueprint $table) {
                $table->dropForeign(['default_variant_id']);
            });
        }

        Schema::dropIfExists(Inventory::table('product_units'));
        Schema::dropIfExists(Inventory::table('variants'));
        Schema::dropIfExists(Inventory::table('products'));
        Schema::dropIfExists(Inventory::table('categories'));
        Schema::dropIfExists(Inventory::table('units_of_measure'));
    }
};
