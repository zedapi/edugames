<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('subscriptions', 'organization_subscription_id')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_subscription_id')->nullable()->after('plan_id');
            $table->index(['organization_subscription_id', 'status'], 'subscriptions_org_sub_idx');
            // RESTRICT on purpose: a licence must never be deletable while seats reference it.
            $table->foreign('organization_subscription_id', 'subscriptions_org_sub_fk')
                ->references('id')->on('organization_subscriptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The seat-mirror link migration is forward-only and cannot be rolled back.');
    }
};
