<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            // Atomic renewal claim: (subscription, billing period) may be charged by
            // exactly one worker; the claim is taken under a row lock before any
            // external card charge is attempted.
            if (! Schema::hasColumn('subscriptions', 'renewal_claimed_period')) {
                $table->string('renewal_claimed_period', 32)->nullable()->after('auto_renew_last_attempt_at');
            }
            if (! Schema::hasColumn('subscriptions', 'renewal_claimed_at')) {
                $table->timestamp('renewal_claimed_at')->nullable()->after('renewal_claimed_period');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The renewal-claim migration is forward-only and cannot be rolled back.');
    }
};
