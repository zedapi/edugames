<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_invoices')) {
            return;
        }

        Schema::create('organization_invoices', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 36)->unique('org_invoices_uuid_unique');
            $table->string('number', 32)->unique('org_invoices_number_unique');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('organization_subscription_id')->nullable();
            $table->string('status', 16)->default('issued');
            $table->string('kind', 16)->default('new');
            $table->unsignedSmallInteger('seats');
            $table->unsignedBigInteger('unit_price_minor');
            // subtotal + vat always equals total; total is the authoritative gross charge.
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedSmallInteger('vat_rate_bp')->default(0);
            $table->unsignedBigInteger('vat_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->char('currency', 3)->default('UZS');
            $table->string('contract_number', 32)->nullable();
            $table->timestamp('contract_signed_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('paid_confirmed_by_admin_id')->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'org_invoices_org_status_idx');

            $table->foreign('organization_id', 'org_invoices_org_fk')
                ->references('id')->on('organizations')->restrictOnDelete();
            // RESTRICT: detaching a paid financial document from its licence makes
            // markPaid() skip activation with no error to observe.
            $table->foreign('organization_subscription_id', 'org_invoices_sub_fk')
                ->references('id')->on('organization_subscriptions')->restrictOnDelete();
            $table->foreign('paid_confirmed_by_admin_id', 'org_invoices_admin_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization invoice migration is forward-only and cannot be rolled back.');
    }
};
