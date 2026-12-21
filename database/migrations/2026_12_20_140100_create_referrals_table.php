<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `invitee_user_id` is unique: an account is referred once, by one person, for ever. The
 * constraint closes the whole class of re-referral attacks at the database rather than in a
 * service a second code path could bypass. `credit_amounts` snapshots the rates at
 * qualification so a later settings change never re-prices a credit already granted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('referrals')) {
            return;
        }

        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referrer_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invitee_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('code', 16);
            $table->string('status', 16);
            $table->string('rejected_reason', 32)->nullable();
            $table->json('credit_amounts')->nullable();
            $table->timestamp('qualified_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['referrer_user_id', 'status'], 'referrals_referrer_status_idx');
            $table->index(['status', 'qualified_at'], 'referrals_status_qualified_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
