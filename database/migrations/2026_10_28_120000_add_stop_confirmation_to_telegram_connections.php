<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('telegram_connections', 'stop_confirm_update_id')) {
            Schema::table('telegram_connections', function (Blueprint $table) {
                $table->string('stop_confirm_update_id', 32)->nullable();
            });
        }

        if (! Schema::hasColumn('telegram_connections', 'stop_confirm_expires_at')) {
            Schema::table('telegram_connections', function (Blueprint $table) {
                $table->timestamp('stop_confirm_expires_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The Telegram stop-confirmation columns are forward-only and cannot be rolled back.');
    }
};
