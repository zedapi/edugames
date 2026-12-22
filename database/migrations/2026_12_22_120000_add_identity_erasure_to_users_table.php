<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        // Two guarded blocks, because the Blueprint emits two ALTERs and DDL does not roll
        // back: one guard over both leaves a column behind a check that now returns early
        // and an index that is never retried (2026_12_21_120000 repaired exactly that).
        if (! Schema::hasColumn('users', 'identity_erased_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('identity_erased_at')->nullable();
            });
        }

        if (! Schema::hasIndex('users', 'users_erasure_sweep_index')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->index(['self_erased_at', 'deleted_at'], 'users_erasure_sweep_index');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The erasure marker is forward-only: dropping it loses the only record of which accounts were erased.');
    }
};
