<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Closes ARCH-03 and ARCH-04 of `reports/admin-billing-observability/2026-09-10-audit.md`
     * under owner row O-59 step B. Not a payment timeline: `payments`,
     * `payment_transactions` and `webhook_events` already hold that. Only the decisions
     * that mean money cannot be accounted for reach this table.
     *
     * Each index is declared before the foreign key over the same column, so InnoDB
     * reuses it instead of creating a second one of its own.
     */
    public function up(): void
    {
        if (Schema::hasTable('payment_events')) {
            return;
        }

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('provider_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('payment_intent_id')->nullable();
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event', 120);
            $table->string('severity', 16);
            $table->bigInteger('amount_minor')->nullable();
            $table->string('external_id', 191)->nullable();
            $table->uuid('request_id')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event', 'created_at'], 'payment_events_event_created_idx');
            $table->index('payment_id', 'payment_events_payment_idx');
            $table->index('provider_id', 'payment_events_provider_idx');
            $table->index('payment_intent_id', 'payment_events_intent_idx');
            $table->index('subscription_id', 'payment_events_subscription_idx');
            $table->index('user_id', 'payment_events_user_idx');

            $table->foreign('provider_id')->references('id')->on('payment_providers')->nullOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
            $table->foreign('payment_intent_id')->references('id')->on('payment_intents')->nullOnDelete();
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The payment-event store migration is forward-only and cannot be rolled back.');
    }
};
