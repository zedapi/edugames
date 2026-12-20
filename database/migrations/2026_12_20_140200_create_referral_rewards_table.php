<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The unique key is (user_id, reason, referral_id), never a running count: a count-keyed
 * ledger breaks every future settle for a user the moment a rate changes, and silently burns
 * one earning slot each time a qualified referral is voided or its invitee deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('referral_rewards')) {
            return;
        }

        Schema::create('referral_rewards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 24);
            $table->foreignId('referral_id')->nullable()->constrained('referrals')->nullOnDelete();
            $table->unsignedSmallInteger('days')->default(0);
            $table->json('credits')->nullable();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->timestamps();

            $table->unique(['user_id', 'reason', 'referral_id'], 'referral_rewards_unique_grant');
            $table->index('granted_at', 'referral_rewards_granted_at_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
