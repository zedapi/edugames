<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'identity_erased_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('identity_erased_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The erasure marker is forward-only: dropping it loses the only record of which accounts were erased.');
    }
};
