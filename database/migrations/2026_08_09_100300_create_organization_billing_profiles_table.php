<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_billing_profiles')) {
            return;
        }

        Schema::create('organization_billing_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('legal_name', 255);
            $table->string('tin', 16);
            $table->string('oked', 16)->nullable();
            $table->boolean('vat_registered')->default(false);
            $table->string('vat_code', 16)->nullable();
            $table->string('bank_name', 160);
            $table->string('bank_mfo', 8);
            $table->string('bank_account', 32);
            $table->string('legal_address', 255);
            $table->string('director_name', 160);
            $table->string('contact_phone', 32);
            $table->string('contact_email', 255);
            $table->timestamps();

            $table->unique('organization_id', 'org_billing_profiles_org_unique');
            $table->foreign('organization_id', 'org_billing_profiles_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization billing-profile migration is forward-only and cannot be rolled back.');
    }
};
