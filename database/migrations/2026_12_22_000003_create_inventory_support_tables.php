<?php

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Inventory::table('custom_field_definitions'), function (Blueprint $table) {
            $table->id();
            $table->string('entity', 64);
            $table->string('key', 64);
            $table->string('label');
            $table->string('type', 16);
            $table->json('options')->nullable();
            $table->json('rules')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_filterable')->default(false);
            $table->boolean('is_visible_in_list')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['entity', 'key']);
        });

        Schema::create(Inventory::table('sequences'), function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('prefix', 32)->default('');
            $table->unsignedBigInteger('next_value')->default(1);
            $table->unsignedTinyInteger('padding')->default(6);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Inventory::table('sequences'));
        Schema::dropIfExists(Inventory::table('custom_field_definitions'));
    }
};
