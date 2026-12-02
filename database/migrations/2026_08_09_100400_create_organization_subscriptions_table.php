<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_subscriptions')) {
            return;
        }

        Schema::create('organization_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            // Mirror column maintained in the same transaction: unique among access-granting
            // licences only, which MySQL cannot express as a partial index.
            $table->unsignedBigInteger('active_organization_id')->nullable();
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 32)->default('pending');
            $table->unsignedSmallInteger('seats_paid');
            $table->unsignedSmallInteger('seats_used')->default(0);
            $table->unsignedSmallInteger('seats_next')->nullable();
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('total_price_minor');
            $table->char('currency', 3)->default('UZS');
            $table->string('billing_period', 24)->default('yearly');
            $table->unsignedSmallInteger('duration_months')->default(12);
            $table->string('purchase_channel', 24)->default('card');
            $table->timestamp('current_period_starts_at')->nullable();
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->unsignedBigInteger('granted_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique('active_organization_id', 'org_subs_active_org_unique');
            $table->index(['organization_id', 'status'], 'org_subs_org_status_idx');
            $table->index(['status', 'current_period_ends_at'], 'org_subs_status_period_idx');

            $table->foreign('organization_id', 'org_subs_org_fk')
                ->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign('plan_id', 'org_subs_plan_fk')
                ->references('id')->on('plans');
            $table->foreign('granted_by_admin_id', 'org_subs_admin_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization licence migration is forward-only and cannot be rolled back.');
    }
};
