<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legacy_usernames') || Schema::hasColumn('legacy_usernames', 'retired_at')) {
            return;
        }

        // Withdrawing a wrong alias must not need a DELETE: the map is rebuilt from
        // this table, so a stamped row stops producing redirects while staying
        // auditable. Nothing retires a row automatically.
        Schema::table('legacy_usernames', function (Blueprint $table): void {
            $table->timestamp('retired_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The recovered legacy username map is forward-only and cannot be rolled back.');
    }
};
