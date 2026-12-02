<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_reminder_sends')) {
            return;
        }

        Schema::create('subscription_reminder_sends', function (Blueprint $table): void {
            $table->id();
            // Soft reference only (matches the existing subscriptions soft-FK pattern).
            $table->unsignedBigInteger('subscription_id');
            $table->unsignedSmallInteger('days');
            // Billing-period anchor (Y-m-d of current_period_ends_at): the database —
            // not application code — enforces at most one reminder per period+offset.
            $table->string('period_key', 10);
            $table->timestamp('created_at')->nullable();
            $table->unique(['subscription_id', 'days', 'period_key'], 'reminder_sends_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The subscription-reminder claim migration is forward-only and cannot be rolled back.');
    }
};
