<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('regions')) {
            Schema::create('regions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('soato_id')->unique();
                $table->string('name_uz', 120);
                $table->string('name_oz', 120);
                $table->string('name_ru', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['is_active', 'name_uz'], 'regions_active_name_idx');
            });
        }

        if (! Schema::hasTable('districts')) {
            Schema::create('districts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('region_id')->constrained('regions')->cascadeOnDelete();
                $table->unsignedBigInteger('soato_id')->unique();
                $table->string('name_uz', 120);
                $table->string('name_oz', 120);
                $table->string('name_ru', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['region_id', 'is_active', 'name_uz'], 'districts_region_active_name_idx');
            });
        }

        if (! Schema::hasTable('villages')) {
            Schema::create('villages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('district_id')->constrained('districts')->cascadeOnDelete();
                $table->unsignedBigInteger('soato_id')->unique();
                $table->string('name_uz', 120);
                $table->string('name_oz', 120);
                $table->string('name_ru', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['district_id', 'is_active', 'name_uz'], 'villages_district_active_name_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The Uzbekistan region reference migration is forward-only and cannot be rolled back.');
    }
};
