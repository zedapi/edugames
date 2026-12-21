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

        // The index is guarded by its own name: 2026_12_20_140000 guarded both statements
        // with one hasColumn check, so a failure on the ADD UNIQUE left no unique index
        // behind a guard that passes, and referral codes are identified by it alone.
        $indexes = collect(Schema::getIndexes('users'))
            ->map(fn (array $index): string => (string) ($index['name'] ?? ''))
            ->all();

        if (! in_array('users_referral_code_unique', $indexes, true)) {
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
