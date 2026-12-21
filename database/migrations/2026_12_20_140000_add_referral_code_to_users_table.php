<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable because the code is minted on first use: the 36 282 imported accounts need no
 * backfill, and owner decision O-20 (answered 2026-12-20) carries no legacy code across, so
 * nothing here resolves one of the 5 587 codes the previous programme published.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'referral_code')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('referral_code', 16)->nullable()->unique();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
