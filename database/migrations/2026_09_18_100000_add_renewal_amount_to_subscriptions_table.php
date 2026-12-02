<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscriptions')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            // The amount charged when the subscription opened, so a later price change cannot
            // reach a standing subscriber (owner decision 2026-09-18) and the published offer
            // clause stays true. Nullable because a row opened before this shipped has no
            // recorded opening amount; `chargeRenewal()` names that branch rather than
            // inventing a figure for it.
            if (! Schema::hasColumn('subscriptions', 'renewal_amount_minor')) {
                $table->unsignedBigInteger('renewal_amount_minor')->nullable()->after('payment_method_id');
            }
        });
    }

    public function down(): void
    {
        // Forward-only, like its two batch-mates: the opening amount cannot be recomputed from
        // `plans.price_minor` after a price change, and `migrate:rollback` — which
        // `DB::prohibitDestructiveCommands()` does not cover — unwinds this batch newest-first,
        // so a rollback would drop the money column and only then abort on the next file's throw.
        throw new RuntimeException('The renewal-amount migration is forward-only and cannot be rolled back.');
    }
};
