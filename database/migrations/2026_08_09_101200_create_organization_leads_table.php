<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_leads')) {
            return;
        }

        Schema::create('organization_leads', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 36)->unique('org_leads_uuid_unique');
            $table->string('organization_name', 160);
            $table->string('organization_type', 24);
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->string('region_label', 120);
            $table->string('district_label', 120);
            $table->string('contact_name', 160);
            $table->string('contact_job_title', 120);
            $table->string('contact_email', 255);
            $table->string('contact_phone', 32);
            $table->unsignedSmallInteger('teacher_count');
            $table->unsignedMediumInteger('student_count')->nullable();
            $table->text('note')->nullable();
            $table->string('status', 16)->default('new');
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->unsignedBigInteger('converted_organization_id')->nullable();
            $table->char('locale', 5)->default('uz');
            $table->string('submitted_ip', 45)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'org_leads_status_created_idx');
            $table->index('region_id', 'org_leads_region_idx');

            $table->foreign('country_id', 'org_leads_country_fk')
                ->references('id')->on('countries')->nullOnDelete();
            $table->foreign('region_id', 'org_leads_region_fk')
                ->references('id')->on('regions')->nullOnDelete();
            $table->foreign('district_id', 'org_leads_district_fk')
                ->references('id')->on('districts')->nullOnDelete();
            $table->foreign('assigned_admin_id', 'org_leads_admin_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->foreign('converted_organization_id', 'org_leads_org_fk')
                ->references('id')->on('organizations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization lead migration is forward-only and cannot be rolled back.');
    }
};
