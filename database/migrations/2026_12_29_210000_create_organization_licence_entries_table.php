<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_licence_entries')) {
            return;
        }

        Schema::create('organization_licence_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_subscription_id');
            $table->string('kind', 16);
            $table->unsignedTinyInteger('part')->default(1);
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('organization_invoice_id')->nullable();
            $table->unsignedBigInteger('granted_by_admin_id')->nullable();
            $table->string('grant_key', 64)->nullable();
            $table->string('received_via', 16)->nullable();
            $table->unsignedSmallInteger('seats');
            $table->unsignedSmallInteger('months')->nullable();
            $table->unsignedBigInteger('unit_price_minor')->default(0);
            $table->unsignedBigInteger('total_price_minor')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 16);
            $table->string('reason', 64)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('decided_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique(['payment_id', 'kind', 'part'], 'org_lic_entries_payment_unique');
            $table->unique(['organization_invoice_id', 'kind', 'part'], 'org_lic_entries_invoice_unique');
            $table->unique('grant_key', 'org_lic_entries_grant_unique');
            $table->index(['organization_subscription_id', 'status', 'kind', 'ends_at'], 'org_lic_entries_term_idx');
            $table->index(['status', 'reason'], 'org_lic_entries_review_idx');

            $table->foreign('organization_subscription_id', 'org_lic_entries_sub_fk')
                ->references('id')->on('organization_subscriptions')->restrictOnDelete();
            $table->foreign('payment_id', 'org_lic_entries_payment_fk')
                ->references('id')->on('payments')->restrictOnDelete();
            $table->foreign('organization_invoice_id', 'org_lic_entries_invoice_fk')
                ->references('id')->on('organization_invoices')->restrictOnDelete();
            $table->foreign('granted_by_admin_id', 'org_lic_entries_granter_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->foreign('decided_by_admin_id', 'org_lic_entries_decider_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization licence entry migration is forward-only and cannot be rolled back.');
    }
};
