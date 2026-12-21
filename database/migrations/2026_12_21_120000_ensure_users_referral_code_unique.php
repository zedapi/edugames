<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('referral_code', 16)->nullable();
            });
        }

        // Guarded on the index's uniqueness, not only its name: 2026_12_20_140000 guarded
        // both statements with one hasColumn check, so a failure on the ADD UNIQUE left no
        // unique index behind a guard that passes, and referral codes are identified by it.
        if (! Schema::hasIndex('users', 'users_referral_code_unique', 'unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique('referral_code', 'users_referral_code_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
