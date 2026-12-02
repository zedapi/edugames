<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legacy_redirects') || Schema::hasColumn('legacy_redirects', 'retired_at')) {
            return;
        }

        // One migration owns the column. The create above early-returns on an existing
        // table, so an environment that ran its earlier form would otherwise never
        // receive it and every 404 lookup would throw.
        Schema::table('legacy_redirects', function (Blueprint $table): void {
            $table->timestamp('retired_at')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The legacy redirect map is forward-only and cannot be rolled back.');
    }
};
