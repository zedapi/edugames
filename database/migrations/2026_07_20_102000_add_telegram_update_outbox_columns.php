<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telegram_updates')) {
            return;
        }

        Schema::table('telegram_updates', function (Blueprint $table): void {
            if (! Schema::hasColumn('telegram_updates', 'payload')) {
                $table->text('payload')->nullable()->after('result_code');
            }

            if (! Schema::hasColumn('telegram_updates', 'queued_at')) {
                $table->timestamp('queued_at')->nullable()->after('payload');
            }

            if (! Schema::hasColumn('telegram_updates', 'dispatch_attempts')) {
                $table->unsignedSmallInteger('dispatch_attempts')->default(0)->after('queued_at');
            }
        });

        if (! Schema::hasIndex('telegram_updates', 'telegram_updates_dispatch_idx')) {
            Schema::table('telegram_updates', function (Blueprint $table): void {
                $table->index(['state', 'queued_at'], 'telegram_updates_dispatch_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The Telegram update outbox migration is forward-only and cannot be rolled back.');
    }
};
