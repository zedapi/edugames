<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organizations')) {
            return;
        }

        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 36)->unique('organizations_uuid_unique');
            $table->string('name', 160);
            $table->string('slug', 180)->unique('organizations_slug_unique');
            $table->unsignedBigInteger('owner_user_id');
            $table->string('type', 24)->default('school');
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            // Snapshotted at write time so a renamed or deactivated reference row can
            // never rewrite an issued invoice.
            $table->string('region_label', 120);
            $table->string('district_label', 120);
            $table->string('contact_phone', 32);
            $table->unsignedMediumInteger('student_count')->nullable();
            $table->string('join_code', 12)->nullable()->unique('organizations_join_code_unique');
            $table->timestamp('join_code_expires_at')->nullable();
            $table->boolean('join_requires_approval')->default(true);
            $table->string('status', 24)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->index('owner_user_id', 'organizations_owner_idx');
            $table->index('status', 'organizations_status_idx');
            $table->index(['region_id', 'district_id'], 'organizations_region_idx');

            $table->foreign('owner_user_id', 'organizations_owner_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('country_id', 'organizations_country_fk')
                ->references('id')->on('countries')->nullOnDelete();
            $table->foreign('region_id', 'organizations_region_fk')
                ->references('id')->on('regions')->nullOnDelete();
            $table->foreign('district_id', 'organizations_district_fk')
                ->references('id')->on('districts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organizations migration is forward-only and cannot be rolled back.');
    }
};
